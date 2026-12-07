<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;
use Proofhound\Trader;

// Trading decisions. A buy decision runs due diligence, prices the exact order
// on Jupiter and applies the entry rules; a sell decision re-prices an open
// position and applies the exit rules. Every decision is a verified report.
class Trade
{
    public static function rules(): array
    {
        return [
            'size_sol' => (float) env('TRADER_SIZE_SOL', 1),
            'max_open' => (int) env('TRADER_MAX_OPEN', 5),
            'min_liq' => (float) env('TRADER_MIN_LIQ', 150000),
            'min_vol' => (float) env('TRADER_MIN_VOL', 100000),
            'min_chg24' => (float) env('TRADER_MIN_CHG24', 5),
            'max_chg24' => (float) env('TRADER_MAX_CHG24', 150),
            'min_age_h' => (float) env('TRADER_MIN_AGE_H', 24),
            'max_impact' => (float) env('TRADER_MAX_IMPACT', 2),
            'max_round' => (float) env('TRADER_MAX_ROUND', 5),
            'min_gap' => (float) env('TRADER_MIN_GAP', -3),
            'take_profit' => (float) env('TRADER_TAKE_PROFIT', 30),
            'stop_loss' => (float) env('TRADER_STOP_LOSS', 12),
            'trail' => (float) env('TRADER_TRAIL', 15),
            'trail_arm' => (float) env('TRADER_TRAIL_ARM', 10),
            'max_hold_h' => (float) env('TRADER_MAX_HOLD_H', 72),
            'liq_exit' => (float) env('TRADER_LIQ_EXIT', 50),
        ];
    }

    // ---------- Buy ----------

