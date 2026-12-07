<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Store;

// Post-mortem: what happened to a token that collapsed. Rebuilds the timeline
// from hourly candles, compares liquidity and holders with Proofhound's earlier
// report on it, and names who sold. Written automatically when a token the agent
// decided on crashes, so its past calls are held to account.
class PostMortem
{
    public static function collect(Ctx $ctx, string $mint): array
    {
        $L = $ctx->L;
        $s = $ctx->begin('fetch', 'Pulling a week of candles, pools, trades and holders from CoinGecko');
        $r = $ctx->cg->batch([
            'token' => CoinGecko::sToken($mint),
            'pools' => CoinGecko::sPools($mint),
            'hour' => CoinGecko::sOhlcv($mint, 'hour', 1, 168),
            'trades' => CoinGecko::sTrades($mint, 0),
            'holders' => CoinGecko::sHolders($mint),
        ]);
        if (!$r['token']['ok']) {
            $ctx->end($s, 'error', 'No token data');
            return ['ok' => false, 'error' => 'CoinGecko has no Solana data for this token.'];
        }
        $ctx->end($s, 'ok', 'Data loaded');
        $ta = dig($r['token']['json'], 'data.attributes', []);
        $tc = $r['token']['call'];
        $sym = Token::stripNums(strtoupper((string) $ta['symbol']));
        $subject = ['mint' => $mint, 'name' => $ta['name'], 'symbol' => $ta['symbol'], 'image' => isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null, 'decimals' => (int) $ta['decimals']];
        $f = [];
        $f['price'] = $L->add($tc, 'Price now', num($ta['price_usd']), 'usd', 'data.attributes.price_usd');
        $f['liq'] = $L->add($tc, 'DEX liquidity now', num($ta['total_reserve_in_usd']), 'usd_c', 'data.attributes.total_reserve_in_usd');
        $data = ['timeline' => []];

        // Timeline from hourly candles: the peak, the worst hour, the fall since.
        $s = $ctx->begin('score', 'Rebuilding the timeline from hourly candles');
        $rows = $r['hour']['ok'] ? array_reverse((array) dig($r['hour']['json'], 'data.attributes.ohlcv_list', [])) : [];
        $hc = $r['hour']['call'];
        if (count($rows) >= 6) {
            $peak = null;
            $worst = null;
            foreach ($rows as $i => $row) {
                if ($peak === null || (float) $row[4] > (float) $rows[$peak][4]) {
                    $peak = $i;
                }
                if ($i > 0 && (float) $rows[$i - 1][4] > 0) {
                    $d = ((float) $row[4] / (float) $rows[$i - 1][4] - 1) * 100;
                    if ($worst === null || $d < $worst['d']) {
                        $worst = ['i' => $i, 'd' => $d];
                    }
                }
            }
            $n = count($rows);
            $opts = function ($i) use ($hc, $n) {
                return ['call' => $hc, 'path' => 'data.attributes.ohlcv_list[' . ($n - 1 - $i) . ']'];
            };
            $f['peak'] = $L->derive('Highest hourly close in the week', (float) $rows[$peak][4], 'usd', 'Maximum close across the hourly candles', [], $opts($peak));
            $f['peak_ago'] = $L->derive('Time since the peak', round((time() - (int) $rows[$peak][0]) / 3600, 1), 'hours', 'Now minus the time of the peak candle', [], $opts($peak));
            $f['from_peak'] = $L->derive('Fall from the peak', round(((float) $rows[$n - 1][4] / (float) $rows[$peak][4] - 1) * 100, 2), 'pct', 'Last close divided by the peak close, minus 1', [$f['peak']], $opts($n - 1));
            if ($worst) {
                $f['worst'] = $L->derive('Worst single hour', round($worst['d'], 2), 'pct', 'Largest close-to-close fall between two hourly candles', [], $opts($worst['i']));
                $f['worst_ago'] = $L->derive('Time since the worst hour', round((time() - (int) $rows[$worst['i']][0]) / 3600, 1), 'hours', 'Now minus the time of that candle', [], $opts($worst['i']));
                $f['worst_vol'] = $L->derive('Volume in the worst hour', round((float) $rows[$worst['i']][5], 2), 'usd_c', 'USD volume of that candle', [], $opts($worst['i']));
                $data['worst_t'] = (int) $rows[$worst['i']][0];
            }
            $pts = [];
            foreach ($rows as $row) {
                $pts[] = [(int) $row[0], (float) $row[4]];
            }
            $data['charts'][] = ['title' => 'The last week, hour by hour', 'sub' => 'Hourly close from CoinGecko. The marker shows the worst hour.', 'call' => $hc, 'points' => $pts, 'label' => 'Hourly close', 'date' => 'M j, H:i', 'marks' => $worst ? [[(int) $rows[$worst['i']][0], 'sell']] : []];
        }

        // What Proofhound said before.
        $prev = Db::one("SELECT id, kind, created_at, risk_level, risk_score FROM runs WHERE mint = ? AND kind IN ('token', 'guard', 'trade', 'move') AND created_at < ? ORDER BY created_at DESC LIMIT 1", [$mint, time() - 1800]);
        $outcome = Db::one('SELECT run_id, kind, label, price0, liq0, t0 FROM outcomes WHERE mint = ? ORDER BY t0 DESC LIMIT 1', [$mint]);
        $then = null;
        if ($prev) {
            $rep = Store::report($prev['id']);
            if ($rep) {
                $keep = [];
                foreach ($rep['evidence'] as $e) {
                    if (in_array($e['label'], ['Price', 'DEX liquidity across all pools', 'Supply held by the top 10 holders', 'Holder count', 'Risk score'], true)) {
                        $keep[$e['label']] = $e;
                    }
                }
                $src = $L->addSource('Earlier Proofhound report ' . $prev['id'], '/r/' . $prev['id'], ['id' => $prev['id'], 'kind' => $prev['kind'], 'created_at' => iso_time($prev['created_at']), 'risk_level' => $prev['risk_level'], 'evidence' => array_values($keep)]);
                $then = ['id' => $prev['id'], 'kind' => $prev['kind'], 'at' => (int) $prev['created_at'], 'level' => $prev['risk_level'], 'title' => $rep['title'], 'decision' => isset($rep['data']['decision']) ? $rep['data']['decision'] : null];
                $then['phrase'] = self::phrase($then['kind'], $then['level'], $then['decision']);
                foreach ($keep as $label => $e) {
                    $f['then_' . md5($label)] = $L->add($src, 'Then: ' . $label, $e['value'], $e['unit'], 'evidence.' . $e['id'], ['display' => $e['display']]);
                }
                $f['then_ago'] = $L->derive('Time since the earlier report', round((time() - (int) $prev['created_at']) / 3600, 1), 'hours', 'Now minus the earlier report time', [], ['call' => $src, 'path' => 'created_at']);
                $pk = 'then_' . md5('Price');
                $lk = 'then_' . md5('DEX liquidity across all pools');
                if (isset($f[$pk]) && $L->v($f[$pk]) > 0 && $L->has($f['price'])) {
                    $f['since_price'] = $L->derive('Price change since the earlier report', round(($L->v($f['price']) / $L->v($f[$pk]) - 1) * 100, 2), 'pct', 'Price now divided by the price in the earlier report, minus 1', [$f['price'], $f[$pk]]);
                }
                if (isset($f[$lk]) && $L->v($f[$lk]) > 0 && $L->has($f['liq'])) {
                    $f['since_liq'] = $L->derive('Liquidity change since the earlier report', round(($L->v($f['liq']) / $L->v($f[$lk]) - 1) * 100, 2), 'pct', 'Liquidity now divided by liquidity in the earlier report, minus 1', [$f['liq'], $f[$lk]]);
                }
                $data['then_holders'] = isset($rep['data']['holders']) ? array_column($rep['data']['holders'], 'address') : [];
            }
        } elseif ($outcome) {
            $src = $L->addSource('Proofhound track record entry for ' . $outcome['run_id'], '/r/' . $outcome['run_id'], $outcome);
            $then = ['id' => $outcome['run_id'], 'kind' => $outcome['kind'], 'at' => (int) $outcome['t0'], 'level' => null, 'title' => null, 'decision' => $outcome['label']];
            $then['phrase'] = self::phrase($outcome['kind'], in_array($outcome['label'], ['Low', 'Moderate', 'High', 'Critical'], true) ? $outcome['label'] : null, $outcome['label']);
            $f['then_ago'] = $L->derive('Time since the decision', round((time() - (int) $outcome['t0']) / 3600, 1), 'hours', 'Now minus the decision time', [], ['call' => $src, 'path' => 't0']);
            $f['then_price'] = $L->add($src, 'Then: Price', (float) $outcome['price0'], 'usd', 'price0');
            if ($outcome['liq0']) {
                $f['then_liq'] = $L->add($src, 'Then: DEX liquidity', (float) $outcome['liq0'], 'usd_c', 'liq0');
                if ($L->has($f['liq'])) {
                    $f['since_liq'] = $L->derive('Liquidity change since the decision', round(($L->v($f['liq']) / (float) $outcome['liq0'] - 1) * 100, 2), 'pct', 'Liquidity now divided by liquidity at the decision, minus 1', [$f['liq'], $f['then_liq']]);
                }
            }
            if ($L->has($f['price'])) {
                $f['since_price'] = $L->derive('Price change since the decision', round(($L->v($f['price']) / (float) $outcome['price0'] - 1) * 100, 2), 'pct', 'Price now divided by the price at the decision, minus 1', [$f['price'], $f['then_price']]);
            }
        }
        $data['then'] = $then;

        // Who sold: concentration of sell volume in the trade sample, and earlier top holders among the sellers.
        if ($r['trades']['ok']) {
            $trc = $r['trades']['call'];
            $sellers = [];
            $sellVol = 0.0;
            $buyVol = 0.0;
            foreach ((array) dig($r['trades']['json'], 'data', []) as $t) {
                $a = $t['attributes'];
                $v = (float) num($a['volume_in_usd']);
                if ($a['kind'] === 'sell') {
                    $sellers[$a['tx_from_address']] = (isset($sellers[$a['tx_from_address']]) ? $sellers[$a['tx_from_address']] : 0) + $v;
                    $sellVol += $v;
                } else {
                    $buyVol += $v;
                }
            }
            arsort($sellers);
            $o = ['call' => $trc, 'path' => 'data[*].attributes'];
            if ($sellVol + $buyVol > 0) {
                $f['sell_share'] = $L->derive('Sell share of recent volume', round(100 * $sellVol / ($sellVol + $buyVol), 1), 'pct_abs', 'Sell volume divided by all volume in the trade sample', [], $o);
            }
            if ($sellVol > 0) {
                $f['top3_sell'] = $L->derive('Sell volume from the three largest sellers', round(100 * array_sum(array_slice($sellers, 0, 3)) / $sellVol, 1), 'pct_abs', 'Volume of the three wallets that sold most, divided by all sell volume in the sample', [], $o);
                $rowsS = [];
                $holdersThen = isset($data['then_holders']) ? $data['then_holders'] : [];
                $formerSold = 0;
                foreach (array_slice($sellers, 0, 6, true) as $w => $v) {
                    $was = in_array($w, $holdersThen, true);
                    $formerSold += $was ? 1 : 0;
                    $rowsS[] = [['addr' => $w], ['t' => \Proofhound\Format::usd($v, true)], $was ? ['badge' => 'warn', 't' => 'Top holder earlier'] : ''];
                }
                if ($holdersThen) {
                    $f['former_sold'] = $L->derive('Earlier top-10 holders among the six largest sellers', $formerSold, 'count', 'Sellers whose address was in the earlier report\'s top 10 holders', [], $o);
                }
                $data['tables'][] = ['title' => 'Largest recent sellers', 'sub' => 'From the latest trades across all pools.', 'call' => $trc, 'cols' => ['Wallet', ['t' => 'Sold', 'num' => true], 'Note'], 'rows' => $rowsS];
            }
        }

        // Classify.
        $fp = isset($f['from_peak']) ? $L->v($f['from_peak']) : null;
        $sl = isset($f['since_liq']) ? $L->v($f['since_liq']) : null;
        $sp = isset($f['since_price']) ? $L->v($f['since_price']) : $fp;
        $kind = 'no_crash';
        if (($sl !== null && $sl <= -70) || ((float) $L->v($f['liq']) < 1000)) {
            $kind = 'rug';
        } elseif ($sp !== null && $sp <= -50) {
            $kind = (isset($f['top3_sell']) && $L->v($f['top3_sell']) >= 50) ? 'dump' : 'collapse';
        } elseif ($sp !== null && $sp <= -25) {
            $kind = 'fade';
        }
        $data['verdict'] = $kind;
        $ctx->end($s, 'ok', ['rug' => 'Liquidity was pulled', 'dump' => 'Concentrated selling', 'collapse' => 'Broad collapse', 'fade' => 'Slow fade', 'no_crash' => 'No crash'][$kind]);
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $sym = Token::stripNums(strtoupper((string) $T['subject']['symbol']));
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        $lead = [
            'rug' => '**Liquidity was pulled from ' . $sym . '.**',
            'dump' => '**' . $sym . ' collapsed under concentrated selling.**',
            'collapse' => '**' . $sym . ' collapsed.**',
            'fade' => '**' . $sym . ' faded but has not collapsed.**',
            'no_crash' => '**' . $sym . ' has not crashed.**',
        ][$d['verdict']];
        $p = [$lead];
        if ($has('price')) {
            $p[] = 'It trades at ' . $t('price') . ' with ' . $t('liq') . ' of DEX liquidity' . ($has('from_peak') ? ', ' . $t('from_peak') . ' from its weekly peak of ' . $t('peak') : '') . '.';
        }
        if ($d['then']) {
            $p[] = 'Proofhound last looked at it ' . $t('then_ago') . ' ago, when ' . $d['then']['phrase'] . ($has('since_price') ? '; since then price moved ' . $t('since_price') . ($has('since_liq') ? ' and liquidity ' . $t('since_liq') : '') : '') . '.';
        }
        $sections = [];
        $tl = [];
        if ($has('peak')) {
            $tl[] = '- Peak: ' . $t('peak') . ', ' . $t('peak_ago') . ' ago.';
        }
        if ($has('worst')) {
            $tl[] = '- Worst hour: ' . $t('worst') . ', ' . $t('worst_ago') . ' ago, on ' . $t('worst_vol') . ' of volume.';
        }
        if ($has('from_peak')) {
            $tl[] = '- Now: ' . $t('price') . ', ' . $t('from_peak') . ' from the peak.';
        }
        if ($tl) {
            $sections[] = ['title' => 'Timeline', 'md' => implode("\n", $tl)];
        }
        $who = [];
        if ($has('sell_share')) {
            $who[] = '- Sells were ' . $t('sell_share') . ' of recent volume' . ($has('top3_sell') ? '; the three largest sellers made ' . $t('top3_sell') . ' of it' : '') . '.';
        }
        if ($has('former_sold')) {
            $who[] = '- ' . $t('former_sold') . ' of the six largest sellers were top-10 holders in the earlier report.';
        }
        if ($has('since_liq')) {
            $who[] = '- Liquidity changed ' . $t('since_liq') . ' since the earlier look, to ' . $t('liq') . '.';
        }
        if ($who) {
            $sections[] = ['title' => 'Who sold and what moved', 'md' => implode("\n", $who)];
        }
        if ($d['then']) {
            $sections[] = ['title' => 'What Proofhound said before', 'md' => '- ' . ($d['then']['title'] ? $d['then']['title'] : 'The earlier decision') . ': [open the earlier report](/r/' . $d['then']['id'] . '). Judge the call against what happened.'];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    private static function phrase($kind, $level, $decision): string
    {
        if ($kind === 'token' && $level) {
            return 'due diligence rated it ' . $level . ' risk';
        }
        if ($kind === 'trade') {
            return $decision === 'BUY' ? 'the rule robot bought it' : 'the rule robot passed on it';
        }
        if ($kind === 'guard') {
            return 'the Swap Guard decided ' . strtolower((string) $decision);
        }
        if ($kind === 'scout') {
            return $decision === 'keep' ? 'the scout kept it for a closer look' : 'the scout dropped it';
        }
        return 'it explained a price move';
    }

    // Called by the background loop: write a post-mortem for the latest crash among tokens the agent decided on.
    public static function autoTrigger(): array
    {
        $rows = Db::all("SELECT mint, symbol, kind, label, price0, liq0, p_24h, l_24h, p_1h, l_1h FROM outcomes WHERE t0 > ? AND kind IN ('token', 'guard', 'trade', 'scout') ORDER BY t0 DESC LIMIT 400", [time() - 8 * 86400]);
        foreach ($rows as $o) {
            if ($o['kind'] === 'scout' && $o['label'] !== 'keep') {
                continue;
            }
            $p = $o['p_24h'] !== null ? (float) $o['p_24h'] : ($o['p_1h'] !== null ? (float) $o['p_1h'] : null);
            $l = $o['l_24h'] !== null ? (float) $o['l_24h'] : ($o['l_1h'] !== null ? (float) $o['l_1h'] : null);
            if ($p === null) {
                continue;
            }
            $crashed = ($p > 0 && $p <= 0.5 * (float) $o['price0']) || ($l !== null && (float) $o['liq0'] > 0 && $l <= 0.3 * (float) $o['liq0']);
            if (!$crashed) {
                continue;
            }
            if (Db::one("SELECT id FROM runs WHERE kind = 'postmortem' AND mint = ? AND created_at > ?", [$o['mint'], time() - 7 * 86400])) {
                continue;
            }
            $res = \Proofhound\Agent::run('post-mortem ' . $o['mint'], null, ['kind' => 'postmortem', 'mint' => $o['mint'], 'source' => 'cron', 'no_llm' => true]);
            if ($res['ok']) {
                \Proofhound\Notify::send('Proofhound post-mortem: ' . strtoupper((string) $o['symbol']), \Proofhound\Markdown::plain($res['report']['summary']), \Proofhound\Agent::publicUrl('/r/' . $res['id']));
            }
            return ['written' => $res['ok'] ? $res['id'] : null, 'mint' => $o['mint']];
        }
        return ['written' => null];
    }
}
