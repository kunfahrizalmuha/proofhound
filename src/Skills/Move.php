<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;

// "Why did it move?" Explains a price move from price action, trade flow,
// liquidity events, market and sector moves, trending status and CoinGecko
// insights. Drivers are ranked by a fixed rule, never guessed.
class Move
{
    public static function collect(Ctx $ctx, string $mint): array
    {
        $L = $ctx->L;
        $f = [];
        $data = ['hourly' => [], 'drivers' => [], 'trades' => [], 'new_pools' => [], 'insights' => [], 'pools' => []];

        $s = $ctx->begin('fetch', 'Pulling candles, trades, pools and market context from CoinGecko');
        $r = $ctx->cg->batch([
            'token' => CoinGecko::sToken($mint),
            'hour' => CoinGecko::sOhlcv($mint, 'hour', 1, 72),
            'trades' => CoinGecko::sTrades($mint, 100),
            'pools' => CoinGecko::sPools($mint),
            'trending' => CoinGecko::sTrendingPools('24h'),
            'sol' => CoinGecko::sSimplePrice(['solana']),
            'cats' => CoinGecko::sCategories(),
        ]);
        if (!$r['token']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko returned no onchain data for this mint');
            return ['ok' => false, 'error' => 'CoinGecko has no Solana market data for this mint.'];
        }
        $ctx->end($s, 'ok', 'Candles, ' . count((array) dig($r['trades']['json'], 'data', [])) . ' recent large trades and ' . count((array) dig($r['pools']['json'], 'data', [])) . ' pools loaded');

        $ta = dig($r['token']['json'], 'data.attributes', []);
        $tc = $r['token']['call'];
        $coinId = !empty($ta['coingecko_coin_id']) ? $ta['coingecko_coin_id'] : null;
        $subject = ['mint' => $mint, 'name' => $ta['name'], 'symbol' => $ta['symbol'], 'image' => (isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false) ? $ta['image_url'] : null, 'coin_id' => $coinId];
        $f['price'] = $L->add($tc, 'Price', num($ta['price_usd']), 'usd', 'data.attributes.price_usd');
        $f['vol24'] = $L->add($tc, '24h DEX volume', num(dig($ta, 'volume_usd.h24')), 'usd_c', 'data.attributes.volume_usd.h24');
        $f['liq'] = $L->add($tc, 'DEX liquidity across all pools', num(dig($ta, 'total_reserve_in_usd')), 'usd_c', 'data.attributes.total_reserve_in_usd');

        // Pools: deepest pool changes, and pools created in the last 72 hours.
        if ($r['pools']['ok']) {
            $pc = $r['pools']['call'];
            $rows = (array) dig($r['pools']['json'], 'data', []);
            $best = null;
            foreach ($rows as $i => $p) {
                $liq = (float) num(dig($p, 'attributes.reserve_in_usd'));
                if ($best === null || $liq > $best[1]) {
                    $best = [$i, $liq];
                }
                $created = strtotime((string) dig($p, 'attributes.pool_created_at'));
                if ($created && $created > time() - 72 * 3600 && $liq >= 1000) {
                    $data['new_pools'][] = [
                        'name' => dig($p, 'attributes.name'),
                        'dex' => dig($p, 'relationships.dex.data.id'),
                        'created' => $created,
                        'liq' => $liq,
                        'e' => $L->add($pc, 'Liquidity of a pool created in the last 72h', $liq, 'usd_c', 'data.' . $i . '.attributes.reserve_in_usd'),
                    ];
                }
                $data['pools'][] = ['address' => dig($p, 'attributes.address'), 'name' => dig($p, 'attributes.name')];
            }
            if ($best) {
                $bi = $best[0];
                $f['chg1h'] = $L->add($pc, '1h price change (deepest pool)', num(dig($rows[$bi], 'attributes.price_change_percentage.h1')), 'pct', 'data.' . $bi . '.attributes.price_change_percentage.h1');
                $f['chg6h'] = $L->add($pc, '6h price change (deepest pool)', num(dig($rows[$bi], 'attributes.price_change_percentage.h6')), 'pct', 'data.' . $bi . '.attributes.price_change_percentage.h6');
                $f['pool_chg24'] = $L->add($pc, '24h price change (deepest pool)', num(dig($rows[$bi], 'attributes.price_change_percentage.h24')), 'pct', 'data.' . $bi . '.attributes.price_change_percentage.h24');
            }
            $f['new_pools'] = $L->derive('Pools created in the last 72h', count($data['new_pools']), 'count', 'Pools with pool_created_at in the last 72 hours and at least 1,000 USD of liquidity', [], ['call' => $pc, 'path' => 'data[*].attributes.pool_created_at']);
        }

        // Hourly candles: the sharpest hour in the last 24h, and volume against the prior 48h.
        if ($r['hour']['ok']) {
            $hc = $r['hour']['call'];
            $list = array_reverse((array) dig($r['hour']['json'], 'data.attributes.ohlcv_list', []));
            foreach ($list as $row) {
                $data['hourly'][] = [(int) $row[0], (float) $row[1], (float) $row[2], (float) $row[3], (float) $row[4], (float) $row[5]];
            }
            $data['hourly_call'] = $hc;
            $n = count($list);
            if ($n >= 6) {
                $last24 = array_slice($list, -24);
                $prior = array_slice($list, 0, max(0, $n - 24));
                $big = null;
                foreach ($last24 as $row) {
                    $o = (float) $row[1];
                    if ($o <= 0) {
                        continue;
                    }
                    $chg = ((float) $row[4] / $o - 1) * 100;
                    if ($big === null || abs($chg) > abs($big[1])) {
                        $big = [(int) $row[0], $chg];
                    }
                }
                if ($big) {
                    $f['big_hour'] = $L->derive('Largest one-hour move in the last 24h', round($big[1], 2), 'pct', 'Close divided by open, minus 1, for the hourly candle with the largest absolute change', [], ['call' => $hc, 'path' => 'data.attributes.ohlcv_list[*]']);
                    $data['big_hour_ts'] = $big[0];
                }
                $v24 = 0.0;
                foreach ($last24 as $row) {
                    $v24 += (float) $row[5];
                }
                $vp = 0.0;
                foreach ($prior as $row) {
                    $vp += (float) $row[5];
                }
                $f['v24_candles'] = $L->derive('Volume in the last 24 hourly candles', round($v24, 2), 'usd_c', 'Sum of candle volume over the last 24 hours', [], ['call' => $hc, 'path' => 'data.attributes.ohlcv_list[*][5]']);
                if (count($prior) >= 12 && $vp > 0) {
                    $perDay = $vp / (count($prior) / 24);
                    $f['vol_ratio'] = $L->derive('Volume versus the prior daily average', round($v24 / $perDay, 2), 'ratio', 'Last 24h candle volume divided by the average daily volume of the earlier candles', [$f['v24_candles']], ['call' => $hc]);
                }
                $first = (float) $last24[0][1];
                $lastC = (float) $last24[count($last24) - 1][4];
                if ($first > 0) {
                    $f['calc24'] = $L->derive('24h change from hourly candles', round(($lastC / $first - 1) * 100, 2), 'pct', 'Latest close divided by the open 24 candles earlier, minus 1', [], ['call' => $hc, 'path' => 'data.attributes.ohlcv_list']);
                }
            }
        }

        // Trades over 100 USD: who was on each side.
        if ($r['trades']['ok']) {
            $trc = $r['trades']['call'];
            $buy = 0.0;
            $sell = 0.0;
            $wallets = [];
            $largest = null;
            $oldest = null;
            foreach ((array) dig($r['trades']['json'], 'data', []) as $i => $t) {
                $a = $t['attributes'];
                if (!empty($a['is_anomalous'])) {
                    continue;
                }
                $v = (float) num($a['volume_in_usd']);
                if ($a['kind'] === 'buy') {
                    $buy += $v;
                } else {
                    $sell += $v;
                }
                $wallets[$a['tx_from_address']] = true;
                $ts = strtotime($a['block_timestamp']);
                $oldest = $oldest === null ? $ts : min($oldest, $ts);
                if ($largest === null || $v > $largest['v']) {
                    $largest = ['v' => $v, 'kind' => $a['kind'], 'ts' => $ts, 'i' => $i, 'wallet' => $a['tx_from_address'], 'tx' => $a['tx_hash']];
                }
            }
            if ($buy + $sell > 0) {
                $f['t_buy'] = $L->derive('Buy volume in recent large trades', round($buy, 2), 'usd_c', 'Sum of volume_in_usd for buy trades over 100 USD', [], ['call' => $trc, 'path' => 'data[*].attributes.volume_in_usd']);
                $f['t_sell'] = $L->derive('Sell volume in recent large trades', round($sell, 2), 'usd_c', 'Sum of volume_in_usd for sell trades over 100 USD', [], ['call' => $trc, 'path' => 'data[*].attributes.volume_in_usd']);
                $f['t_buy_share'] = $L->derive('Buy share of large-trade volume', round(100 * $buy / ($buy + $sell), 1), 'pct_abs', 'Buy volume divided by buy plus sell volume', [$f['t_buy'], $f['t_sell']]);
                $f['t_wallets'] = $L->derive('Distinct wallets in recent large trades', count($wallets), 'count', 'Distinct tx_from_address values', [], ['call' => $trc, 'path' => 'data[*].attributes.tx_from_address']);
                $f['t_hours'] = $L->derive('Time span of the trade sample', round((time() - $oldest) / 3600, 1), 'hours', 'Now minus the oldest block_timestamp in the sample', [], ['call' => $trc, 'path' => 'data[*].attributes.block_timestamp']);
                $f['t_largest'] = $L->add($trc, 'Largest single trade', round($largest['v'], 2), 'usd_c', 'data.' . $largest['i'] . '.attributes.volume_in_usd');
                $data['largest_trade'] = $largest;
            }
        }

        if ($r['sol']['ok']) {
            $f['sol_24h'] = $L->add($r['sol']['call'], 'SOL 24h change', num(dig($r['sol']['json'], 'solana.usd_24h_change')), 'pct', 'solana.usd_24h_change');
        }
        // Trending: is one of this token's pools in the Solana trending list?
        if ($r['trending']['ok']) {
            $mine = [];
            foreach ($data['pools'] as $p) {
                $mine[$p['address']] = true;
            }
            foreach ((array) dig($r['trending']['json'], 'data', []) as $i => $p) {
                if (isset($mine[dig($p, 'attributes.address')])) {
                    $f['trend_rank'] = $L->add($r['trending']['call'], 'Position in Solana trending pools', $i + 1, 'count', 'data.' . $i, ['display' => '#' . ($i + 1)]);
                    break;
                }
            }
        }

        // Coin profile, sector move and insights.
        $s = $ctx->begin('context', 'Checking the sector move and CoinGecko insights');
        $catLabel = null;
        if ($coinId) {
            $r2 = $ctx->cg->batch(['coin' => CoinGecko::sCoin($coinId), 'insights' => CoinGecko::sInsights($coinId, 5)]);
            if ($r2['coin']['ok']) {
                $f['chg24'] = $L->add($r2['coin']['call'], '24h price change', num(dig($r2['coin']['json'], 'market_data.price_change_percentage_24h')), 'pct', 'market_data.price_change_percentage_24h');
                $f['chg7d'] = $L->add($r2['coin']['call'], '7d price change', num(dig($r2['coin']['json'], 'market_data.price_change_percentage_7d')), 'pct', 'market_data.price_change_percentage_7d');
                $coinCats = array_map('strtolower', (array) dig($r2['coin']['json'], 'categories', []));
                if ($r['cats']['ok'] && $coinCats) {
                    $best = null;
                    foreach ((array) $r['cats']['json'] as $i => $c) {
                        if (in_array(strtolower($c['name']), $coinCats, true) && stripos($c['name'], 'portfolio') === false && stripos($c['name'], 'holdings') === false) {
                            $specific = stripos($c['name'], 'solana') !== false && $c['id'] !== 'solana-ecosystem';
                            if ($best === null || ($specific && !$best[2])) {
                                $best = [$i, $c, $specific];
                            }
                        }
                    }
                    if ($best) {
                        $catLabel = $best[1]['name'];
                        $f['cat_24h'] = $L->add($r['cats']['call'], 'Sector market cap change, 24h (' . $catLabel . ')', num($best[1]['market_cap_change_24h']), 'pct', $best[0] . '.market_cap_change_24h');
                    }
                }
            }
            if ($r2['insights']['ok']) {
                foreach (array_slice((array) $r2['insights']['json'], 0, 4) as $i => $in) {
                    $ts = strtotime((string) $in['posted_at']);
                    if ($ts && $ts > time() - 7 * 86400) {
                        $data['insights'][] = ['title' => $in['title'], 'description' => $in['description'], 'posted_at' => $ts, 'e' => $L->add($r2['insights']['call'], 'CoinGecko insight', $in['title'], 'text', $i . '.title', ['display' => $in['title']])];
                    }
                }
            }
        }
        if (!isset($f['chg24']) || !$L->has($f['chg24'])) {
            $f['chg24'] = isset($f['pool_chg24']) && $L->has($f['pool_chg24']) ? $f['pool_chg24'] : (isset($f['calc24']) ? $f['calc24'] : null);
        }
        $data['category'] = $catLabel;
        $ctx->end($s, 'ok', ($catLabel ? 'Sector: ' . $catLabel . '. ' : 'Not in a CoinGecko sector. ') . count($data['insights']) . ' insights from the last 7 days.');

        $s = $ctx->begin('score', 'Ranking the likely drivers');
        $data['drivers'] = self::drivers($L, $f, $data);
        $ctx->end($s, 'ok', count($data['drivers']) . ' drivers found');

        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    private static function drivers(Ledger $L, array $f, array $data): array
    {
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $move = (float) $L->v($g('chg24'));
        $dir = $move >= 0 ? 1 : -1;
        $out = [];
        $sol = $L->v($g('sol_24h'));
        if ($sol !== null && abs($move) > 0.5 && $sol * $dir > 0 && abs($sol) >= 0.4 * abs($move)) {
            $out[] = ['key' => 'market', 'weight' => 60 * min(1, abs($sol) / max(0.1, abs($move))), 'title' => 'The whole market moved', 'text' => 'SOL moved ' . $L->t($g('sol_24h')) . ' over the same 24h, so much of the move is market beta.', 'e' => [$g('sol_24h')]];
        }
        $cat = $L->v($g('cat_24h'));
        if ($cat !== null && abs($move) > 0.5 && $cat * $dir > 0 && abs($cat) >= 0.4 * abs($move)) {
            $out[] = ['key' => 'sector', 'weight' => 55 * min(1, abs($cat) / max(0.1, abs($move))), 'title' => 'Its sector moved with it', 'text' => 'The ' . $data['category'] . ' sector changed ' . $L->t($g('cat_24h')) . ' by market cap.', 'e' => [$g('cat_24h')]];
        }
        $vr = $L->v($g('vol_ratio'));
        if ($vr !== null && $vr >= 1.8) {
            $out[] = ['key' => 'volume', 'weight' => min(80, 25 * $vr), 'title' => 'Volume surged', 'text' => 'Volume in the last 24h ran at ' . $L->t($g('vol_ratio')) . ' the prior daily average.', 'e' => [$g('vol_ratio')]];
        }
        $bs = $L->v($g('t_buy_share'));
        if ($bs !== null && (($dir > 0 && $bs >= 58) || ($dir < 0 && $bs <= 42))) {
            $out[] = ['key' => 'flow', 'weight' => 20 + abs($bs - 50) * 1.6, 'title' => $dir > 0 ? 'Buyers dominated' : 'Sellers dominated', 'text' => 'Buys were ' . $L->t($g('t_buy_share')) . ' of large-trade volume (' . $L->t($g('t_buy')) . ' bought, ' . $L->t($g('t_sell')) . ' sold) across ' . $L->t($g('t_wallets')) . ' wallets.', 'e' => [$g('t_buy_share'), $g('t_buy'), $g('t_sell'), $g('t_wallets')]];
        }
        $lg = $L->v($g('t_largest'));
        $v24 = $L->v($g('vol24'));
        if ($lg !== null && $v24 && $lg >= 0.05 * $v24 && isset($data['largest_trade'])) {
            $lt = $data['largest_trade'];
            $out[] = ['key' => 'whale', 'weight' => 30 + min(40, 100 * $lg / $v24), 'title' => 'One large trade', 'text' => 'A single ' . $lt['kind'] . ' of ' . $L->t($g('t_largest')) . ' by ' . short_addr($lt['wallet']) . ', against ' . $L->t($g('vol24')) . ' of total 24h volume.', 'e' => [$g('t_largest'), $g('vol24')]];
        }
        if ($data['new_pools']) {
            $np = $data['new_pools'][0];
            $out[] = ['key' => 'pool', 'weight' => 35, 'title' => 'New liquidity venue', 'text' => $L->t($g('new_pools')) . ' new pool(s) opened in the last 72h. The newest is ' . Token::stripNums((string) $np['name']) . ' with ' . $L->t($np['e']) . '.', 'e' => [$g('new_pools'), $np['e']]];
        }
        if ($L->has($g('trend_rank'))) {
            $out[] = ['key' => 'trending', 'weight' => 30, 'title' => 'Trending on Solana', 'text' => 'One of its pools is ' . $L->t($g('trend_rank')) . ' in the Solana trending pools list.', 'e' => [$g('trend_rank')]];
        }
        foreach (array_slice($data['insights'], 0, 2) as $in) {
            $out[] = ['key' => 'news', 'weight' => 40, 'title' => 'In the news', 'text' => 'CoinGecko insight, ' . gmdate('M j', $in['posted_at']) . ': "' . Token::stripNums($in['title']) . '" [' . $in['e'] . ']', 'e' => [$in['e']]];
        }
        usort($out, function ($a, $b) {
            return $b['weight'] <=> $a['weight'];
        });
        if (!$out) {
            $out[] = ['key' => 'idiosyncratic', 'weight' => 0, 'title' => 'No outside driver found', 'text' => 'The market, sector, volume, flow, new pools, trending lists and CoinGecko insights do not explain the move. Treat it as token-specific.', 'e' => []];
        }
        return $out;
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $sym = Token::stripNums(strtoupper($T['subject']['symbol']));
        $d = $T['data'];
        $p = [];
        if ($L->has($g('chg24'))) {
            $p[] = $sym . ' moved ' . $L->t($g('chg24')) . ' in 24h and trades at ' . $L->t($g('price')) . '.';
        }
        if ($L->has($g('big_hour')) && isset($d['big_hour_ts'])) {
            $p[] = 'The sharpest hour was ' . $L->t($g('big_hour')) . ', starting ' . gmdate('M j', $d['big_hour_ts']) . ' at ' . gmdate('H:i', $d['big_hour_ts']) . ' UTC.';
        }
        $top = array_slice($d['drivers'], 0, 3);
        if ($top && $top[0]['key'] !== 'idiosyncratic') {
            $names = [];
            foreach ($top as $x) {
                $names[] = strtolower($x['title']);
            }
            $p[] = 'Most likely drivers, strongest first: ' . Token::listJoin($names) . '.';
        } else {
            $p[] = 'No outside driver explains it; treat the move as token-specific.';
        }
        $sections = [];
        $dr = [];
        foreach ($d['drivers'] as $x) {
            $dr[] = '- **' . $x['title'] . '.** ' . $x['text'];
        }
        $sections[] = ['title' => 'Drivers', 'md' => implode("\n", $dr)];
        $pa = [];
        foreach (['chg1h' => '1h', 'chg6h' => '6h', 'chg24' => '24h', 'chg7d' => '7d'] as $k => $w) {
            if ($L->has($g($k))) {
                $pa[] = $w . ' ' . $L->t($g($k));
            }
        }
        $lines = [];
        if ($pa) {
            $lines[] = '- Change: ' . implode(', ', $pa) . '.';
        }
        if ($L->has($g('v24_candles'))) {
            $lines[] = '- Volume over the last 24h of hourly candles: ' . $L->t($g('v24_candles')) . ($L->has($g('vol_ratio')) ? ', ' . $L->t($g('vol_ratio')) . ' the prior daily average' : '') . '.';
        }
        if ($L->has($g('t_buy_share'))) {
            $lines[] = '- Large trades (over ⟦$100⟧) in the last ' . $L->t($g('t_hours')) . ': ' . $L->t($g('t_buy')) . ' bought, ' . $L->t($g('t_sell')) . ' sold by ' . $L->t($g('t_wallets')) . ' wallets. Largest single trade: ' . $L->t($g('t_largest')) . '.';
        }
        if ($L->has($g('liq'))) {
            $lines[] = '- Liquidity now ' . $L->t($g('liq')) . ' across all pools.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Price and flow', 'md' => implode("\n", $lines)];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }
}