    public static function collectBuy(Ctx $ctx, string $mint, array $opt): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $size = isset($opt['size']) ? (float) $opt['size'] : Trader::size();
        $T = Token::collect($ctx, $mint, ['light' => true]);
        if (!$T['ok']) {
            return $T;
        }
        $f = $T['f'];
        $g = function ($k) use (&$f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $sym = Token::stripNums(strtoupper((string) $T['subject']['symbol']));
        $dec = (int) $T['subject']['decimals'];

        // The trader's own state at decision time is a source too.
        $st = isset($opt['state']) ? $opt['state'] : Trader::state();
        $src = $L->addSource('Trading agent state', '/trader', $st);
        $f['cash'] = $L->add($src, 'Trading agent cash', round($st['cash'], 4), 'sol', 'cash');
        $f['open'] = $L->add($src, 'Open positions', (int) $st['open'], 'count', 'open');
        $f['size'] = $L->add($src, 'Order size', $size, 'sol', 'size', ['note' => $st['mode'] === 'live' ? 'Live mode, capped per trade' : 'Paper mode']);

        // The exact order on Jupiter (the light due diligence already priced 1 SOL).
        if (abs($size - 1.0) > 1e-9) {
            $s = $ctx->begin('quote', 'Pricing the exact order on Jupiter');
            $lam = number_format(floor($size * 1e9), 0, '.', '');
            $q = $ctx->jup->quotes(['buy' => ['in' => Solana::WSOL, 'out' => $mint, 'amount' => $lam, 'label' => 'Jupiter quote: the order']]);
            if ($q['buy']['ok']) {
                $b = $q['buy'];
                $f['o_out'] = $L->add($b['call'], 'Tokens the order would buy', (float) $b['json']['outAmount'] / pow(10, $dec), 'amount', 'outAmount');
                $f['o_impact'] = $L->add($b['call'], 'Price impact of the order', round((float) num($b['json']['priceImpactPct']) * 100, 4), 'pct_abs', 'priceImpactPct');
                $T['data']['order_quote'] = $b['json'];
                $q2 = $ctx->jup->quotes(['sell' => ['in' => $mint, 'out' => Solana::WSOL, 'amount' => (string) $b['json']['outAmount'], 'label' => 'Jupiter quote: selling the order straight back']]);
                if ($q2['sell']['ok']) {
                    $back = (float) $q2['sell']['json']['outAmount'] / 1e9;
                    $f['o_back'] = $L->add($q2['sell']['call'], 'SOL back from selling the order', round($back, 6), 'sol', 'outAmount');
                    $f['o_round'] = $L->derive('Round-trip cost of the order', round((1 - $back / $size) * 100, 2), 'pct_abs', 'Order size minus SOL returned, as a percent of the order size', [$f['size'], $f['o_back']]);
                }
                $ctx->end($s, 'ok', 'Order priced');
            } else {
                $ctx->end($s, 'warn', 'No route: ' . $q['buy']['error']);
            }
        } else {
            $f['o_out'] = $g('q_out');
            $f['o_impact'] = $g('q_impact');
            $f['o_round'] = $g('q_round');
        }
        if ($L->has($g('o_out')) && $L->v($g('o_out')) > 0 && $L->has($g('sol_price'))) {
            $f['o_price'] = $L->derive('Entry price implied by the order', $size * $L->v($g('sol_price')) / $L->v($g('o_out')), 'usd', 'Order size times the SOL price, divided by the tokens bought', [$f['size'], $g('sol_price'), $g('o_out')]);
            if ($L->has($g('price')) && $L->v($g('price')) > 0) {
                $f['o_gap'] = $L->derive('Order fill versus the CoinGecko price', round(($L->v($f['o_price']) / $L->v($g('price')) - 1) * 100, 2), 'pct', 'Implied entry price divided by the CoinGecko price, minus 1. Positive means you pay more.', [$f['o_price'], $g('price')]);
            }
        }

        // Entry rules.
        $s = $ctx->begin('score', 'Applying the entry rules');
        $c = [];
        $risk = $T['risk'];
        $re = $risk['e'];
        $riskOk = in_array($risk['level'], ['Low', 'Moderate'], true) && !$risk['critical_fail'];
        $failed = [];
        foreach ($T['checks'] as $x) {
            if ($x['status'] === 'fail') {
                $failed[] = label_lc($x['label']);
            }
        }
        $c[] = Risk::check('tr_risk', 'Safety checks', $riskOk ? 'pass' : 'fail', 'The safety checks rate it ' . $risk['level'] . ' risk, with a risk score of ' . $L->t($re['score']) . ' (higher means riskier)' . ($failed ? '. Checks that failed: ' . Token::listJoin($failed) : '. No check failed') . ($riskOk ? '.' : '. The agent only buys a token rated Low or Moderate risk, and only if none of the most serious checks failed.'), [$re['score']]);
        $liq = $L->v($g('liq'));
        $c[] = Risk::check('tr_liq', 'Money in trading pools', $liq !== null && $liq >= $R['min_liq'] ? 'pass' : 'fail', 'There is ' . $L->t($g('liq')) . ' in its trading pools' . ($liq !== null && $liq >= $R['min_liq'] ? ', at least the ⟦' . Format::usd($R['min_liq'], true) . '⟧ the agent needs.' : ', under the ⟦' . Format::usd($R['min_liq'], true) . '⟧ the agent needs. Less money in the pools means trades move the price more and selling is harder.'), [$g('liq')]);
        $vol = $L->v($g('vol24'));
        $c[] = Risk::check('tr_vol', 'Amount traded per day', $vol !== null && $vol >= $R['min_vol'] ? 'pass' : 'fail', 'People traded ' . $L->t($g('vol24')) . ' of it in the last 24h' . ($vol !== null && $vol >= $R['min_vol'] ? ', at least the ⟦' . Format::usd($R['min_vol'], true) . '⟧ the agent needs.' : ', under the ⟦' . Format::usd($R['min_vol'], true) . '⟧ the agent needs. Little trading means fewer buyers when it is time to sell.'), [$g('vol24')]);
        $c1 = $L->v($g('pool_chg1h'));
        $c24 = $L->v($g('pool_chg24'));
        $momOk = $c1 !== null && $c24 !== null && $c1 > 0 && $c24 >= $R['min_chg24'] && $c24 <= $R['max_chg24'];
        $c[] = Risk::check('tr_mom', 'Price trend', $momOk ? 'pass' : 'fail', 'In its biggest trading pool, the price moved ' . $L->t($g('pool_chg1h')) . ' in 1h and ' . $L->t($g('pool_chg24')) . ' in 24h. The agent wants the price rising over the last hour and a 24h rise between ⟦' . $R['min_chg24'] . '%⟧ and ⟦' . $R['max_chg24'] . '%⟧: climbing steadily, not shooting straight up.', [$g('pool_chg1h'), $g('pool_chg24')]);
        $age = $L->v($g('pool_age'));
        $c[] = Risk::check('tr_age', 'Token age', $age !== null && $age >= $R['min_age_h'] ? 'pass' : 'fail', 'Its oldest active trading pool is ' . $L->t($g('pool_age')) . ' old' . ($age !== null && $age >= $R['min_age_h'] ? '.' : ', younger than ⟦' . (int) $R['min_age_h'] . ' hours⟧. This agent skips brand new tokens and leaves them to the pool scout.'), [$g('pool_age')]);
        $imp = $L->v($g('o_impact'));
        $c[] = Risk::check('tr_impact', 'Price move from this buy', $imp !== null && $imp <= $R['max_impact'] ? 'pass' : 'fail', $imp === null ? 'Jupiter (the trading service) found no way to make this buy.' : 'This buy alone would move the price by ' . $L->t($g('o_impact')) . ($imp <= $R['max_impact'] ? '.' : ', more than ⟦' . $R['max_impact'] . '%⟧. The bigger the move, the more extra you pay.'), [$g('o_impact')]);
        $rt = $L->v($g('o_round'));
        $c[] = Risk::check('tr_round', 'Cost of selling it back', $rt !== null && $rt <= $R['max_round'] ? 'pass' : 'fail', $rt === null ? 'No way to sell it back was found, so the agent could not get its money out.' : 'Buying it and selling it straight back would cost ' . $L->t($g('o_round')) . ' of the money put in' . ($rt <= $R['max_round'] ? '.' : ', more than ⟦' . $R['max_round'] . '%⟧. That much is lost even if the price does not move.'), [$g('o_round')]);
        $gap = $L->v($g('o_gap'));
        if ($gap !== null) {
            $c[] = Risk::check('tr_gap', 'Buy price versus market price', $gap <= -$R['min_gap'] ? 'pass' : 'fail', 'This buy would pay ' . $L->t($g('o_price')) . ' per token, ' . $L->t($g('o_gap')) . ' compared with the CoinGecko price (a plus sign means paying more)' . ($gap <= -$R['min_gap'] ? '.' : ', more than ⟦' . (-$R['min_gap']) . '%⟧ above it. That is too much extra to pay.'), [$g('o_price'), $g('o_gap')]);
        }
        // The market regime gate: no new buys while the latest regime report says risk-off.
        $regime = json_decode((string) Db::kvGet('regime_state', ''), true);
        if (env('TRADER_REGIME_GATE', '1') !== '0' && is_array($regime) && isset($regime['state']) && (int) $regime['at'] > time() - 3 * 3600) {
            $rsrc = $L->addSource('Market mood report', '/r/' . (isset($regime['run']) ? $regime['run'] : ''), $regime);
            $eReg = $L->add($rsrc, 'Market mood score', (float) $regime['score'], 'amount', 'score');
            $off = $regime['state'] === 'risk-off';
            $c[] = Risk::check('tr_regime', 'Overall market mood', $off ? 'fail' : 'pass', 'The latest report on the overall market mood' . (!empty($regime['run']) ? ' ([open it](/r/' . $regime['run'] . '))' : '') . ' says ' . $regime['state'] . ', with a score of ' . $L->t($eReg) . ($off ? '. Risk-off means traders are avoiding risky coins, and the agent makes no new buys then.' : '.'), [$eReg]);
        }
        $room = (int) $st['open'] < $R['max_open'] && (float) $st['cash'] >= $size;
        $c[] = Risk::check('tr_room', 'Room for a new trade', $room ? 'pass' : 'fail', 'The agent has ' . $L->t($f['open']) . ' open trades and ' . $L->t($f['cash']) . ' in cash. This buy needs ' . $L->t($f['size']) . ($room ? '.' : '. It already holds the most tokens allowed, or it does not have enough cash.'), [$f['open'], $f['cash'], $f['size']]);
        $fails = 0;
        foreach ($c as $x) {
            $fails += $x['status'] === 'fail' ? 1 : 0;
        }
        $decision = $fails ? 'SKIP' : 'BUY';
        $f['rule_fails'] = $L->derive('Entry rules failed', $fails, 'count', 'Entry rules with status Fail', []);
        $ctx->end($s, $decision === 'BUY' ? 'ok' : 'warn', 'Decision: ' . $decision . ($fails ? ' (' . $fails . ' rules failed)' : ''));

        $data = $T['data'];
        $data['action'] = 'buy';
        $data['decision'] = $decision;
        $data['rules'] = $R;
        $data['mode'] = $st['mode'];
        $data['size_sol'] = $size;
        $data['candidate_source'] = isset($opt['candidate']) ? $opt['candidate'] : null;
        $data['book'] = isset($opt['book']) ? $opt['book'] : 'rules';
        $data['thesis'] = isset($opt['thesis']) ? $opt['thesis'] : null;
        $data['ai_run'] = isset($opt['ai_run']) ? $opt['ai_run'] : null;
        $data['dd_checks'] = array_map(function ($x) {
            return ['key' => $x['key'], 'label' => $x['label'], 'status' => $x['status']];
        }, $T['checks']);
        if ($decision === 'BUY') {
            $fill = Trader::fillBuy($ctx, $mint, $size, $dec, isset($T['data']['order_quote']) ? $T['data']['order_quote'] : null, $data['book'] === 'ai');
            if (!$fill['ok']) {
                $data['decision'] = 'SKIP';
                $data['exec_error'] = $fill['error'];
                $c[] = Risk::check('tr_exec', 'Placing the buy', 'fail', 'The buy could not be placed: ' . $fill['error'], []);
            } else {
                $f['fill_tokens'] = $fill['e_tokens'];
                $f['fill_sol'] = $fill['e_sol'];
                $entry = $size * $L->v($g('sol_price')) / max(1e-18, $fill['tokens']);
                $f['entry'] = $L->derive('Entry price', $entry, 'usd', 'SOL spent times the SOL price, divided by tokens received', [$fill['e_sol'], $g('sol_price'), $fill['e_tokens']]);
                $f['stop'] = $L->derive('Stop-loss price', $entry * (1 - $R['stop_loss'] / 100), 'usd', 'Entry price minus the stop-loss rule', [$f['entry']]);
                $f['target'] = $L->derive('Take-profit price', $entry * (1 + $R['take_profit'] / 100), 'usd', 'Entry price plus the take-profit rule', [$f['entry']]);
                $data['fill'] = ['tokens' => $fill['tokens'], 'tokens_raw' => $fill['tokens_raw'], 'sol' => $fill['sol'], 'signature' => $fill['signature'], 'entry' => $entry, 'liq' => $liq, 'decimals' => $dec];
            }
        }
        return ['ok' => true, 'subject' => $T['subject'], 'f' => $f, 'data' => $data, 'checks' => $c, 'risk' => $T['risk'], 'dd_checks' => $T['checks']];
    }

