<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Where to trade one coin: centralized exchanges against Solana DEXs. Reads every
// CoinGecko ticker for the coin with its order-book depth, the exchanges' trust scores,
// the Solana DEX price and real Jupiter sell quotes, then ranks the venues by what a
// sale of a fixed size would cost and lists the venues whose prices should not be trusted.
class Venues
{
    const SIZE = 10000;        // USD sale size the venues are ranked for
    const SMALL = 1000;        // smaller Jupiter test sale
    const BAND = 2.0;          // CoinGecko depth is the cost to move the price this many percent
    const GAP_WARN = 0.5;
    const GAP_FAIL = 2.0;
    const EXIT_WARN = 1.0;
    const EXIT_FAIL = 3.0;
    const CONC_WARN = 40.0;
    const CONC_FAIL = 60.0;
    const SUSPECT_WARN = 10.0;
    const SUSPECT_FAIL = 30.0;
    const SPREAD_MAX = 2.0;
    const TRUST_OK = 7;
    const TRUST_LOW = 4;
    const USD_QUOTES = ['USDT', 'USDC', 'USD', 'FDUSD', 'USD1', 'PYUSD', 'DAI', 'TUSD', 'USDE'];
    const SIDE_IDS = ['wrapped-solana' => 'SOL', 'solana' => 'SOL', 'usd-coin' => 'USDC', 'tether' => 'USDT', 'jito-staked-sol' => 'JitoSOL', 'msol' => 'mSOL', 'jupiter-staked-sol' => 'JupSOL', 'binance-staked-sol' => 'BNSOL'];

    public static function meta(): array
    {
        return [
            'kind' => 'venues',
            'label' => 'Best place to sell',
            'cmd' => 'venues',
            'emoji' => "\u{1F3F7}\u{FE0F}",
            'mcp' => 'where_to_trade',
            'needs' => 'coin',
            'optional' => false,
            'match' => '/\bwhere (?:to|can i|should i) (?:buy|sell|trade)\b|\bbest (?:venue|exchange)s?\b|\bbest place to (?:buy|sell|trade)\b|\bcex (?:vs\.?|versus|or) dex\b|\bwhich exchanges?\b/',
            'plan' => 'Plan: read every exchange and DEX ticker for the coin with its order-book depth, price the Solana side with real Jupiter sell quotes, and rank where a sale costs least.',
            'blurb' => 'Big exchanges and Solana trading pools side by side for one coin: the price at each and what a sale would cost you.',
            'every' => null,
            'example' => 'JUP',
        ];
    }

