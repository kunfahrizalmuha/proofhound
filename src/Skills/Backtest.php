<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Solana;

// Backtest: replays the rule robot's price rules on a token's hourly
// candles from CoinGecko. Each trade pays the token's real round-trip cost,
// measured now on Jupiter. Rules that need history CoinGecko does not keep
// (liquidity, security flags, due diligence) are not replayed, and the memo says so.
class Backtest
{
    public static function collect(Ctx $ctx, string $mint): array
    {
        $L = $ctx->L;
        $R = Trade::rules();
        $s = $ctx->begin('fetch', 'Loading 1,000 hourly candles and the token from CoinGecko');
        $r = $ctx->cg->batch([
            'token' => CoinGecko::sToken($mint),
            'hour' => ['path' => '/onchain/networks/solana/tokens/' . $mint . '/ohlcv/hour', 'params' => ['aggregate' => 1, 'limit' => 1000, 'currency' => 'usd'], 'ttl' => 600, 'label' => 'Token OHLCV (hourly, 1,000 candles)', 'docs' => 'token-ohlcv-token-address'],
            'sol' => CoinGecko::sSimplePrice(['solana']),
        ]);
        if (!$r['token']['ok'] || !$r['hour']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko returned no candles');
            return ['ok' => false, 'error' => 'CoinGecko has no hourly candles for this token.'];
        }
        $ta = dig($r['token']['json'], 'data.attributes', []);
        $dec = (int) $ta['decimals'];
        $sym = Token::stripNums(strtoupper((string) $ta['symbol']));
        $subject = ['mint' => $mint, 'name' => $ta['name'], 'symbol' => $ta['symbol'], 'image' => isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null, 'decimals' => $dec];
        $hc = $r['hour']['call'];
        $rows = array_reverse((array) dig($r['hour']['json'], 'data.attributes.ohlcv_list', []));
        $n = count($rows);
        $ctx->end($s, $n >= 72 ? 'ok' : 'warn', $n . ' hourly candles');
        if ($n < 72) {
            return ['ok' => false, 'error' => 'Only ' . $n . ' hourly candles exist for this token; the backtest needs at least three days.'];
        }
        $f = [];
        $opts = ['call' => $hc, 'path' => 'data.attributes.ohlcv_list'];
        $f['candles'] = $L->derive('Hourly candles replayed', $n, 'count', 'Candles returned by the hourly OHLCV endpoint', [], $opts);
        $f['window'] = $L->derive('Backtest window', round(($rows[$n - 1][0] - $rows[0][0]) / 3600, 1), 'hours', 'Last candle time minus first candle time', [], $opts);

        // The cost of one round trip, measured now on Jupiter with a 1 SOL order.
        $s = $ctx->begin('quote', 'Measuring the round-trip cost on Jupiter today');
        $q = $ctx->jup->quotes(['buy' => ['in' => Solana::WSOL, 'out' => $mint, 'amount' => '1000000000', 'label' => 'Jupiter quote: buy with 1 SOL']]);
        $cost = null;
        if ($q['buy']['ok']) {
            $q2 = $ctx->jup->quotes(['sell' => ['in' => $mint, 'out' => Solana::WSOL, 'amount' => (string) $q['buy']['json']['outAmount'], 'label' => 'Jupiter quote: sell it straight back']]);
            if ($q2['sell']['ok']) {
                $back = (float) $q2['sell']['json']['outAmount'] / 1e9;
                $eBack = $L->add($q2['sell']['call'], 'SOL back from a 1 SOL round trip', round($back, 6), 'sol', 'outAmount');
                $cost = max(0.0, round((1 - $back) * 100, 3));
                $f['cost'] = $L->derive('Round-trip cost per trade', $cost, 'pct_abs', '1 SOL minus the SOL returned by buying and selling straight back, as a percent', [$eBack]);
            }
        }
        if ($cost === null) {
            $cost = 2.0;
            $f['cost'] = $L->derive('Round-trip cost per trade', $cost, 'pct_abs', 'Jupiter had no route today, so an assumed cost is used', [], ['note' => 'Assumed']);
        }
        $ctx->end($s, 'ok', 'Round trip costs ' . $cost . '%');

        // Replay.
        $s = $ctx->begin('score', 'Replaying the entry and exit rules hour by hour');
        $trades = [];
        $pos = null;
        $cool = -1;
        $eq = 1.0;
        $peakEq = 1.0;
        $maxDd = 0.0;
        $curve = [];
        for ($i = 24; $i < $n; $i++) {
            list($t, $o, $hi, $lo, $c, $v) = array_map('floatval', $rows[$i]);
            if ($pos) {
                $exit = null;
                $px = null;
                $stop = $pos['entry'] * (1 - $R['stop_loss'] / 100);
                $target = $pos['entry'] * (1 + $R['take_profit'] / 100);
                // Stop first within a candle: the cautious assumption when both levels are touched.
                if ($lo <= $stop) {
                    $exit = 'Stop loss';
                    $px = min($o, $stop);
                } else {
                    $armed = $pos['peak'] >= $pos['entry'] * (1 + $R['trail_arm'] / 100);
                    $trailPx = $pos['peak'] * (1 - $R['trail'] / 100);
                    if ($armed && $lo <= $trailPx) {
                        $exit = 'Trailing stop';
                        $px = min($o, $trailPx);
                    } elseif ($hi >= $target) {
                        $exit = 'Take profit';
                        $px = max($o, $target);
                    } elseif ($t - $pos['t'] >= $R['max_hold_h'] * 3600) {
                        $exit = 'Time limit';
                        $px = $c;
                    }
                }
                $pos['peak'] = max($pos['peak'], $hi);
                if ($exit) {
                    $ret = ($px / $pos['entry']) * (1 - $cost / 100) - 1;
                    $eq *= 1 + $ret;
                    $trades[] = ['t0' => $pos['t'], 'p0' => $pos['entry'], 'i0' => $pos['i'], 't1' => $t, 'p1' => $px, 'i1' => $i, 'reason' => $exit, 'ret' => $ret * 100];
                    $pos = null;
                    $cool = $i + 12;
                }
            } elseif ($i >= $cool) {
                $prev = (float) $rows[$i - 1][4];
                $day = (float) $rows[$i - 24][4];
                $vol24 = 0.0;
                for ($k = $i - 23; $k <= $i; $k++) {
                    $vol24 += (float) $rows[$k][5];
                }
                $chg24 = $day > 0 ? ($c / $day - 1) * 100 : 0;
                if ($c > $prev && $chg24 >= $R['min_chg24'] && $chg24 <= $R['max_chg24'] && $vol24 >= $R['min_vol']) {
                    $pos = ['t' => $t, 'entry' => $c, 'peak' => $c, 'i' => $i];
                }
            }
            $mark = $pos ? $eq * ($c / $pos['entry']) : $eq;
            $peakEq = max($peakEq, $mark);
            $maxDd = min($maxDd, $mark / $peakEq - 1);
            $curve[] = [(int) $t, round(($mark - 1) * 100, 3)];
        }
        if ($pos) {
            $c = (float) $rows[$n - 1][4];
            $ret = ($c / $pos['entry']) * (1 - $cost / 100) - 1;
            $eq *= 1 + $ret;
            $trades[] = ['t0' => $pos['t'], 'p0' => $pos['entry'], 'i0' => $pos['i'], 't1' => $rows[$n - 1][0], 'p1' => $c, 'i1' => $n - 1, 'reason' => 'Still open, marked at the last close', 'ret' => $ret * 100];
        }
        $first = (float) $rows[24][4];
        $last = (float) $rows[$n - 1][4];
        $wins = 0;
        foreach ($trades as $tr) {
            $wins += $tr['ret'] > 0 ? 1 : 0;
        }
        $f['trades'] = $L->derive('Trades the rules would have made', count($trades), 'count', 'Entries signalled by the rules over the window', [], $opts);
        $f['wins'] = $L->derive('Winning trades', $wins, 'count', 'Trades with a positive return after costs', [$f['trades']]);
        $f['ret'] = $L->derive('Strategy return after costs', round(($eq - 1) * 100, 2), 'pct', 'Product of (1 + each trade return after the round-trip cost), minus 1; all-in on each signal', [$f['trades'], $f['cost']], $opts);
        $f['hold'] = $L->derive('Buy and hold over the same window', round(($last / $first - 1) * 100, 2), 'pct', 'Last close divided by the close where the replay starts, minus 1', [], $opts);
        $f['dd'] = $L->derive('Deepest drawdown of the strategy', round($maxDd * 100, 2), 'pct', 'Lowest marked equity divided by its running peak, minus 1', [], $opts);
        $ctx->end($s, 'ok', count($trades) . ' trades, ' . round(($eq - 1) * 100, 1) . '% after costs');

        $rowsT = [];
        $marks = [];
        foreach (array_slice($trades, -20) as $k => $tr) {
            $e = $L->derive($sym . ' backtest trade ' . ($k + 1) . ' return', round($tr['ret'], 2), 'pct', 'Exit price divided by entry price, times (1 minus the round-trip cost), minus 1', [$f['cost']], ['call' => $hc, 'path' => 'data.attributes.ohlcv_list[' . ($n - 1 - $tr['i0']) . '..' . ($n - 1 - $tr['i1']) . ']']);
            $rowsT[] = [gmdate('M j, H:i', (int) $tr['t0']), ['t' => Format::usd($tr['p0'])], gmdate('M j, H:i', (int) $tr['t1']), ['t' => Format::usd($tr['p1'])], $tr['reason'], ['chg' => $tr['ret'], 'e' => $e]];
            $marks[] = [(int) $tr['t0'], 'buy'];
            if (strpos($tr['reason'], 'Still open') !== 0) {
                $marks[] = [(int) $tr['t1'], 'sell'];
            }
        }
        $price = [];
        for ($i = 24; $i < $n; $i++) {
            $price[] = [(int) $rows[$i][0], (float) $rows[$i][4]];
        }
        $data = [
            'rules' => $R,
            'cost' => $cost,
            'charts' => [
                ['title' => 'Price with the trades', 'sub' => 'Hourly close from CoinGecko; triangles mark where the rules bought and sold.', 'call' => $hc, 'points' => $price, 'label' => 'Hourly close', 'date' => 'M j, H:i', 'marks' => $marks],
                ['title' => 'Strategy return', 'sub' => 'Marked every hour, after the round-trip cost of each trade.', 'points' => $curve, 'label' => 'Return', 'kind' => 'pct', 'date' => 'M j, H:i', 'no_credit' => true],
            ],
            'tables' => [
                ['title' => 'Trades', 'sub' => 'Entries at the hourly close; exits at the stop, target or trailing level inside the candle.', 'call' => $hc, 'cols' => ['Bought', ['t' => 'Entry', 'num' => true], 'Sold', ['t' => 'Exit', 'num' => true], ['t' => 'Why', 'hide' => true], ['t' => 'Return', 'num' => true]], 'rows' => array_reverse($rowsT), 'no_credit' => true],
            ],
        ];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $R = $T['data']['rules'];
        $sym = Token::stripNums(strtoupper((string) $T['subject']['symbol']));
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $n = (int) $L->v($f['trades']);
        $sum = 'Over ' . $t('window') . ' of hourly candles, the rule robot\'s price rules would have made ' . $t('trades') . ' trade' . ($n === 1 ? '' : 's') . ' on ' . $sym
            . ($n ? ', ' . $t('wins') . ' of them winners, for ' . $t('ret') . ' after a round-trip cost of ' . $t('cost') . ' per trade' : '')
            . '. Simply holding ' . $sym . ' returned ' . $t('hold') . ' over the same window.'
            . ($n ? ' The deepest drawdown along the way was ' . $t('dd') . '.' : '');
        $sections = [];
        $sections[] = ['title' => 'Rules replayed', 'md' => implode("\n", [
            '- Buy at the hourly close when the last hour rose, 24h change is between ⟦' . $R['min_chg24'] . '%⟧ and ⟦' . $R['max_chg24'] . '%⟧, and 24h candle volume is at least ⟦' . Format::usd($R['min_vol'], true) . '⟧.',
            '- Sell at a ⟦−' . $R['stop_loss'] . '%⟧ stop, a ⟦+' . $R['take_profit'] . '%⟧ target, a ⟦' . $R['trail'] . '%⟧ trailing stop after ⟦+' . $R['trail_arm'] . '%⟧, or after ⟦' . (int) $R['max_hold_h'] . ' hours⟧. A cooldown of ⟦12 hours⟧ follows each exit.',
            '- When a candle touches both the stop and the target, the stop is assumed to fill first.',
        ])];
        $sections[] = ['title' => 'What this does not test', 'md' => implode("\n", [
            '- Liquidity, holder and security checks use today\'s data in the live agent; CoinGecko does not keep their history, so they are not replayed here.',
            '- The round-trip cost is today\'s cost for an order of ⟦1 SOL⟧. Costs were different in the past, and larger orders cost more.',
            '- Past results on one token say little about the next trade. Treat this as a check of the rules, not a forecast.',
        ])];
        return ['summary' => $sum, 'sections' => $sections];
    }
}