    // ---------- Sell ----------

    public static function collectSell(Ctx $ctx, array $pos, array $opt): array
    {
        $L = $ctx->L;
        $R = self::rules();
        $mint = $pos['mint'];
        $s = $ctx->begin('fetch', 'Re-pricing the position from CoinGecko');
        $r = $ctx->cg->batch([
            'prices' => CoinGecko::sOnchainPrice([Solana::WSOL, $mint]),
            'token' => CoinGecko::sToken($mint),
        ]);
        $f = [];
        $pc = $r['prices']['call'];
        $f['sol_price'] = $L->add($pc, 'SOL price (onchain)', num(dig($r['prices']['json'], 'data.attributes.token_prices.' . Solana::WSOL)), 'usd', 'data.attributes.token_prices.' . Solana::WSOL);
        $f['price'] = $L->add($pc, 'Price now', num(dig($r['prices']['json'], 'data.attributes.token_prices.' . $mint)), 'usd', 'data.attributes.token_prices.' . $mint);
        if ($r['token']['ok']) {
            $f['liq'] = $L->add($r['token']['call'], 'DEX liquidity now', num(dig($r['token']['json'], 'data.attributes.total_reserve_in_usd')), 'usd_c', 'data.attributes.total_reserve_in_usd');
        }
        $ctx->end($s, $L->has($f['price']) ? 'ok' : 'warn', $L->has($f['price']) ? 'Price ' . $L->d($f['price']) : 'No price returned');
        $subject = ['mint' => $mint, 'name' => $r['token']['ok'] ? dig($r['token']['json'], 'data.attributes.name') : $pos['symbol'], 'symbol' => $pos['symbol'], 'image' => $pos['image'], 'decimals' => (int) $pos['decimals']];

        $src = $L->addSource('Open position #' . $pos['id'] . ' (entry report ' . $pos['entry_run'] . ')', '/r/' . $pos['entry_run'], $pos);
        $f['entry'] = $L->add($src, 'Entry price', (float) $pos['entry_price'], 'usd', 'entry_price');
        $f['sol_in'] = $L->add($src, 'SOL spent on entry', (float) $pos['sol_in'], 'sol', 'sol_in');
        $f['tokens'] = $L->add($src, 'Tokens held', (float) $pos['tokens'], 'amount', 'tokens');
        $f['peak'] = $L->add($src, 'Highest price since entry', (float) max($pos['peak_price'], $pos['entry_price']), 'usd', 'peak_price');
        $f['entry_liq'] = $pos['entry_liq'] ? $L->add($src, 'DEX liquidity at entry', (float) $pos['entry_liq'], 'usd_c', 'entry_liq') : null;
        $f['held'] = $L->derive('Time held', round((time() - (int) $pos['entry_at']) / 3600, 2), 'hours', 'Now minus the entry time', [], ['call' => $src, 'path' => 'entry_at']);
        $p = $L->v($f['price']);
        $e = (float) $pos['entry_price'];
        if ($p !== null && $e > 0) {
            $f['move'] = $L->derive('Price change since entry', round(($p / $e - 1) * 100, 2), 'pct', 'Price now divided by the entry price, minus 1', [$f['price'], $f['entry']]);
            $f['from_peak'] = $L->derive('Change from the peak', round(($p / max($e, (float) $pos['peak_price']) - 1) * 100, 2), 'pct', 'Price now divided by the highest price since entry, minus 1', [$f['price'], $f['peak']]);
        }

        // Exit rules: which one fired.
        $s = $ctx->begin('score', 'Applying the exit rules');
        $c = [];
        $mv = $L->v(isset($f['move']) ? $f['move'] : null);
        $fp = $L->v(isset($f['from_peak']) ? $f['from_peak'] : null);
        $peakGain = $e > 0 ? ((float) $pos['peak_price'] / $e - 1) * 100 : 0;
        $hit = [];
        $c[] = Risk::check('x_stop', 'Loss limit', $mv !== null && $mv <= -$R['stop_loss'] ? 'fail' : 'pass', $mv === null ? 'No current price was found.' : 'It was bought at ' . $L->t($f['entry']) . ' and the price has moved ' . $L->t($f['move']) . ' since. To limit the loss, the agent sells at ⟦−' . $R['stop_loss'] . '%⟧ (the stop loss).', [$f['move'], $f['entry']]);
        $c[] = Risk::check('x_target', 'Profit target', $mv !== null && $mv >= $R['take_profit'] ? 'fail' : 'pass', $mv === null ? 'No current price was found.' : 'The price has moved ' . $L->t($f['move']) . ' since the buy. To lock in a gain, the agent sells at ⟦+' . $R['take_profit'] . '%⟧ (the take profit).', [$f['move']]);
        $trailHit = $fp !== null && $peakGain >= $R['trail_arm'] && $fp <= -$R['trail'];
        $c[] = Risk::check('x_trail', 'Drop from the peak', $trailHit ? 'fail' : 'pass', $fp === null ? 'No current price was found.' : 'The price is ' . $L->t($f['from_peak']) . ' from its highest point since the buy, ' . $L->t($f['peak']) . '. Once the token has gained ⟦+' . $R['trail_arm'] . '%⟧, the agent sells if it falls to ⟦−' . $R['trail'] . '%⟧ from that high (a trailing stop).', [$f['from_peak'], $f['peak']]);
        $held = (float) $L->v($f['held']);
        $c[] = Risk::check('x_time', 'Time limit', $held >= $R['max_hold_h'] ? 'fail' : 'pass', 'The agent has held it for ' . $L->t($f['held']) . '. It sells every token after ⟦' . (int) $R['max_hold_h'] . ' hours⟧.', [$f['held']]);
        if (isset($f['liq']) && $f['entry_liq'] && $L->has($f['liq']) && (float) $pos['entry_liq'] > 0) {
            $f['liq_chg'] = $L->derive('Liquidity change since entry', round(($L->v($f['liq']) / (float) $pos['entry_liq'] - 1) * 100, 2), 'pct', 'Liquidity now divided by liquidity at entry, minus 1', [$f['liq'], $f['entry_liq']]);
            $c[] = Risk::check('x_liq', 'Money pulled from trading pools', $L->v($f['liq_chg']) <= -$R['liq_exit'] ? 'fail' : 'pass', 'The money in its trading pools changed ' . $L->t($f['liq_chg']) . ' since the buy, to ' . $L->t($f['liq']) . '. The agent sells if more than ⟦' . $R['liq_exit'] . '%⟧ of it is taken out. Less money in the pools makes selling harder.', [$f['liq_chg'], $f['liq']]);
        }
        if (!empty($opt['risk_report'])) {
            $rr = $opt['risk_report'];
            $rs = $L->addSource('Later Proofhound report ' . $rr['id'], '/r/' . $rr['id'], ['id' => $rr['id'], 'risk_level' => $rr['risk_level'], 'risk_score' => $rr['risk_score']]);
            $eR = $L->add($rs, 'Risk score in the later report', (int) $rr['risk_score'], 'count', 'risk_score', ['display' => (int) $rr['risk_score'] . '/100']);
            $c[] = Risk::check('x_risk', 'Worse risk rating', 'fail', 'A newer report now rates the token ' . $rr['risk_level'] . ' risk, with a risk score of ' . $L->t($eR) . ' (higher means riskier).', [$eR]);
        }
        if (!empty($opt['manual'])) {
            $c[] = Risk::check('x_manual', 'Closed by hand', 'fail', 'The person running the agent asked it to sell this token.', []);
        }
        if (!empty($opt['ai_exit'])) {
            $c[] = Risk::check('x_ai', 'Sell decision by the automated trader', 'fail', 'The AI trader chose to sell. Every number in its reason was checked against the data in the ' . (!empty($opt['ai_run']) ? '[AI decision report](/r/' . $opt['ai_run'] . ')' : 'AI decision report') . '.', []);
        }
        foreach ($c as $x) {
            if ($x['status'] === 'fail') {
                $hit[] = $x['label'];
            }
        }
        $decision = $hit ? 'SELL' : 'HOLD';
        $ctx->end($s, $hit ? 'warn' : 'ok', $hit ? 'Exit: ' . implode(', ', $hit) : 'No exit rule fired');
        $data = ['action' => 'sell', 'decision' => $decision, 'exit_rules' => $hit, 'position' => (int) $pos['id'], 'entry_run' => $pos['entry_run'], 'rules' => $R, 'mode' => $pos['mode'], 'book' => isset($opt['book']) ? $opt['book'] : 'rules', 'thesis' => !empty($opt['ai_exit']) && is_string($opt['ai_exit']) ? $opt['ai_exit'] : null, 'ai_run' => isset($opt['ai_run']) ? $opt['ai_run'] : null];
        if ($decision === 'SELL') {
            $fill = Trader::fillSell($ctx, $pos);
            if (!$fill['ok']) {
                $data['decision'] = 'HOLD';
                $data['exec_error'] = $fill['error'];
                $c[] = Risk::check('x_exec', 'Placing the sale', 'warn', 'The sale could not be placed: ' . $fill['error'] . ' The agent will try again on its next round.', []);
            } else {
                $f['out'] = $fill['e_sol'];
                $f['pnl'] = $L->derive('Result in SOL', round($fill['sol'] - (float) $pos['sol_in'], 6), 'sol', 'SOL received minus SOL spent on entry', [$fill['e_sol'], $f['sol_in']], ['display' => ($fill['sol'] - (float) $pos['sol_in'] >= 0 ? '+' : Format::MINUS) . rtrim(rtrim(number_format(abs($fill['sol'] - (float) $pos['sol_in']), 4, '.', ''), '0'), '.') . ' SOL']);
                $f['pnl_pct'] = $L->derive('Result in percent', round(($fill['sol'] / (float) $pos['sol_in'] - 1) * 100, 2), 'pct', 'SOL received divided by SOL spent, minus 1', [$fill['e_sol'], $f['sol_in']]);
                $data['fill'] = ['sol' => $fill['sol'], 'signature' => $fill['signature'], 'price' => $p];
            }
        }
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $c, 'risk' => null];
    }

    // ---------- Writer ----------

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $t = function ($k) use ($L, $g) {
            return $L->t($g($k));
        };
        $sym = Token::stripNums(strtoupper((string) $T['subject']['symbol']));
        $R = $d['rules'];
        $mode = $d['mode'] === 'live' ? 'live' : 'paper';
        $sections = [];
        if ($d['action'] === 'buy') {
            if ($d['decision'] === 'BUY') {
                $sum = '**Decision: buy ' . $sym . '.** The trading agent bought ' . $t('fill_tokens') . ' ' . $sym . ' for ' . $t('fill_sol') . ' at an entry price of ' . $t('entry') . ($mode === 'paper' ? ' (paper trade at the Jupiter quote)' : ' on Solana mainnet') . '. Every entry rule passed. It will sell at the stop of ' . $t('stop') . ' or the target of ' . $t('target') . '.';
            } else {
                $why = [];
                foreach ($T['checks'] as $c) {
                    if ($c['status'] === 'fail') {
                        $why[] = label_lc($c['label']);
                    }
                }
                $sum = '**Decision: skip ' . $sym . '.** ' . $t('rule_fails') . ' entry rule' . ((int) $L->v($g('rule_fails')) === 1 ? '' : 's') . ' failed: ' . Token::listJoin($why) . '. No order was placed.';
            }
            $m = [];
            if ($L->has($g('price'))) {
                $m[] = '- Price ' . $t('price') . ', DEX liquidity ' . $t('liq') . ', 24h volume ' . $t('vol24') . '.';
            }
            if ($L->has($g('pool_chg1h'))) {
                $m[] = '- Deepest pool: ' . $t('pool_chg1h') . ' in 1h and ' . $t('pool_chg24') . ' in 24h; the oldest active pool is ' . $t('pool_age') . ' old.';
            }
            if ($L->has($g('o_out'))) {
                $m[] = '- The order of ' . $t('size') . ' buys ' . $t('o_out') . ' ' . $sym . ' with ' . $t('o_impact') . ' price impact' . ($L->has($g('o_round')) ? ' and a round-trip cost of ' . $t('o_round') : '') . '.';
            }
            if ($m) {
                $sections[] = ['title' => 'Market and order', 'md' => implode("\n", $m)];
            }
            $dd = [];
            $risk = $T['risk'];
            $dd[] = '- Due diligence: ' . $risk['level'] . ' risk, score ' . $L->t($risk['e']['score']) . ', ' . $L->t($risk['e']['fails']) . ' failed and ' . $L->t($risk['e']['warns']) . ' caution among ' . $L->t($risk['e']['total']) . ' checks.';
            foreach ($T['dd_checks'] as $c) {
                if ($c['status'] === 'fail') {
                    $dd[] = '- ' . $c['label'] . ': ' . $c['detail'];
                }
            }
            $sections[] = ['title' => 'Due diligence', 'md' => implode("\n", array_slice($dd, 0, 7))];
            if ($d['decision'] === 'BUY') {
                $sections[] = ['title' => 'Exit plan', 'md' => implode("\n", [
                    '- Stop loss at ' . $t('stop') . ', ⟦' . $R['stop_loss'] . '%⟧ under the entry.',
                    '- Take profit at ' . $t('target') . ', ⟦' . $R['take_profit'] . '%⟧ over the entry.',
                    '- A trailing stop arms after a ⟦' . $R['trail_arm'] . '%⟧ gain and sells ⟦' . $R['trail'] . '%⟧ under the peak.',
                    '- The position also closes after ⟦' . (int) $R['max_hold_h'] . ' hours⟧, if more than ⟦' . $R['liq_exit'] . '%⟧ of liquidity is pulled, or if a newer report rates the token High risk.',
                ])];
            }
        } else {
            if ($d['decision'] === 'SELL') {
                $sum = '**Decision: sell ' . $sym . '.** Exit rule hit: ' . strtolower(Token::listJoin($d['exit_rules'])) . '. The agent sold ' . $t('tokens') . ' ' . $sym . ' for ' . $t('out') . ' after ' . $t('held') . ', a result of ' . $t('pnl') . ' or ' . $t('pnl_pct') . ($mode === 'paper' ? ' (paper trade at the Jupiter quote).' : ' on Solana mainnet.');
            } else {
                $sum = '**Decision: hold ' . $sym . '.** No exit rule fired' . (!empty($d['exec_error']) ? ' that could be executed' : '') . '. Price ' . $t('price') . ' against an entry of ' . $t('entry') . ' (' . $t('move') . ').';
            }
            $m = ['- Entry ' . $t('entry') . ' for ' . $t('sol_in') . '; price now ' . $t('price') . ($L->has($g('move')) ? ' (' . $t('move') . ')' : '') . '; peak ' . $t('peak') . '.'];
            if ($L->has($g('liq_chg'))) {
                $m[] = '- Liquidity ' . $t('liq') . ', ' . $t('liq_chg') . ' since entry.';
            }
            $m[] = '- Why it was bought: [the entry decision](/r/' . $d['entry_run'] . ').';
            $sections[] = ['title' => 'Position', 'md' => implode("\n", $m)];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }
}