    public static function title(array $T): string
    {
        return 'Best place to sell ' . $T['subject']['symbol'] . ', ' . gmdate('M j, H:i') . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $arg = trim((string) (isset($opt['arg']) ? $opt['arg'] : ''));
        if ($arg === '' && !empty($opt['mint'])) {
            $arg = (string) $opt['mint'];
        }
        $arg = trim(ltrim($arg, '$'));
        if ($arg === '') {
            return ['ok' => false, 'error' => 'Name a coin to compare venues for: a ticker such as JUP, a CoinGecko id or a Solana mint.'];
        }

        // 1. Which CoinGecko coin.
        $s = $ctx->begin('resolve', 'Finding the coin on CoinGecko');
        $coin = self::resolve($ctx, $arg);
        if (isset($coin['error'])) {
            $ctx->end($s, 'error', 'No match');
            return ['ok' => false, 'error' => $coin['error']];
        }
        $id = $coin['id'];
        $mint = $coin['mint'];
        $ctx->end($s, 'ok', $id . ($mint ? ', Solana mint ' . short_addr($mint) : ', no Solana mint on CoinGecko'));

        // 2. Tickers with depth, the aggregate price, exchange trust scores and the Solana side.
        $s = $ctx->begin('fetch', 'Reading every exchange and DEX ticker with order-book depth');
        $tickSpec = function ($page) use ($id) {
            return ['path' => '/coins/' . rawurlencode($id) . '/tickers', 'params' => ['depth' => 'true', 'order' => 'volume_desc', 'page' => $page], 'ttl' => 60, 'label' => 'Exchange and DEX tickers with depth, page ' . $page, 'docs' => 'coins-id-tickers'];
        };
        $specs = [
            'tick' => $tickSpec(1),
            'px' => CoinGecko::sSimplePrice([$id]),
            'ex' => ['path' => '/exchanges', 'params' => ['per_page' => 250, 'page' => 1], 'ttl' => 3600, 'label' => 'Exchange trust scores', 'docs' => 'exchanges'],
        ];
        if ($mint) {
            $specs['dex'] = CoinGecko::sOnchainPrice([$mint]);
            $specs['tok'] = ['path' => '/onchain/networks/solana/tokens/' . $mint, 'ttl' => 600, 'label' => 'Solana token data', 'docs' => 'token-data-contract-address'];
        }
        $r = $ctx->cg->batch($specs);
        if (!$r['tick']['ok']) {
            $ctx->end($s, 'error', 'No tickers');
            return ['ok' => false, 'error' => 'CoinGecko did not return tickers for ' . $id . ': ' . $r['tick']['error']];
        }
        $pages = [$r['tick']];
        if (count((array) dig($r['tick']['json'], 'tickers', [])) >= 100) {
            $p2 = $ctx->cg->get($tickSpec(2));
            if ($p2['ok']) {
                $pages[] = $p2;
            }
        }

        $ta = $mint && $r['tok']['ok'] ? (array) dig($r['tok']['json'], 'data.attributes', []) : [];
        $sym = $coin['symbol'] ?: (isset($ta['symbol']) ? strtoupper(ltrim((string) $ta['symbol'], '$')) : '');
        $name = $coin['name'] ?: (isset($ta['name']) ? (string) $ta['name'] : (string) dig($r['tick']['json'], 'name', $id));
        $image = $coin['image'] ?: (isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null);
        $dec = isset($ta['decimals']) ? (int) $ta['decimals'] : null;

        // Exchange trust scores (CoinGecko rates exchanges 1 to 10).
        $trust = [];
        if ($r['ex']['ok']) {
            foreach ((array) $r['ex']['json'] as $i => $e) {
                if (isset($e['id'])) {
                    $trust[$e['id']] = ['v' => num(isset($e['trust_score']) ? $e['trust_score'] : null), 'i' => $i];
                }
            }
        }

        // 3. One row per ticker.
        $mintU = $mint ? strtoupper($mint) : null;
        $rows = [];
        foreach ($pages as $pg) {
            foreach ((array) dig($pg['json'], 'tickers', []) as $i => $t) {
                $base = strtoupper((string) (isset($t['base']) ? $t['base'] : ''));
                $target = strtoupper((string) (isset($t['target']) ? $t['target'] : ''));
                $dex = self::isAddr($base) || self::isAddr($target);
                $sol = $dex && $mintU !== null && ($base === $mintU || $target === $mintU);
                $otherId = isset($t['coin_id']) && $t['coin_id'] !== $id ? (string) $t['coin_id'] : (string) (isset($t['target_coin_id']) ? $t['target_coin_id'] : '');
                $pair = $dex
                    ? self::side($base, $mintU, $sym, $otherId) . '/' . self::side($target, $mintU, $sym, $otherId)
                    : (string) $t['base'] . '/' . (string) $t['target'];
                $vid = (string) dig($t, 'market.identifier');
                $row = [
                    'call' => $pg['call'], 'path' => 'tickers.' . $i,
                    'venue' => (string) dig($t, 'market.name'), 'vid' => $vid, 'pair' => $pair, 'quote' => $target,
                    'dex' => $dex, 'sol' => $sol,
                    'last' => num(dig($t, 'converted_last.usd')), 'vol' => (float) num(dig($t, 'converted_volume.usd')),
                    'spread' => num(isset($t['bid_ask_spread_percentage']) ? $t['bid_ask_spread_percentage'] : null),
                    'up' => num(isset($t['cost_to_move_up_usd']) ? $t['cost_to_move_up_usd'] : null),
                    'down' => num(isset($t['cost_to_move_down_usd']) ? $t['cost_to_move_down_usd'] : null),
                    'stale' => !empty($t['is_stale']), 'anom' => !empty($t['is_anomaly']),
                    'trust' => !$dex && isset($trust[$vid]) ? $trust[$vid]['v'] : null,
                    'trust_i' => !$dex && isset($trust[$vid]) ? $trust[$vid]['i'] : null,
                    'url' => isset($t['trade_url']) ? $t['trade_url'] : null,
                    'e' => [],
                ];
                $why = [];
                if ($row['stale']) {
                    $why[] = 'stale';
                }
                if ($row['anom']) {
                    $why[] = 'anomaly';
                }
                if (!$dex && $row['trust'] !== null && $row['trust'] <= self::TRUST_LOW) {
                    $why[] = 'trust';
                }
                if ($row['spread'] !== null && $row['spread'] > self::SPREAD_MAX) {
                    $why[] = 'spread';
                }
                if (!$dex && (float) $row['down'] <= 0 && (float) $row['up'] <= 0) {
                    $why[] = 'depth';
                }
                $row['why'] = $why;
                $rows[] = $row;
            }
        }
        if (!$rows) {
            $ctx->end($s, 'warn', 'No tickers');
            return ['ok' => false, 'error' => 'CoinGecko lists no exchange or DEX market for ' . $name . ' right now.'];
        }
        usort($rows, function ($a, $b) {
            return $b['vol'] <=> $a['vol'];
        });
        if ($sym === '') {
            foreach ($rows as $row) {
                if (!$row['dex']) {
                    $sym = strtoupper(explode('/', $row['pair'])[0]);
                    break;
                }
            }
        }
        $ctx->end($s, 'ok', count($rows) . ' tickers on ' . count(array_unique(array_column($rows, 'venue'))) . ' venues');

        // 4. Volume split and concentration.
        $tc = $r['tick']['call'];
        $total = 0.0;
        $cexVol = 0.0;
        $solVol = 0.0;
        $byVenue = [];
        $clean = [];
        $suspect = 0.0;
        foreach ($rows as $row) {
            $total += $row['vol'];
            $cexVol += $row['dex'] ? 0 : $row['vol'];
            $solVol += $row['sol'] ? $row['vol'] : 0;
            $byVenue[$row['venue']] = (isset($byVenue[$row['venue']]) ? $byVenue[$row['venue']] : 0) + $row['vol'];
            if ($row['why']) {
                $suspect += $row['vol'];
            } else {
                $clean[$row['venue']] = (isset($clean[$row['venue']]) ? $clean[$row['venue']] : 0) + $row['vol'];
            }
        }
        arsort($byVenue);
        arsort($clean);
        $volPath = ['call' => $tc, 'path' => 'tickers[*].converted_volume.usd'];
        $f['tickers'] = $L->derive('Tickers read', count($rows), 'count', 'Exchange and DEX pairs CoinGecko returned for the coin, by 24h volume', [], ['call' => $tc, 'path' => 'tickers']);
        $f['venues'] = $L->derive('Venues listing the coin', count($byVenue), 'count', 'Distinct venue names across the tickers read', []);
        $f['vol'] = $L->derive('24h volume across the tickers read', round($total, 2), 'usd_c', 'Sum of converted_volume.usd over the tickers read', [], $volPath);
        if ($total > 0) {
            $f['cex_share'] = $L->derive('Centralized exchange share of volume', round($cexVol / $total * 100, 2), 'pct_abs', 'Volume on centralized order books divided by the volume across the tickers read', [$f['vol']], $volPath);
            if ($mint) {
                $f['sol_share'] = $L->derive('Solana DEX share of volume', round($solVol / $total * 100, 2), 'pct_abs', 'Volume in Solana DEX pools divided by the volume across the tickers read', [$f['vol']], $volPath);
            }
            // Concentration is measured on credible volume: pairs that are not on the avoid list.
            $cleanVol = array_sum($clean);
            $f['raw_top'] = key($byVenue);
            if ($cleanVol > 0) {
                $topName = key($clean);
                $f['top_name'] = $topName;
                $f['clean_vol'] = $L->derive('24h volume on pairs without a flag', round($cleanVol, 2), 'usd_c', 'Volume across the tickers read, minus the pairs on the avoid list', [], $volPath);
                $f['clean_venues'] = $L->derive('Venues with unflagged pairs', count($clean), 'count', 'Distinct venue names with at least one pair that is not on the avoid list', []);
                $f['top_vol'] = $L->derive($topName . ' 24h volume on unflagged pairs', round($clean[$topName], 2), 'usd_c', 'Sum of the venue\'s unflagged pairs\' converted_volume.usd', [], $volPath);
                $f['top_share'] = $L->derive($topName . ' share of unflagged volume', round($clean[$topName] / $cleanVol * 100, 2), 'pct_abs', 'The largest venue\'s unflagged volume divided by all unflagged volume', [$f['top_vol'], $f['clean_vol']]);
            }
            $f['suspect_vol'] = $L->derive('Volume on venues to avoid', round($suspect, 2), 'usd_c', 'Volume on pairs with a stale price, an anomaly flag, a low exchange trust score, a spread above 2% or no reported depth', [], $volPath);
            $f['suspect_share'] = $L->derive('Share of volume on venues to avoid', round($suspect / $total * 100, 2), 'pct_abs', 'Volume on venues to avoid divided by the volume across the tickers read', [$f['suspect_vol'], $f['vol']]);
        }

        // 5. Reference prices: CoinGecko's aggregate and the Solana DEX.
        if ($r['px']['ok'] && isset($r['px']['json'][$id])) {
            $pj = $r['px']['json'][$id];
            $f['ref'] = $L->add($r['px']['call'], 'CoinGecko aggregate price', num(isset($pj['usd']) ? $pj['usd'] : null), 'usd', $id . '.usd');
            $f['chg24'] = $L->add($r['px']['call'], '24h price change', num(isset($pj['usd_24h_change']) ? $pj['usd_24h_change'] : null), 'pct', $id . '.usd_24h_change');
        }
        $dexPx = null;
        if ($mint && $r['dex']['ok']) {
            $dc = $r['dex']['call'];
            $dexPx = num(dig($r['dex']['json'], 'data.attributes.token_prices.' . $mint));
            $f['dex_px'] = $L->add($dc, 'Solana DEX price', $dexPx, 'usd', 'data.attributes.token_prices.' . $mint);
            $f['dex_liq'] = $L->add($dc, 'Solana DEX liquidity', num(dig($r['dex']['json'], 'data.attributes.total_reserve_in_usd.' . $mint)), 'usd_c', 'data.attributes.total_reserve_in_usd.' . $mint);
            $f['dex_vol'] = $L->add($dc, '24h Solana DEX volume', num(dig($r['dex']['json'], 'data.attributes.h24_volume_usd.' . $mint)), 'usd_c', 'data.attributes.h24_volume_usd.' . $mint);
        }

        // 6. The deepest trusted centralized book and its gap to the Solana DEX price.
        $deep = null;
        foreach ($rows as $k => $row) {
            if (self::trustedUsd($row) && (float) $row['up'] + (float) $row['down'] > 0) {
                if ($deep === null || $row['up'] + $row['down'] > $rows[$deep]['up'] + $rows[$deep]['down']) {
                    $deep = $k;
                }
            }
        }
        if ($deep !== null) {
            $rows[$deep]['e'] = self::evRow($L, $rows[$deep], $r['ex']['call']);
            $e = $rows[$deep]['e'];
            $f['deep'] = $deep;
            $f['deep_depth'] = $L->derive(self::lab($rows[$deep]) . ' depth within 2% both sides', round($rows[$deep]['up'] + $rows[$deep]['down'], 2), 'usd_c', 'Cost to move the price up 2% plus the cost to move it down 2%', [$e['up'], $e['down']]);
            if ($dexPx > 0 && $rows[$deep]['last'] > 0) {
                $f['gap'] = $L->derive('Price gap, deepest trusted exchange versus Solana DEX', round(($rows[$deep]['last'] / $dexPx - 1) * 100, 3), 'pct', 'Last price on the deepest trusted exchange book divided by the Solana DEX price, minus 1', [$e['last'], $f['dex_px']]);
            }
        }

        // 7. What selling the position would cost on each trusted book.
        $cands = [];
        $thin = 0;
        foreach ($rows as $k => $row) {
            if (!self::trustedUsd($row) || $row['spread'] === null || $row['down'] === null) {
                continue;
            }
            if ($row['down'] < self::SIZE) {
                $thin++;
                continue;
            }
            $cost = $row['spread'] / 2 + self::SIZE / $row['down'] * (self::BAND / 2);
            if (!isset($cands[$row['venue']]) || $cost < $cands[$row['venue']]['cost']) {
                $cands[$row['venue']] = ['k' => $k, 'cost' => $cost, 'jup' => false];
            }
        }
        $f['ranked'] = $L->derive('Trusted exchanges ranked', count($cands), 'count', 'Exchanges with a trust score of at least 7, a USD quote, no flag and enough bids within 2% for the sale', []);
        $f['thin'] = $L->derive('Trusted books too thin for the sale', $thin, 'count', 'Trusted USD-quoted pairs whose bids within 2% of the price are worth less than the sale size', []);

        // 8. Jupiter: real sell quotes into USDC for the smaller and the full size.
        $jup = [];
        if ($mint && $dexPx > 0 && $dec !== null) {
            $out = $mint === Solana::USDC ? Solana::USDT : Solana::USDC;
            $outSym = $mint === Solana::USDC ? 'USDT' : 'USDC';
            $s = $ctx->begin('quote', 'Quoting sales worth ' . self::usdK(self::SMALL) . ' and ' . self::usdK(self::SIZE) . ' on Jupiter');
            $qs = [];
            foreach ([self::SMALL, self::SIZE] as $usd) {
                $raw = number_format(floor($usd / $dexPx * pow(10, $dec)), 0, '.', '');
                if ($raw !== '0') {
                    $qs['s' . $usd] = ['in' => $mint, 'out' => $out, 'amount' => $raw, 'slippage' => 300, 'label' => 'Jupiter quote: sell ' . self::usdK($usd) . ' worth for ' . $outSym];
                }
            }
            $q = $qs ? $ctx->jup->quotes($qs) : [];
            foreach ([self::SMALL, self::SIZE] as $usd) {
                if (!isset($q['s' . $usd])) {
                    continue;
                }
                $x = $q['s' . $usd];
                $tag = self::usdK($usd);
                $eS = $L->derive('Jupiter test sale ' . $tag, $usd, 'usd_c', 'Tokens worth this much at the Solana DEX price, the amount quoted', [$f['dex_px']]);
                if (!$x['ok']) {
                    $jup[$usd] = ['ok' => false, 'error' => $x['error'], 'e_size' => $eS];
                    continue;
                }
                $got = (float) $x['json']['outAmount'] / 1e6;
                $eOut = $L->add($x['call'], $outSym . ' received for ' . $tag . ' worth', round($got, 2), 'usd', 'outAmount');
                $loss = round(($got / $usd - 1) * 100, 3);
                $eLoss = $L->derive('Jupiter result selling ' . $tag . ' worth', $loss, 'pct', $outSym . ' received divided by the sale size at the Solana DEX price, minus 1', [$eOut, $eS]);
                $eCost = $L->derive('Jupiter cost to sell ' . $tag, round(-$loss, 3), 'pct_abs', 'Minus the Jupiter result: what the sale gives up against the Solana DEX price', [$eLoss]);
                $eImp = $L->add($x['call'], 'Jupiter price impact selling ' . $tag, round((float) num($x['json']['priceImpactPct']) * 100, 4), 'pct_abs', 'priceImpactPct');
                $route = array_values(array_unique(array_filter(array_map(function ($l) {
                    return (string) dig($l, 'swapInfo.label');
                }, (array) dig($x['json'], 'routePlan', [])))));
                $jup[$usd] = ['ok' => true, 'e_size' => $eS, 'e_out' => $eOut, 'e_loss' => $eLoss, 'e_cost' => $eCost, 'e_imp' => $eImp, 'loss' => $loss, 'imp' => round((float) num($x['json']['priceImpactPct']) * 100, 4), 'route' => implode(', ', array_slice($route, 0, 3))];
            }
            $okN = count(array_filter($jup, function ($j) {
                return $j['ok'];
            }));
            $ctx->end($s, $okN ? 'ok' : 'warn', $okN . ' of ' . count($jup) . ' sale sizes have a route');
            if (isset($jup[self::SIZE]) && $jup[self::SIZE]['ok']) {
                $cands['Jupiter'] = ['k' => null, 'cost' => $jup[self::SIZE]['imp'], 'jup' => true, 'e_cost' => $jup[self::SIZE]['e_imp']];
            }
        }
        uasort($cands, function ($a, $b) {
            return $a['cost'] <=> $b['cost'];
        });
        // Keep the six cheapest exchanges and always Jupiter, the Solana side of the comparison.
        $show = [];
        $n = 0;
        foreach ($cands as $v => $c) {
            if ($c['jup'] || $n < 6) {
                $show[$v] = $c;
                $n += $c['jup'] ? 0 : 1;
            }
        }
        $cands = $show;
        $eSize = $L->derive('Sale size tested', self::SIZE, 'usd_c', 'The position size the venues are ranked for, a Proofhound setting', []);
        foreach ($cands as $v => $c) {
            if ($c['jup']) {
                continue;
            }
            $k = $c['k'];
            $rows[$k]['e'] = $rows[$k]['e'] ?: self::evRow($L, $rows[$k], $r['ex']['call']);
            $cands[$v]['e_cost'] = $L->derive(self::lab($rows[$k]) . ' estimated cost to sell ' . self::usdK(self::SIZE), round($c['cost'], 3), 'pct_abs', 'Half the bid-ask spread, plus the sale size divided by the bids within 2% of the price times 1% (the average slippage through evenly spread bids)', [$rows[$k]['e']['spread'], $rows[$k]['e']['down'], $eSize]);
        }

        // 9. Venues to avoid, one line per venue.
        $avoid = [];
        foreach ($rows as $k => $row) {
            if (!$row['why']) {
                continue;
            }
            $v = $row['venue'];
            if (!isset($avoid[$v])) {
                $avoid[$v] = ['venue' => $v, 'vol' => 0.0, 'why' => [], 'ks' => []];
            }
            $avoid[$v]['vol'] += $row['vol'];
            $avoid[$v]['why'] = array_values(array_unique(array_merge($avoid[$v]['why'], $row['why'])));
            $avoid[$v]['ks'][] = $k;
        }
        uasort($avoid, function ($a, $b) {
            return $b['vol'] <=> $a['vol'];
        });
        $avoid = array_slice($avoid, 0, 6, true);
        foreach ($avoid as $v => $a) {
            $evs = [];
            $worst = null;
            foreach ($a['ks'] as $k) {
                $rows[$k]['e'] = $rows[$k]['e'] ?: self::evRow($L, $rows[$k], $r['ex']['call']);
                $evs[] = $rows[$k]['e']['vol'];
                if ($rows[$k]['spread'] !== null && ($worst === null || $rows[$k]['spread'] > $rows[$worst]['spread'])) {
                    $worst = $k;
                }
            }
            $avoid[$v]['e_vol'] = count($a['ks']) > 1
                ? $L->derive($v . ' 24h volume on flagged pairs', round($a['vol'], 2), 'usd_c', 'Sum of the venue\'s flagged pairs\' 24h volume', $evs)
                : $evs[0];
            $avoid[$v]['e_spread'] = $worst !== null ? $rows[$worst]['e']['spread'] : null;
            $avoid[$v]['spread_pair'] = $worst !== null ? $rows[$worst]['pair'] : '';
            $avoid[$v]['pairs'] = count($a['ks']);
            $avoid[$v]['e_trust'] = $rows[$a['ks'][0]]['e']['trust'];
        }

        // 10. Tables.
        $top = array_slice(array_keys($rows), 0, 12);
        $tRows = [];
        foreach ($top as $k) {
            $rows[$k]['e'] = $rows[$k]['e'] ?: self::evRow($L, $rows[$k], $r['ex']['call']);
            $row = $rows[$k];
            $tRows[] = [
                ['t' => $row['venue'], 'sub' => $row['pair'] . ', ' . ($row['sol'] ? 'Solana DEX' : ($row['dex'] ? 'DEX' : 'exchange'))],
                $row['e']['last'] ? ['e' => $row['e']['last']] : 'n/a',
                ['e' => $row['e']['vol']],
                $row['e']['spread'] ? ['e' => $row['e']['spread']] : 'n/a',
                $row['e']['down'] ? ['e' => $row['e']['down']] : 'n/a',
                self::badge($row),
            ];
        }
        $tables = [[
            'title' => 'Top venues by 24h volume',
            'sub' => 'CoinGecko tickers with order-book depth. Bids within 2% is what it takes to push the price down 2%.',
            'call' => $tc,
            'cols' => ['Venue', ['t' => 'Price', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Spread', 'num' => true, 'hide' => true], ['t' => 'Bids within 2%', 'num' => true], 'Status'],
            'rows' => $tRows,
        ]];
        if ($cands) {
            $cRows = [];
            $first = true;
            foreach (array_slice($cands, 0, 8, true) as $v => $c) {
                if ($c['jup']) {
                    $j = $jup[self::SIZE];
                    $cRows[] = [['t' => 'Jupiter (Solana)', 'sub' => $j['route'] !== '' ? 'via ' . $j['route'] : 'Solana DEX route'], 'Pools', isset($f['dex_liq']) && $f['dex_liq'] ? ['e' => $f['dex_liq']] : 'n/a', ['e' => $j['e_imp']], $first ? ['badge' => 'pass', 't' => 'Cheapest'] : ''];
                } else {
                    $row = $rows[$c['k']];
                    $cRows[] = [['t' => $row['venue'], 'sub' => $row['pair']], ['e' => $row['e']['spread']], ['e' => $row['e']['down']], ['e' => $c['e_cost']], $first ? ['badge' => 'pass', 't' => 'Cheapest'] : ''];
                }
                $first = false;
            }
            $tables[] = [
                'title' => 'Cheapest places to sell ' . self::usdK(self::SIZE),
                'sub' => 'Trusted exchanges with a USD quote: half the spread plus slippage through the 2% depth. Jupiter: the price impact of a live quote into USDC, against total Solana DEX liquidity. Both before fees.',
                'cols' => ['Venue', ['t' => 'Spread', 'num' => true], ['t' => 'Depth', 'num' => true, 'hide' => true], ['t' => 'Est. cost', 'num' => true], ''],
                'rows' => $cRows,
            ];
        }

        // 11. Checks.
        $checks = self::checks($L, $f, $rows, $jup, $mint, $sym);
        // Keep only the rows the memo cites, under their original keys.
        $keep = $top;
        foreach ($cands as $c) {
            if (!$c['jup']) {
                $keep[] = $c['k'];
            }
        }
        if ($deep !== null) {
            $keep[] = $deep;
        }
        $data = [
            'id' => $id, 'mint' => $mint, 'rows' => array_intersect_key($rows, array_flip($keep)), 'cands' => $cands, 'jup' => $jup, 'avoid' => array_values($avoid),
            'tables' => $tables, 'charts' => [],
        ];
        $subject = ['name' => $name, 'symbol' => $sym !== '' ? $sym : strtoupper($id), 'image' => $image, 'mint' => $mint, 'coin_id' => $id];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    private static function checks(Ledger $L, array $f, array $rows, array $jup, $mint, string $sym): array
    {
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $S = '**' . Token::stripNums($sym) . '**';
        $out = [];
        // Price gap.
        if (!$mint) {
            $out[] = Risk::check('price_gap', 'Exchange price versus Solana price', 'unknown', 'CoinGecko lists no Solana token address (mint) for ' . $S . ', so there is no Solana price to compare.');
        } elseif ($g('gap') === null) {
            $out[] = Risk::check('price_gap', 'Exchange price versus Solana price', 'unknown', 'There is either no trusted exchange that prices it in dollars, or no Solana price, so there is nothing to compare.');
        } else {
            $row = $rows[$f['deep']];
            $gap = abs($L->v($f['gap']));
            $st = $gap < self::GAP_WARN ? 'pass' : ($gap < self::GAP_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('price_gap', 'Exchange price versus Solana price', $st, 'On **' . Token::stripNums($row['venue']) . '** ' . Token::stripNums($row['pair']) . ', the trusted exchange with the most orders (' . $L->t($f['deep_depth']) . ' of buy and sell orders within ⟦' . self::BAND . '%⟧ of the price), the last trade was at ' . $L->t($row['e']['last']) . '. The gap to the Solana price of ' . $L->t($f['dex_px']) . ' is ' . $L->t($f['gap']) . '. '
                . ($st === 'pass' ? 'That is within ⟦' . self::GAP_WARN . '%⟧, so the prices agree.' : ($st === 'warn' ? 'That is more than ⟦' . self::GAP_WARN . '%⟧, so check which side is cheaper before you trade.' : 'That is more than ⟦' . self::GAP_FAIL . '%⟧: one side has an old price or few orders, or moving money between them is hard.')), [$f['gap'], $f['dex_px'], $row['e']['last']]);
        }
        // Onchain exit cost.
        $big = isset($jup[self::SIZE]) ? $jup[self::SIZE] : null;
        if (!$mint) {
            $out[] = Risk::check('exit_liquidity', 'Cost to sell on Solana', 'unknown', 'The coin has no Solana token address (mint), so there is no Jupiter sale to test.');
        } elseif (!$big) {
            $out[] = Risk::check('exit_liquidity', 'Cost to sell on Solana', 'unknown', 'We could not get a Jupiter sale quote, because CoinGecko gave no Solana price or no decimal setting for the token.');
        } elseif (!$big['ok']) {
            $out[] = Risk::check('exit_liquidity', 'Cost to sell on Solana', 'fail', 'Jupiter found no way to sell ⟦' . self::usdK(self::SIZE) . '⟧ of ' . $S . ' for USDC (a dollar stablecoin).');
        } else {
            $c = -$big['loss'];
            $st = $c < self::EXIT_WARN ? 'pass' : ($c < self::EXIT_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('exit_liquidity', 'Cost to sell on Solana', $st, 'Selling ⟦' . self::usdK(self::SIZE) . '⟧ of ' . $S . ' on Jupiter gets you ' . $L->t($big['e_out']) . ' back, ' . ($c >= 0 ? 'a cost of ' . $L->t($big['e_cost']) : 'a gain of ' . $L->t($big['e_loss'])) . ' compared with the Solana price, and the sale itself moves the price by ' . $L->t($big['e_imp']) . '. '
                . ($st === 'pass' ? 'That is under ⟦' . self::EXIT_WARN . '%⟧, so Solana pools can handle a sale this size.' : ($st === 'warn' ? 'That is over ⟦' . self::EXIT_WARN . '%⟧. Sell in smaller parts, or use an exchange with many buy orders.' : 'That is over ⟦' . self::EXIT_FAIL . '%⟧. Solana pools hold too little money for a sale this size.')), [$big['e_out'], $big['e_cost'], $big['e_imp']]);
        }
        // Volume concentration.
        if ($g('top_share') === null) {
            $out[] = Risk::check('venue_concentration', 'Share of trading on the biggest exchange', 'unknown', 'There is no reliable trading to measure: none of the markets outside the avoid list reported any trading.');
        } else {
            $sh = $L->v($f['top_share']);
            $st = $sh < self::CONC_WARN ? 'pass' : ($sh < self::CONC_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('venue_concentration', 'Share of trading on the biggest exchange', $st, 'Counting only markets with no warning, **' . Token::stripNums($f['top_name']) . '** handles ' . $L->t($f['top_share']) . ' of the ' . $L->t($f['clean_vol']) . ' traded across ' . $L->t($f['clean_venues']) . ' places. '
                . ($st === 'pass' ? 'That is under ⟦' . (int) self::CONC_WARN . '%⟧, so trading is spread across several places.' : ($st === 'warn' ? 'That is over ⟦' . (int) self::CONC_WARN . '%⟧, so one place sets much of the price.' : 'That is over ⟦' . (int) self::CONC_FAIL . '%⟧. One place dominates, and if it goes down there is little trading left anywhere else.')), [$f['top_share'], $f['clean_vol']]);
        }
        // Volume that cannot be trusted.
        if ($g('suspect_share') !== null) {
            $sh = $L->v($f['suspect_share']);
            $st = $sh < self::SUSPECT_WARN ? 'pass' : ($sh < self::SUSPECT_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('wash', 'Trading on markets to avoid', $st, $L->t($f['suspect_vol']) . ', or ' . $L->t($f['suspect_share']) . ' of all trading, happens on markets with warning signs: an out-of-date price, a price CoinGecko marks as odd, an exchange with a low trust score, a gap of more than ⟦' . self::SPREAD_MAX . '%⟧ between buy and sell prices, or no order data. '
                . ($st === 'pass' ? 'That is under ⟦' . (int) self::SUSPECT_WARN . '%⟧, so most of the reported trading is real.' : 'That is over ⟦' . (int) ($st === 'warn' ? self::SUSPECT_WARN : self::SUSPECT_FAIL) . '%⟧, so the reported trading looks bigger than what you could really buy or sell.'), [$f['suspect_vol'], $f['suspect_share']]);
        }
        return $out;
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $S = '**' . Token::stripNums($T['subject']['symbol']) . '**';
        $size = '⟦' . self::usdK(self::SIZE) . '⟧';
        $rows = $d['rows'];
        $cands = $d['cands'];
        $jup = $d['jup'];
        $big = isset($jup[self::SIZE]) && $jup[self::SIZE]['ok'] ? $jup[self::SIZE] : null;
        $name = function ($c) use ($rows) {
            return $c['jup'] ? 'Jupiter on Solana' : '**' . Token::stripNums($rows[$c['k']]['venue']) . '** (' . Token::stripNums($rows[$c['k']]['pair']) . ')';
        };

        // Verdict: the cheapest place to sell, then the gap, then what to avoid.
        $keys = array_keys($cands);
        $bestCex = null;
        foreach ($cands as $c) {
            if (!$c['jup']) {
                $bestCex = $c;
                break;
            }
        }
        if ($cands) {
            $best = $cands[$keys[0]];
            if ($best['jup']) {
                $sum = 'To sell ' . $size . ' of ' . $S . ', Jupiter on Solana is the cheapest route, with ' . $L->t($big['e_imp']) . ' of price impact'
                    . ($bestCex ? ' against an estimated ' . $L->t($bestCex['e_cost']) . ' in spread and slippage on ' . $name($bestCex) . ', the best trusted exchange.' : '; no trusted exchange book is deep enough to compare.');
            } else {
                $sum = 'To sell ' . $size . ' of ' . $S . ', ' . $name($best) . ' is the cheapest trusted venue, at an estimated ' . $L->t($best['e_cost']) . ' in spread and slippage'
                    . ($big ? ', against ' . $L->t($big['e_imp']) . ' of price impact through Jupiter on Solana.' : '.');
            }
        } else {
            $sum = 'No trusted venue can take a ' . $size . ' sale of ' . $S . ' within ⟦' . self::BAND . '%⟧ of the price; split the order or expect real slippage.';
        }
        if (isset($f['gap'])) {
            $gap = abs($L->v($f['gap']));
            $sum .= ' The deepest trusted exchange book trades ' . $L->t($f['gap']) . ' versus the Solana DEX price, ' . ($gap < self::GAP_WARN ? 'inside the ⟦' . self::GAP_WARN . '%⟧ band.' : 'outside the ⟦' . self::GAP_WARN . '%⟧ band, so compare prices before you route an order.');
        } elseif (!$d['mint']) {
            $sum .= ' CoinGecko lists no Solana mint for ' . $S . ', so this compares centralized exchanges only.';
        }
        if ($d['avoid']) {
            $sum .= ' Avoid ' . Token::listJoin(array_map(function ($a) {
                return '**' . Token::stripNums($a['venue']) . '**';
            }, array_slice($d['avoid'], 0, 3))) . ': their prices or books are not reliable.';
        }

        $sections = [];
        // Ranked venues for the sale.
        if ($cands) {
            $lines = [];
            $n = 0;
            foreach ($cands as $c) {
                if (!$c['jup'] && $n++ >= 4) {
                    continue;
                }
                if ($c['jup']) {
                    $lines[] = '- Jupiter on Solana: ' . $L->t($big['e_imp']) . ' of price impact' . ($big['route'] !== '' ? ' via ' . implode(', ', array_map([Token::class, 'stripNums'], explode(', ', $big['route']))) : '') . '; the sale returns ' . $L->t($big['e_out']) . ', ' . ($big['loss'] <= 0 ? 'a cost of ' . $L->t($big['e_cost']) : 'a premium of ' . $L->t($big['e_loss'])) . ' against the Solana DEX price.';
                } else {
                    $row = $rows[$c['k']];
                    $lines[] = '- ' . $name($c) . ': about ' . $L->t($c['e_cost']) . ', from a spread of ' . $L->t($row['e']['spread']) . ' and ' . $L->t($row['e']['down']) . ' of bids within ⟦' . self::BAND . '%⟧ of ' . $L->t($row['e']['last']) . '.';
                }
            }
            $lines[] = $L->v($f['ranked']) > 0
                ? '- These are the cheapest of ' . $L->t($f['ranked']) . ' trusted exchange books deep enough for the sale' . ($big ? ', plus Jupiter for the Solana side.' : '.')
                : '- No trusted exchange book with a USD quote has ' . $size . ' of bids within ⟦' . self::BAND . '%⟧ of the price.';
            if ($L->v($f['thin']) > 0) {
                $lines[] = '- ' . $L->t($f['thin']) . ' more trusted pairs have less than ' . $size . ' of bids within ⟦' . self::BAND . '%⟧, so a sale there would move the price further.';
            }
            $lines[] = '- Exchange costs are estimates: half the spread plus the average slippage through CoinGecko\'s ⟦' . self::BAND . '%⟧ depth, assuming evenly spread bids, before trading fees. Only exchanges with a CoinGecko trust score of at least ⟦' . self::TRUST_OK . '⟧ and a USD quote are ranked. Jupiter is ranked by the price impact of a live quote into USDC, before pool fees; its full result against CoinGecko\'s Solana DEX price, which can lag, is under the exit check.';
            $sections[] = ['title' => 'Cheapest places to sell ' . self::usdK(self::SIZE), 'md' => implode("\n", $lines)];
        }
        // Centralized versus Solana DEX.
        $lines = [];
        if (isset($f['cex_share'])) {
            $lines[] = '- Volume: ' . $L->t($f['vol']) . ' across ' . $L->t($f['tickers']) . ' pairs on ' . $L->t($f['venues']) . ' venues; centralized books carry ' . $L->t($f['cex_share']) . (isset($f['sol_share']) ? ' and Solana DEX pools ' . $L->t($f['sol_share']) : '') . '.';
        }
        if (isset($f['dex_px'])) {
            $lines[] = '- Solana DEX price ' . $L->t($f['dex_px']) . (isset($f['ref']) ? ' against CoinGecko\'s aggregate ' . $L->t($f['ref']) : '') . ', with ' . $L->t(isset($f['dex_liq']) ? $f['dex_liq'] : null) . ' of liquidity and ' . $L->t(isset($f['dex_vol']) ? $f['dex_vol'] : null) . ' of 24h DEX volume.';
        }
        foreach ([self::SMALL, self::SIZE] as $usd) {
            if (!isset($jup[$usd])) {
                continue;
            }
            $j = $jup[$usd];
            $lines[] = $j['ok']
                ? '- Jupiter, selling ⟦' . self::usdK($usd) . '⟧: ' . $L->t($j['e_out']) . ' back, a result of ' . $L->t($j['e_loss']) . ' against the DEX price.'
                : '- Jupiter, selling ⟦' . self::usdK($usd) . '⟧: no route.';
        }
        if (isset($f['gap'])) {
            $row = $rows[$f['deep']];
            $lines[] = '- Gap: **' . Token::stripNums($row['venue']) . '**, the deepest trusted book, last traded at ' . $L->t($row['e']['last']) . ', ' . $L->t($f['gap']) . ' versus the Solana DEX. ' . (abs($L->v($f['gap'])) < self::GAP_WARN ? 'That is inside the ⟦' . self::GAP_WARN . '%⟧ band: less than moving tokens between venues usually costs.' : ($L->v($f['gap']) > 0 ? 'Exchange buyers pay more, so sell there and buy on Solana.' : 'Solana buyers pay more, so sell on Solana and buy on the exchange.') . ' Moving tokens between venues takes time and fees that can eat part of the gap.');
        }
        if (isset($f['top_share'])) {
            $lines[] = '- Largest credible venue: **' . Token::stripNums($f['top_name']) . '** with ' . $L->t($f['top_vol']) . ', ' . $L->t($f['top_share']) . ' of the volume on unflagged pairs.' . ($f['raw_top'] !== $f['top_name'] ? ' The largest by headline volume, **' . Token::stripNums($f['raw_top']) . '**, is on the avoid list.' : '');
        }
        if ($lines) {
            $sections[] = ['title' => $d['mint'] ? 'Exchanges versus Solana DEXs' : 'Where the volume is', 'md' => implode("\n", $lines)];
        }
        // Venues to avoid.
        if ($d['avoid']) {
            $lines = [];
            foreach ($d['avoid'] as $a) {
                $why = [];
                foreach ($a['why'] as $w) {
                    if ($w === 'stale') {
                        $why[] = 'a stale price';
                    } elseif ($w === 'anomaly') {
                        $why[] = 'a price CoinGecko flags as an anomaly';
                    } elseif ($w === 'trust' && $a['e_trust']) {
                        $why[] = 'an exchange trust score of ' . $L->t($a['e_trust']) . ' on a ⟦1 to 10⟧ scale';
                    } elseif ($w === 'spread' && $a['e_spread']) {
                        $why[] = 'a spread of ' . $L->t($a['e_spread']) . ($a['pairs'] > 1 ? ' on ' . Token::stripNums($a['spread_pair']) : '');
                    } elseif ($w === 'depth') {
                        $why[] = 'no order-book depth reported';
                    }
                }
                $lines[] = '- **' . Token::stripNums($a['venue']) . '**: ' . Token::listJoin($why) . ', on ' . $L->t($a['e_vol']) . ' of 24h volume.';
            }
            $lines[] = '- A venue lands here with a stale or anomalous price, a CoinGecko trust score of ⟦' . self::TRUST_LOW . '⟧ or less, a spread above ⟦' . self::SPREAD_MAX . '%⟧, or no reported depth. Its volume is not a sign of real liquidity.';
            $sections[] = ['title' => 'Venues to avoid', 'md' => implode("\n", $lines)];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }

    // ---------- Helpers ----------

    private static function resolve(Ctx $ctx, string $arg): array
    {
        if (is_sol_address($arg)) {
            $id = CoinIndex::coin($arg, $ctx);
            if (!$id) {
                return ['error' => 'CoinGecko lists no coin with the Solana mint ' . short_addr($arg) . ', so there are no exchange tickers to compare. The token report covers its DEX pools.'];
            }
            return ['id' => $id, 'mint' => $arg, 'name' => '', 'symbol' => '', 'image' => null];
        }
        $r = $ctx->cg->get(CoinGecko::sSearch($arg));
        if (!$r['ok']) {
            return ['error' => 'CoinGecko search did not answer: ' . $r['error']];
        }
        $coins = array_values(array_filter((array) dig($r['json'], 'coins', []), function ($c) {
            return isset($c['id'], $c['symbol']);
        }));
        $q = strtolower($arg);
        $pick = null;
        foreach ($coins as $c) {
            if (strtolower((string) $c['id']) === $q) {
                $pick = $c;
                break;
            }
        }
        // Search does not always match a full coin id such as "jupiter-exchange-solana": confirm it directly.
        if (!$pick && strpos($q, '-') !== false && preg_match('/^[a-z0-9][a-z0-9.-]*$/', $q)) {
            $p = $ctx->cg->get(CoinGecko::sSimplePrice([$q]));
            if ($p['ok'] && isset($p['json'][$q])) {
                return ['id' => $q, 'mint' => CoinIndex::mint($q, $ctx), 'name' => '', 'symbol' => '', 'image' => null];
            }
        }
        $byRank = function (array $list) {
            usort($list, function ($a, $b) {
                $ra = isset($a['market_cap_rank']) && $a['market_cap_rank'] ? (int) $a['market_cap_rank'] : PHP_INT_MAX;
                $rb = isset($b['market_cap_rank']) && $b['market_cap_rank'] ? (int) $b['market_cap_rank'] : PHP_INT_MAX;
                return $ra <=> $rb;
            });
            return $list ? $list[0] : null;
        };
        if (!$pick) {
            $sym = array_values(array_filter($coins, function ($c) use ($q) {
                return strtolower((string) $c['symbol']) === $q;
            }));
            $solSym = array_values(array_filter($sym, function ($c) use ($ctx) {
                return CoinIndex::mint((string) $c['id'], $ctx) !== null;
            }));
            // The Solana coin wins unless a same-ticker coin is far larger ("BTC" is Bitcoin, not a Solana namesake).
            $sp = $byRank($solSym);
            $any = $byRank($sym);
            $rank = function ($c) {
                return $c && !empty($c['market_cap_rank']) ? (int) $c['market_cap_rank'] : PHP_INT_MAX;
            };
            if ($sp && $any && $rank($sp) !== $rank($any) && ($rank($sp) === PHP_INT_MAX || $rank($sp) > 10 * $rank($any))) {
                $sp = null;
            }
            $pick = $sp ?: ($any ?: $byRank($coins));
        }
        if (!$pick) {
            return ['error' => 'CoinGecko found no coin matching "' . $arg . '". Try its ticker, its CoinGecko id or its Solana mint.'];
        }
        return [
            'id' => (string) $pick['id'],
            'mint' => CoinIndex::mint((string) $pick['id'], $ctx),
            'name' => (string) $pick['name'],
            'symbol' => strtoupper((string) $pick['symbol']),
            'image' => isset($pick['large']) ? $pick['large'] : (isset($pick['thumb']) ? $pick['thumb'] : null),
        ];
    }

    // DEX tickers name their pair by contract address (CoinGecko upper-cases it).
    private static function isAddr(string $s): bool
    {
        return strlen($s) > 20 && (bool) preg_match('/^(?:0X[0-9A-F]{40}|[1-9A-Z]{32,44})|::/', $s);
    }

    private static function side(string $addr, $mintU, string $sym, string $otherId): string
    {
        if (!self::isAddr($addr)) {
            return $addr;
        }
        if ($mintU !== null && $addr === $mintU) {
            return $sym;
        }
        $known = [strtoupper(Solana::WSOL) => 'SOL', strtoupper(Solana::USDC) => 'USDC', strtoupper(Solana::USDT) => 'USDT'];
        if (isset($known[$addr])) {
            return $known[$addr];
        }
        if ($otherId !== '') {
            return isset(self::SIDE_IDS[$otherId]) ? self::SIDE_IDS[$otherId] : ucwords(str_replace('-', ' ', $otherId));
        }
        return short_addr($addr);
    }

    // A trusted centralized book quoted in dollars, with a usable price.
    private static function trustedUsd(array $row): bool
    {
        return !$row['dex'] && !$row['why'] && $row['trust'] !== null && $row['trust'] >= self::TRUST_OK && in_array($row['quote'], self::USD_QUOTES, true) && $row['last'] > 0;
    }

    private static function usdK(int $usd): string
    {
        return $usd >= 1000 ? '$' . ($usd / 1000) . 'K' : '$' . $usd;
    }

    private static function lab(array $row): string
    {
        return $row['venue'] . ' ' . $row['pair'];
    }

    private static function evRow(Ledger $L, array $row, $exCall): array
    {
        $p = $row['path'];
        $lab = self::lab($row);
        return [
            'last' => $L->add($row['call'], $lab . ' last price', $row['last'], 'usd', $p . '.converted_last.usd'),
            'vol' => $L->add($row['call'], $lab . ' 24h volume', round($row['vol'], 2), 'usd_c', $p . '.converted_volume.usd'),
            'spread' => $L->add($row['call'], $lab . ' bid-ask spread', $row['spread'] !== null ? round($row['spread'], 4) : null, 'pct_abs', $p . '.bid_ask_spread_percentage'),
            'down' => $L->add($row['call'], $lab . ' cost to move the price down 2%', $row['down'] !== null ? round($row['down'], 2) : null, 'usd_c', $p . '.cost_to_move_down_usd'),
            'up' => $L->add($row['call'], $lab . ' cost to move the price up 2%', $row['up'] !== null ? round($row['up'], 2) : null, 'usd_c', $p . '.cost_to_move_up_usd'),
            'trust' => $row['trust'] !== null && $exCall ? $L->add($exCall, $row['venue'] . ' exchange trust score', (int) $row['trust'], 'count', $row['trust_i'] . '.trust_score') : null,
        ];
    }

    private static function badge(array $row): array
    {
        if ($row['stale']) {
            return ['badge' => 'fail', 't' => 'Stale price'];
        }
        if ($row['anom']) {
            return ['badge' => 'fail', 't' => 'Anomaly'];
        }
        if (in_array('depth', $row['why'], true)) {
            return ['badge' => 'fail', 't' => 'No depth'];
        }
        if (in_array('trust', $row['why'], true)) {
            return ['badge' => 'fail', 't' => 'Low trust'];
        }
        if (in_array('spread', $row['why'], true)) {
            return ['badge' => 'warn', 't' => 'Wide spread'];
        }
        if ($row['dex']) {
            return $row['sol'] ? ['badge' => 'pass', 't' => 'Solana DEX'] : ['badge' => 'unknown', 't' => 'Other chain'];
        }
        if ($row['trust'] === null) {
            return ['badge' => 'unknown', 't' => 'Unrated'];
        }
        return $row['trust'] >= self::TRUST_OK ? ['badge' => 'pass', 't' => 'Trusted'] : ['badge' => 'warn', 't' => 'Medium trust'];
    }
}
