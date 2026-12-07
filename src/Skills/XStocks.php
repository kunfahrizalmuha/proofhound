<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Tokenized stocks on Solana: the xStocks and the other tokenized equities CoinGecko
// tracks with a Solana mint. CoinGecko's aggregate market data meets the Solana side
// (DEX price, liquidity, volume) and real Jupiter exits, so a trader sees which stock
// tokens trade on Solana near the stock's price and which only look liquid.
class XStocks
{
    const LIQ_FAIL = 50000;
    const LIQ_WARN = 250000;
    const GAP_WARN = 1.0;
    const GAP_FAIL = 3.0;
    const EXIT_WARN = 1.0;
    const EXIT_FAIL = 3.0;
    const TURN_MIN = 0.5;      // 24h volume under this percent of market cap is thin trading
    const SALE = 1000;
    const BIG_SALE = 10000;
    const TOP = 5;
    const ROWS = 12;
    const DEFAULT_CATS = ['xstocks-ecosystem' => 'BackedFi xStocks Ecosystem', 'tokenized-stock' => 'Tokenized Stocks'];
    const WORDS = ['xstock', 'xstocks', 'stock', 'stocks', 'tokenized', 'tokenised', 'token', 'tokens', 'solana', 'board', 'all', 'list', 'on', 'the', 'show', 'me', 'of', 'for', 'about', 'check', 'what', 'whats', "what's", 'is', 'are', 'how', 'a', 'an', 'and', 'my', 'please', 'run', 'tell', 'give', 'get', 'now', 'today', 'in', 'to', 'with', 'price', 'prices', 'doing'];

    public static function meta(): array
    {
        return [
            'kind' => 'xstocks',
            'label' => 'Stocks on Solana',
            'cmd' => 'xstocks',
            'emoji' => "\u{1F4C8}",
            'mcp' => 'tokenized_stocks',
            'needs' => 'query',
            'optional' => true,
            'match' => '/\bxstocks?\b|\btokeni[sz]ed stocks?\b|\bstock tokens?\b/',
            'plan' => 'Plan: list the tokenized stocks CoinGecko tracks with a Solana mint, compare each aggregate price with its Solana DEX price and liquidity, and quote real Jupiter exits for the largest.',
            'blurb' => 'Tokens that track real company shares, such as the xStocks: their price on Solana against the real price, and what it costs to sell.',
            'every' => 240,
            'example' => 'TSLAx',
        ];
    }

    public static function title(array $T): string
    {
        $d = $T['data'];
        return ($d['focus'] ? $T['subject']['symbol'] . ' on Solana' : 'Stocks on Solana') . ', ' . gmdate('M j, H:i') . ' UTC';
    }

    // One line for Telegram after a scheduled run: only when a top-five stock breaches a threshold.
    public static function alert(array $rep)
    {
        $a = isset($rep['data']['alerts']) ? (array) $rep['data']['alerts'] : [];
        if (!$a) {
            return null;
        }
        return 'Stocks on Solana: ' . implode('; ', $a) . '.';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $q = self::query($opt);

        // 1. The categories, then their market data.
        $s = $ctx->begin('fetch', 'Reading CoinGecko\'s tokenized stock categories');
        $cats = self::categories($ctx);
        $specs = [];
        $n = 0;
        foreach ($cats as $cid => $cname) {
            $specs['m' . $n++] = ['path' => '/coins/markets', 'params' => ['vs_currency' => 'usd', 'category' => $cid, 'order' => 'market_cap_desc', 'per_page' => 50, 'page' => 1], 'ttl' => 300, 'label' => 'Market data: ' . $cname, 'docs' => 'coins-markets'];
        }
        $r = $ctx->cg->batch($specs);
        $stocks = [];
        $skipped = [];
        foreach ($specs as $key => $sp) {
            if (!$r[$key]['ok']) {
                continue;
            }
            foreach ((array) $r[$key]['json'] as $i => $c) {
                if (!isset($c['id']) || isset($stocks[$c['id']]) || isset($skipped[$c['id']])) {
                    continue;
                }
                $mint = CoinIndex::mint((string) $c['id'], $ctx);
                if (!$mint) {
                    $skipped[$c['id']] = true;
                    continue;
                }
                $id = (string) $c['id'];
                $stocks[$id] = [
                    'id' => $id, 'mint' => $mint, 'sym' => strtoupper((string) $c['symbol']), 'name' => (string) $c['name'],
                    'image' => isset($c['image']) ? $c['image'] : null, 'call' => $r[$key]['call'], 'i' => $i,
                    'issuer' => strpos($id, 'xstock') !== false ? 'xStocks' : (strpos($id, 'ondo') !== false ? 'Ondo' : 'other issuer'),
                    'px' => num(isset($c['current_price']) ? $c['current_price'] : null),
                    'mcap' => num(isset($c['market_cap']) ? $c['market_cap'] : null),
                    'vol' => num(isset($c['total_volume']) ? $c['total_volume'] : null),
                    'chg' => num(isset($c['price_change_percentage_24h']) ? $c['price_change_percentage_24h'] : null),
                    'oc' => null, 'dex' => null, 'liq' => null, 'dvol' => null, 'dec' => null, 'q' => [], 'e' => null,
                ];
            }
        }
        if (!$stocks) {
            $ctx->end($s, 'error', 'No market data');
            return ['ok' => false, 'error' => 'CoinGecko returned no tokenized stocks with a Solana mint right now.'];
        }
        uasort($stocks, function ($a, $b) {
            return (float) $b['mcap'] <=> (float) $a['mcap'];
        });
        $ctx->end($s, 'ok', count($stocks) . ' tokenized stocks with a Solana mint, ' . count($skipped) . ' without');

        // 2. The Solana side for every stock, thirty mints per call.
        $s = $ctx->begin('fetch', 'Reading Solana DEX price, liquidity and volume for each stock');
        $specs = [];
        foreach (array_chunk(array_column($stocks, 'mint'), 30) as $k => $chunk) {
            $specs['o' . $k] = ['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $chunk), 'ttl' => 120, 'label' => 'Solana DEX data for tokenized stocks, batch ' . ($k + 1), 'docs' => 'tokens-data-contract-addresses'];
        }
        $by = [];
        foreach ($ctx->cg->batch($specs) as $x) {
            if (!$x['ok']) {
                continue;
            }
            foreach ((array) dig($x['json'], 'data', []) as $j => $d) {
                if (isset($d['attributes']['address'])) {
                    $by[$d['attributes']['address']] = ['call' => $x['call'], 'j' => $j, 'a' => $d['attributes']];
                }
            }
        }
        foreach ($stocks as $id => $st) {
            if (!isset($by[$st['mint']])) {
                continue;
            }
            $a = $by[$st['mint']]['a'];
            $stocks[$id]['oc'] = ['call' => $by[$st['mint']]['call'], 'j' => $by[$st['mint']]['j']];
            $stocks[$id]['sym'] = !empty($a['symbol']) ? (string) $a['symbol'] : $st['sym'];
            $stocks[$id]['dex'] = num(isset($a['price_usd']) ? $a['price_usd'] : null);
            $stocks[$id]['liq'] = num(isset($a['total_reserve_in_usd']) ? $a['total_reserve_in_usd'] : null);
            $stocks[$id]['dvol'] = num(dig($a, 'volume_usd.h24'));
            $stocks[$id]['dec'] = isset($a['decimals']) ? (int) $a['decimals'] : null;
        }
        foreach ($stocks as $id => $st) {
            $stocks[$id]['gap'] = $st['dex'] > 0 && $st['px'] > 0 ? ($st['dex'] / $st['px'] - 1) * 100 : null;
            $stocks[$id]['turn'] = $st['mcap'] > 0 && $st['vol'] !== null ? $st['vol'] / $st['mcap'] * 100 : null;
        }
        $ctx->end($s, $by ? 'ok' : 'warn', count($by) . ' of ' . count($stocks) . ' stocks found on Solana DEXs');

        // 3. The stock the user asked about, if any.
        $focus = null;
        if ($q !== '') {
            $focus = self::find($stocks, $q);
            if (!$focus) {
                return ['ok' => false, 'error' => 'No tokenized stock with a Solana mint matches "' . $q . '". Try a ticker such as TSLAx or NVDAx, or run it without an argument for the whole board.'];
            }
        }

        // 4. Jupiter exits: a small sale for the five largest, and a larger one for the focus.
        $top = array_slice(array_keys($stocks), 0, self::TOP);
        $plan = [];
        foreach ($top as $id) {
            $plan[$id] = [self::SALE];
        }
        if ($focus) {
            $plan[$focus] = [self::SALE, self::BIG_SALE];
        }
        $qs = [];
        foreach ($plan as $id => $sizes) {
            $st = $stocks[$id];
            $ref = $st['dex'] > 0 ? $st['dex'] : $st['px'];
            if (!($ref > 0) || $st['dec'] === null) {
                continue;
            }
            foreach ($sizes as $usd) {
                $raw = number_format(floor($usd / $ref * pow(10, $st['dec'])), 0, '.', '');
                if ($raw !== '0') {
                    $qs[$id . '|' . $usd] = ['in' => $st['mint'], 'out' => Solana::USDC, 'amount' => $raw, 'slippage' => 300, 'label' => 'Jupiter quote: sell ' . self::usdK($usd) . ' of ' . $st['sym'] . ' for USDC'];
                }
            }
        }
        if ($qs) {
            $s = $ctx->begin('quote', $focus ? 'Quoting exits on Jupiter for ' . $stocks[$focus]['sym'] . ' and the largest stocks' : 'Quoting ' . self::usdK(self::SALE) . ' exits on Jupiter for the largest stocks');
            $res = $ctx->jup->quotes($qs);
            $ok = 0;
            foreach ($res as $k => $x) {
                list($id, $usd) = explode('|', $k);
                $usd = (int) $usd;
                $st = $stocks[$id];
                $row = ['ok' => $x['ok'], 'call' => $x['call'], 'ref' => $st['dex'] > 0 ? 'dex' : 'cg', 'error' => $x['error']];
                if ($x['ok']) {
                    $ok++;
                    $got = (float) $x['json']['outAmount'] / 1e6;
                    $row['out'] = round($got, 2);
                    $row['loss'] = ($got / $usd - 1) * 100;
                    $row['imp'] = (float) num($x['json']['priceImpactPct']) * 100;
                    $route = array_values(array_unique(array_filter(array_map(function ($l) {
                        return (string) dig($l, 'swapInfo.label');
                    }, (array) dig($x['json'], 'routePlan', [])))));
                    $row['route'] = implode(', ', array_slice($route, 0, 3));
                }
                $stocks[$id]['q'][$usd] = $row;
            }
            $ctx->end($s, $ok ? 'ok' : 'warn', $ok . ' of ' . count($res) . ' quotes have a route');
        }

        // 5. Flags for every stock.
        foreach ($stocks as $id => $st) {
            $fl = [];
            if ($st['liq'] === null || $st['liq'] < self::LIQ_FAIL) {
                $fl['liq'] = 'fail';
            } elseif ($st['liq'] < self::LIQ_WARN) {
                $fl['liq'] = 'warn';
            }
            if ($st['gap'] !== null && abs($st['gap']) >= self::GAP_WARN) {
                $fl['gap'] = abs($st['gap']) >= self::GAP_FAIL ? 'fail' : 'warn';
            }
            if ($st['turn'] !== null && $st['turn'] < self::TURN_MIN) {
                $fl['turn'] = 'warn';
            }
            if (isset($st['q'][self::SALE])) {
                $x = $st['q'][self::SALE];
                if (!$x['ok']) {
                    $fl['exit'] = 'fail';
                } elseif (-$x['loss'] >= self::EXIT_WARN) {
                    $fl['exit'] = -$x['loss'] >= self::EXIT_FAIL ? 'fail' : 'warn';
                }
            }
            $stocks[$id]['fl'] = $fl;
            $stocks[$id]['level'] = in_array('fail', $fl, true) ? 'fail' : ($fl ? 'warn' : 'pass');
        }

        // 6. Who to name: the most traded, the riskiest large one, and the table rows.
        $most = null;
        $risky = null;
        foreach ($stocks as $id => $st) {
            if ($most === null || (float) $st['vol'] > (float) $stocks[$most]['vol']) {
                $most = $id;
            }
        }
        foreach (['fail', 'warn'] as $lvl) {
            foreach ($stocks as $id => $st) {
                if ($risky === null && $st['level'] === $lvl && $id !== $most) {
                    $risky = $id;
                }
            }
        }
        $rowIds = $focus ? array_merge([$focus], array_slice(array_values(array_diff(array_keys($stocks), [$focus])), 0, self::ROWS - 1)) : array_slice(array_keys($stocks), 0, self::ROWS);
        $named = array_unique(array_filter(array_merge($rowIds, $top, [$most, $risky])));
        foreach ($named as $id) {
            $stocks[$id]['e'] = self::ev($L, $stocks[$id]);
        }

        // 7. Board-wide figures.
        $cnt = function ($fn) use ($stocks) {
            return count(array_filter($stocks, $fn));
        };
        $f['n'] = $L->derive('Tokenized stocks with a Solana mint', count($stocks), 'count', 'Coins in the categories read whose CoinGecko listing has a Solana mint', []);
        $f['nomint'] = $L->derive('Tokenized stocks without a Solana mint', count($skipped), 'count', 'Coins in the categories read with no Solana mint on CoinGecko (other chains, or wrapped copies)', []);
        $f['n_thin'] = $L->derive('Stocks with under 50K USD of Solana DEX liquidity', $cnt(function ($x) {
            return isset($x['fl']['liq']) && $x['fl']['liq'] === 'fail';
        }), 'count', 'Stocks whose Solana DEX liquidity is under 50K USD or unknown', []);
        $f['n_gap'] = $L->derive('Stocks priced 1% or more away on Solana', $cnt(function ($x) {
            return isset($x['fl']['gap']);
        }), 'count', 'Stocks whose Solana DEX price differs from the CoinGecko price by 1% or more', []);
        $f['n_quiet'] = $L->derive('Stocks trading under 0.5% of market cap a day', $cnt(function ($x) {
            return isset($x['fl']['turn']);
        }), 'count', 'Stocks whose 24h volume is under 0.5% of their market cap', []);
        $f['n_clean'] = $L->derive('Stocks with no flag', $cnt(function ($x) {
            return $x['level'] === 'pass';
        }), 'count', 'Stocks with enough Solana liquidity, a small price gap, normal activity and, where quoted, a cheap Jupiter exit', []);
        $liqSum = 0.0;
        $dvolSum = 0.0;
        foreach ($stocks as $st) {
            $liqSum += (float) $st['liq'];
            $dvolSum += (float) $st['dvol'];
        }
        $f['liq_total'] = $L->derive('Solana DEX liquidity across the board', round($liqSum, 2), 'usd_c', 'Sum of total_reserve_in_usd over the stocks found on Solana DEXs', []);
        $f['dvol_total'] = $L->derive('24h Solana DEX volume across the board', round($dvolSum, 2), 'usd_c', 'Sum of volume_usd.h24 over the stocks found on Solana DEXs', []);
        // The worst gap and exit among the five largest.
        $wGap = null;
        $wExit = null;
        foreach ($top as $id) {
            $st = $stocks[$id];
            if ($st['gap'] !== null && ($wGap === null || abs($st['gap']) > abs($stocks[$wGap]['gap']))) {
                $wGap = $id;
            }
            $x = isset($st['q'][self::SALE]) ? $st['q'][self::SALE] : null;
            if ($x && $x['ok'] && ($wExit === null || -$x['loss'] > -$stocks[$wExit]['q'][self::SALE]['loss'])) {
                $wExit = $id;
            }
        }
        if ($wGap) {
            $f['top_gap'] = $L->derive('Largest price gap among the five largest', round(abs($stocks[$wGap]['gap']), 3), 'pct_abs', 'The largest absolute Solana DEX price gap among the five largest stocks by market cap', [$stocks[$wGap]['e']['gap']]);
        }

        // 8. Alerts for a scheduled run: a top-five stock past the gap or exit threshold.
        $alerts = [];
        foreach ($focus ? [] : $top as $id) {
            $st = $stocks[$id];
            $e = $st['e'];
            $bits = [];
            if ($st['gap'] !== null && abs($st['gap']) >= self::GAP_WARN) {
                $bits[] = 'trades ' . $L->d($e['gap']) . ' from its CoinGecko price on Solana';
            }
            if (isset($e['q'][self::SALE])) {
                $x = $st['q'][self::SALE];
                if (!$x['ok']) {
                    $bits[] = 'has no Jupiter route for a ' . self::usdK(self::SALE) . ' sale';
                } elseif (-$x['loss'] >= self::EXIT_WARN) {
                    $bits[] = 'loses ' . $L->d($e['q'][self::SALE]['cost']) . ' selling ' . self::usdK(self::SALE) . ' on Jupiter';
                }
            }
            if ($bits) {
                $alerts[] = $st['sym'] . ' ' . implode(' and ', $bits);
            }
        }

        // 9. Table.
        $rows = [];
        foreach ($rowIds as $id) {
            $st = $stocks[$id];
            $e = $st['e'];
            $x = isset($st['q'][self::SALE]) ? $st['q'][self::SALE] + $e['q'][self::SALE] : null;
            $rows[] = [
                ['tok' => ['symbol' => $st['sym'], 'name' => $st['name'], 'image' => $st['image']]],
                $e['px'] ? ['e' => $e['px']] : 'n/a',
                $e['chg'] ? ['chg' => $st['chg'], 'e' => $e['chg']] : 'n/a',
                $e['mcap'] ? ['e' => $e['mcap']] : 'n/a',
                !empty($e['liq']) ? ['e' => $e['liq']] : 'Not found',
                !empty($e['gap']) ? ['e' => $e['gap']] : 'n/a',
                $x ? ($x['ok'] ? ['e' => $x['cost']] : 'No route') : 'n/a',
                self::badge($st),
            ];
        }
        $tables = [[
            'title' => $focus ? $stocks[$focus]['sym'] . ' and the largest tokenized stocks on Solana' : 'Tokenized stocks on Solana',
            'sub' => 'CoinGecko market data against the Solana DEX side. Gap is the Solana DEX price against CoinGecko\'s price; exit is the cost of selling $1K on Jupiter, quoted for the five largest' . ($focus ? ' and ' . $stocks[$focus]['sym'] : '') . '.',
            'cols' => ['Stock', ['t' => 'Price', 'num' => true], ['t' => '24h', 'num' => true], ['t' => 'Market cap', 'num' => true, 'hide' => true], ['t' => 'Solana liquidity', 'num' => true], ['t' => 'Gap', 'num' => true], ['t' => 'Exit $1K', 'num' => true, 'hide' => true], 'Status'],
            'rows' => $rows,
        ]];

        $checks = $focus ? self::focusChecks($L, $stocks[$focus]) : self::boardChecks($L, $f, $stocks, $top, $most, $risky, $wGap, $wExit);
        $data = [
            'focus' => $focus, 'stocks' => $stocks, 'top' => $top, 'most' => $most, 'risky' => $risky, 'w_gap' => $wGap, 'w_exit' => $wExit,
            'cats' => array_values($cats), 'alerts' => $alerts, 'tables' => $tables, 'charts' => [],
        ];
        $subject = $focus
            ? ['name' => $stocks[$focus]['name'], 'symbol' => $stocks[$focus]['sym'], 'image' => $stocks[$focus]['image'], 'mint' => $stocks[$focus]['mint']]
            : ['name' => 'Tokenized stocks on Solana', 'symbol' => 'XSTOCKS', 'image' => null, 'mint' => null];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    // ---------- Checks ----------

    private static function boardChecks(Ledger $L, array $f, array $stocks, array $top, $most, $risky, $wGap, $wExit): array
    {
        $out = [];
        if ($most) {
            $st = $stocks[$most];
            $e = $st['e'];
            $out[] = Risk::check('most_traded', 'Most traded stock token', $st['level'] === 'fail' ? 'warn' : 'pass', self::b($st) . ' is traded the most, with ' . $L->t($e['vol']) . ' of trading in 24h and a total value (market cap) of ' . $L->t($e['mcap']) . '. '
                . (!empty($e['liq']) ? 'On Solana exchanges (DEXs) it has ' . $L->t($e['liq']) . ' waiting in trading pools and ' . $L->t($e['dvol']) . ' of trading' . (!empty($e['gap']) ? ', at a price ' . $L->t($e['gap']) . ' away from CoinGecko\'s.' : '.') : 'CoinGecko sees no Solana trading pool for it.')
                . ($st['level'] === 'fail' ? ' Most of its trading happens outside Solana.' : ''), [$e['vol'], $e['mcap'], isset($e['liq']) ? $e['liq'] : null]);
        }
        if ($risky) {
            $st = $stocks[$risky];
            $out[] = Risk::check('riskiest', 'Riskiest large stock token', $st['level'], 'Of the stock tokens with a warning, the biggest is ' . self::b($st) . ', with a total value of ' . $L->t($st['e']['mcap']) . '. Its warnings: ' . self::reasons($L, $st) . '.', [$st['e']['mcap']]);
        } else {
            $out[] = Risk::check('riskiest', 'Riskiest large stock token', 'pass', 'None of the stock tokens on the list has a warning.');
        }
        if ($wGap) {
            $st = $stocks[$wGap];
            $g = abs($st['gap']);
            $stt = $g < self::GAP_WARN ? 'pass' : ($g < self::GAP_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('price_gap', 'Solana price versus CoinGecko, five largest', $stt, 'Of the five biggest, ' . self::b($st) . ' has the widest price gap: ' . $L->t($st['e']['dex']) . ' on Solana exchanges versus ' . $L->t($st['e']['px']) . ' on CoinGecko, a difference of ' . $L->t($st['e']['gap']) . '. '
                . ($stt === 'pass' ? 'All five stay within ⟦' . self::GAP_WARN . '%⟧ of their CoinGecko price.' : 'That is more than ⟦' . ($stt === 'warn' ? self::GAP_WARN : self::GAP_FAIL) . '%⟧. Buy where it is cheaper or sell where it pays more, and check whether the stock market is open right now.'), [$st['e']['gap'], $st['e']['dex'], $st['e']['px']]);
        } else {
            $out[] = Risk::check('price_gap', 'Solana price versus CoinGecko, five largest', 'unknown', 'None of the five biggest has both a Solana price and a CoinGecko price, so there is nothing to compare.');
        }
        $noRoute = [];
        foreach ($top as $id) {
            if (isset($stocks[$id]['q'][self::SALE]) && !$stocks[$id]['q'][self::SALE]['ok']) {
                $noRoute[] = self::b($stocks[$id]);
            }
        }
        if ($wExit) {
            $st = $stocks[$wExit];
            $x = $st['q'][self::SALE];
            $c = -$x['loss'];
            $stt = $noRoute ? 'fail' : ($c < self::EXIT_WARN ? 'pass' : ($c < self::EXIT_FAIL ? 'warn' : 'fail'));
            $ex = $st['e']['q'][self::SALE];
            $out[] = Risk::check('exit_liquidity', 'Cost to sell, five largest', $stt, 'Of the five biggest, selling ⟦' . self::usdK(self::SALE) . '⟧ costs the most for ' . self::b($st) . ': it gets you ' . $L->t($ex['out']) . ' back, ' . self::res($L, $st, self::SALE) . '. '
                . ($noRoute ? 'Jupiter found no way to sell ' . Token::listJoin($noRoute) . '.' : ($stt === 'pass' ? 'All five can be sold for less than ⟦' . self::EXIT_WARN . '%⟧ in costs.' : 'That is more than ⟦' . ($stt === 'warn' ? self::EXIT_WARN : self::EXIT_FAIL) . '%⟧. Use limit orders (you set the lowest price you accept) or a market with more buyers waiting.')), [$ex['out'], $ex['cost']]);
        } else {
            $out[] = Risk::check('exit_liquidity', 'Cost to sell, five largest', $noRoute ? 'fail' : 'unknown', $noRoute ? 'Jupiter found no way to sell ' . Token::listJoin($noRoute) . '.' : 'There is no Jupiter sale quote to check.');
        }
        $thin = $L->v($f['n_thin']);
        $topThin = 0;
        foreach ($top as $id) {
            $topThin += isset($stocks[$id]['fl']['liq']) && $stocks[$id]['fl']['liq'] === 'fail' ? 1 : 0;
        }
        $out[] = Risk::check('liquidity', 'Money in Solana trading pools', $topThin ? 'fail' : ($thin ? 'warn' : 'pass'), $L->t($f['n_thin']) . ' of ' . $L->t($f['n']) . ' stock tokens have less than ⟦$50K⟧ in Solana trading pools, or no pool that CoinGecko can see'
            . ($topThin ? ', including at least one of the five biggest.' : ($thin ? '. None of the five biggest is among them.' : '.')) . ' In a small pool, even an ordinary order can move the price by several percent.', [$f['n_thin'], $f['n']]);
        return $out;
    }

    private static function focusChecks(Ledger $L, array $st): array
    {
        $e = $st['e'];
        $out = [];
        if (!empty($e['gap'])) {
            $g = abs($st['gap']);
            $stt = $g < self::GAP_WARN ? 'pass' : ($g < self::GAP_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('price_gap', 'Solana price versus CoinGecko', $stt, 'On Solana exchanges, ' . self::b($st) . ' costs ' . $L->t($e['dex']) . ', while CoinGecko shows ' . $L->t($e['px']) . ', a gap of ' . $L->t($e['gap']) . '. '
                . ($stt === 'pass' ? 'That is within ⟦' . self::GAP_WARN . '%⟧, so the Solana price is close to CoinGecko\'s.' : 'That is more than ⟦' . ($stt === 'warn' ? self::GAP_WARN : self::GAP_FAIL) . '%⟧. Buy where it is cheaper or sell where it pays more, and check whether the stock market is open right now.'), [$e['gap'], $e['dex'], $e['px']]);
        } else {
            $out[] = Risk::check('price_gap', 'Solana price versus CoinGecko', 'unknown', 'There is no Solana price to compare with CoinGecko\'s.');
        }
        $liq = $st['liq'];
        $stt = $liq === null || $liq < self::LIQ_FAIL ? 'fail' : ($liq < self::LIQ_WARN ? 'warn' : 'pass');
        $out[] = Risk::check('liquidity', 'Money in Solana trading pools', $stt, !empty($e['liq'])
            ? self::b($st) . ' has ' . $L->t($e['liq']) . ' in Solana trading pools. ' . ($stt === 'pass' ? 'That is at least ⟦$250K⟧.' : ($stt === 'warn' ? 'That is under ⟦$250K⟧, so bigger orders will move the price.' : 'That is under ⟦$50K⟧, so even an ordinary order moves the price.'))
            : 'CoinGecko sees no Solana trading pool for ' . self::b($st) . '.', [isset($e['liq']) ? $e['liq'] : null]);
        foreach ([self::SALE, self::BIG_SALE] as $usd) {
            if (!isset($st['q'][$usd])) {
                continue;
            }
            $x = $st['q'][$usd];
            $ex = $e['q'][$usd];
            if (!$x['ok']) {
                $out[] = Risk::check('exit_liquidity', 'Cost to sell ' . self::usdK($usd), 'fail', 'Jupiter found no way to sell ⟦' . self::usdK($usd) . '⟧ of ' . self::b($st) . ' for USDC (a dollar stablecoin).');
                continue;
            }
            $c = -$x['loss'];
            $stt = $c < self::EXIT_WARN ? 'pass' : ($c < self::EXIT_FAIL ? 'warn' : 'fail');
            $out[] = Risk::check('exit_liquidity', 'Cost to sell ' . self::usdK($usd), $stt, 'Selling ⟦' . self::usdK($usd) . '⟧ of ' . self::b($st) . ' on Jupiter gets you ' . $L->t($ex['out']) . ' back, ' . self::res($L, $st, $usd) . ' compared with the ' . ($x['ref'] === 'dex' ? 'Solana exchange' : 'CoinGecko') . ' price. '
                . ($stt === 'pass' ? 'That is under ⟦' . self::EXIT_WARN . '%⟧.' : 'That is more than ⟦' . ($stt === 'warn' ? self::EXIT_WARN : self::EXIT_FAIL) . '%⟧. Sell in smaller parts, or use limit orders (you set the lowest price you accept).'), [$ex['out'], $ex['cost']]);
        }
        if (!empty($e['turn'])) {
            $stt = $st['turn'] < self::TURN_MIN ? 'warn' : 'pass';
            $out[] = Risk::check('activity', 'How much it trades', $stt, self::b($st) . ' traded ' . $L->t($e['vol']) . ' in 24h. Its total value (market cap) is ' . $L->t($e['mcap']) . ', so ' . $L->t($e['turn']) . ' of it changed hands. '
                . ($stt === 'pass' ? 'That is at least ⟦' . self::TURN_MIN . '%⟧ a day.' : 'That is under ⟦' . self::TURN_MIN . '%⟧ a day. Few holders trade it, so its price can lag behind the real stock.'), [$e['vol'], $e['mcap'], $e['turn']]);
        }
        return $out;
    }

    // ---------- Memo ----------

    public static function memo(array $T, Ledger $L): array
    {
        $d = $T['data'];
        return $d['focus'] ? self::memoFocus($T, $L) : self::memoBoard($T, $L);
    }

    private static function memoBoard(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $st = $d['stocks'];
        $sale = '⟦' . self::usdK(self::SALE) . '⟧';

        // Verdict on the five largest.
        $bad = [];
        foreach ($d['top'] as $id) {
            $x = $st[$id];
            $bits = [];
            if ($x['gap'] !== null && abs($x['gap']) >= self::GAP_WARN) {
                $bits[] = 'trades ' . $L->t($x['e']['gap']) . ' from its CoinGecko price';
            }
            if (isset($x['q'][self::SALE])) {
                if (!$x['q'][self::SALE]['ok']) {
                    $bits[] = 'has no Jupiter route for ' . $sale;
                } elseif (-$x['q'][self::SALE]['loss'] >= self::EXIT_WARN) {
                    $bits[] = 'loses ' . $L->t($x['e']['q'][self::SALE]['cost']) . ' selling ' . $sale . ' on Jupiter';
                }
            }
            if (isset($x['fl']['liq']) && $x['fl']['liq'] === 'fail') {
                $bits[] = $x['liq'] > 0 ? 'has only ' . $L->t($x['e']['liq']) . ' of Solana DEX liquidity' : (!empty($x['e']['liq']) ? 'has no Solana DEX liquidity (' . $L->t($x['e']['liq']) . ')' : 'has no Solana DEX pool that CoinGecko tracks');
            }
            if ($bits) {
                $bad[] = self::b($x) . ' ' . Token::listJoin($bits);
            }
        }
        if (!$bad) {
            $sum = 'The five largest tokenized stocks on Solana trade close to their stock price: none is more than ' . $L->t(isset($f['top_gap']) ? $f['top_gap'] : null) . ' from its CoinGecko price'
                . ($d['w_exit'] ? ($st[$d['w_exit']]['q'][self::SALE]['loss'] > 0 ? ', and every ' . $sale . ' Jupiter exit returns at least the Solana DEX price.' : ', and selling ' . $sale . ' on Jupiter costs at most ' . $L->t($st[$d['w_exit']]['e']['q'][self::SALE]['cost']) . '.') : '.');
        } else {
            $sum = 'Caution at the top of the tokenized stock board on Solana: ' . implode('; ', $bad) . '.';
            $words = [1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four'];
            $rest = count($d['top']) - count($bad);
            if (isset($words[$rest])) {
                $sum .= ' The other ' . $words[$rest] . ' of the five largest trade within ⟦' . self::GAP_WARN . '%⟧ of their CoinGecko price and exit ' . $sale . ' on Jupiter for under ⟦' . self::EXIT_WARN . '%⟧.';
            }
        }
        if ($d['most']) {
            $m = $st[$d['most']];
            $sum .= ' ' . self::b($m) . ' is the most traded, with ' . $L->t($m['e']['vol']) . ' of 24h volume' . (!empty($m['e']['liq']) ? ' and ' . $L->t($m['e']['liq']) . ' of Solana DEX liquidity.' : '.');
        }
        $sum .= ' Across ' . $L->t($f['n']) . ' tokenized stocks with a Solana mint, ' . $L->t($f['n_thin']) . ' have under ⟦$50K⟧ of Solana DEX liquidity and ' . $L->t($f['n_quiet']) . ' trade under ⟦' . self::TURN_MIN . '%⟧ of their market cap a day.';

        $sections = [];
        // The five largest.
        $lines = [];
        foreach ($d['top'] as $id) {
            $lines[] = '- ' . self::line($L, $st[$id]);
        }
        $sections[] = ['title' => 'The five largest', 'md' => implode("\n", $lines)];
        // Flags below the top.
        $flagged = [];
        foreach ($st as $id => $x) {
            if ($x['level'] !== 'pass' && !in_array($id, $d['top'], true) && $x['e']) {
                $flagged[] = $x;
            }
        }
        if ($flagged) {
            $lines = [];
            foreach (array_slice($flagged, 0, 6) as $x) {
                $lines[] = '- ' . self::b($x) . ', ' . $L->t($x['e']['mcap']) . ' of market cap: ' . self::reasons($L, $x) . '.';
            }
            $lines[] = '- ' . $L->t($f['n_clean']) . ' of ' . $L->t($f['n']) . ' stocks have no flag at all; ' . $L->t($f['n_gap']) . ' are priced ⟦' . self::GAP_WARN . '%⟧ or more away from CoinGecko on Solana.';
            $sections[] = ['title' => 'Where the board gets thin', 'md' => implode("\n", $lines)];
        }
        // How to read it.
        $lines = [
            '- The board covers CoinGecko\'s ' . Token::listJoin(array_map(function ($c) {
                return '⟪' . $c . '⟫';
            }, $d['cats'])) . ' categories, kept to coins with a Solana mint. ' . $L->t($f['nomint']) . ' more have no Solana mint (other chains, or wrapped copies).',
            '- On Solana the board holds ' . $L->t($f['liq_total']) . ' of DEX liquidity and traded ' . $L->t($f['dvol_total']) . ' on DEXs in 24h.',
            '- Flags: under ⟦$50K⟧ of Solana DEX liquidity (caution under ⟦$250K⟧), a Solana price ⟦' . self::GAP_WARN . '%⟧ or more from CoinGecko\'s (fail at ⟦' . self::GAP_FAIL . '%⟧), 24h volume under ⟦' . self::TURN_MIN . '%⟧ of market cap, and a ' . $sale . ' Jupiter exit costing ⟦' . self::EXIT_WARN . '%⟧ or more.',
            '- Stock tokens trade around the clock while the underlying market keeps exchange hours, so gaps tend to open on nights and weekends and close at the next session.',
        ];
        $sections[] = ['title' => 'How to read this board', 'md' => implode("\n", $lines)];
        return ['summary' => $sum, 'sections' => $sections];
    }

    private static function memoFocus(array $T, Ledger $L): array
    {
        $d = $T['data'];
        $f = $T['f'];
        $x = $d['stocks'][$d['focus']];
        $e = $x['e'];
        $sale = '⟦' . self::usdK(self::SALE) . '⟧';
        $small = isset($x['q'][self::SALE]) ? $x['q'][self::SALE] : null;
        $big = isset($x['q'][self::BIG_SALE]) ? $x['q'][self::BIG_SALE] : null;

        if ($x['level'] === 'pass') {
            $sum = self::b($x) . ' (' . self::nm($x) . ') is tradable on Solana near its stock price: the DEX price is ' . $L->t($e['gap']) . ' from CoinGecko\'s ' . $L->t($e['px']) . ', with ' . $L->t($e['liq']) . ' of liquidity'
                . ($small && $small['ok'] ? ', and selling ' . $sale . ' on Jupiter carries ' . self::res($L, $x, self::SALE) . '.' : '.');
        } else {
            $sum = 'Caution on ' . self::b($x) . ' (' . self::nm($x) . ') on Solana: ' . self::reasons($L, $x) . '.';
        }
        $sum .= ' It ' . ($x['level'] === 'pass' ? 'moved ' : 'trades at ' . $L->t($e['px']) . ', ') . $L->t($e['chg']) . ' in 24h, with ' . $L->t($e['mcap']) . ' of market cap and ' . $L->t($e['vol']) . ' of 24h volume.';
        if ($big) {
            $sum .= $big['ok'] ? ' A ⟦' . self::usdK(self::BIG_SALE) . '⟧ sale on Jupiter carries ' . self::res($L, $x, self::BIG_SALE) . '.' : ' Jupiter has no route for a ⟦' . self::usdK(self::BIG_SALE) . '⟧ sale.';
        }

        $lines = [];
        if (!empty($e['dex'])) {
            $lines[] = '- Solana DEX price ' . $L->t($e['dex']) . ' against CoinGecko\'s ' . $L->t($e['px']) . ', a gap of ' . $L->t($e['gap']) . '.';
        }
        if (isset($e['liq'])) {
            $lines[] = '- Solana DEX liquidity ' . $L->t($e['liq']) . ' and ' . $L->t($e['dvol']) . ' of 24h DEX volume, against ' . $L->t($e['vol']) . ' of 24h volume across all venues.';
        } else {
            $lines[] = '- CoinGecko tracks no Solana DEX pool for this mint.';
        }
        foreach ([self::SALE, self::BIG_SALE] as $usd) {
            if (!isset($x['q'][$usd])) {
                continue;
            }
            $q = $x['q'][$usd];
            $eq = $e['q'][$usd];
            $lines[] = $q['ok']
                ? '- Jupiter, selling ⟦' . self::usdK($usd) . '⟧: ' . $L->t($eq['out']) . ' back, ' . self::res($L, $x, $usd) . ' against the ' . ($q['ref'] === 'dex' ? 'Solana DEX' : 'CoinGecko') . ' price, with ' . $L->t($eq['imp']) . ' of price impact' . ($q['route'] !== '' ? ' via ' . implode(', ', array_map([Token::class, 'stripNums'], explode(', ', $q['route']))) : '') . '.'
                : '- Jupiter, selling ⟦' . self::usdK($usd) . '⟧: no route.';
        }
        if (!empty($e['turn'])) {
            $lines[] = '- Activity: 24h volume is ' . $L->t($e['turn']) . ' of market cap.';
        }
        $lines[] = '- Issuer: ' . $x['issuer'] . '. [Full token report for the mint](/t/' . $x['mint'] . ').';
        $sections = [['title' => Token::stripNums($x['sym']) . ' on Solana', 'md' => implode("\n", $lines)]];

        $lines = [];
        foreach ($d['top'] as $id) {
            if ($id !== $d['focus']) {
                $lines[] = '- ' . self::line($L, $d['stocks'][$id]);
            }
        }
        $lines[] = '- Across ' . $L->t($f['n']) . ' tokenized stocks with a Solana mint, ' . $L->t($f['n_thin']) . ' have under ⟦$50K⟧ of Solana DEX liquidity.';
        $lines[] = '- Stock tokens trade around the clock while the underlying market keeps exchange hours, so gaps tend to open on nights and weekends.';
        $sections[] = ['title' => 'Against the largest tokenized stocks', 'md' => implode("\n", $lines)];
        return ['summary' => $sum, 'sections' => $sections];
    }

    // ---------- Helpers ----------

    private static function query(array $opt): string
    {
        $arg = trim((string) (isset($opt['arg']) ? $opt['arg'] : ''));
        if ($arg === '' && !empty($opt['mint'])) {
            return (string) $opt['mint'];
        }
        if (is_sol_address($arg)) {
            return $arg;
        }
        $words = [];
        foreach (preg_split('/\s+/', $arg) as $w) {
            $w = trim($w, " \t?!.,;:'\"\$");
            if ($w !== '' && !in_array(strtolower($w), self::WORDS, true)) {
                $words[] = $w;
            }
        }
        return implode(' ', $words);
    }

    private static function categories(Ctx $ctx): array
    {
        $r = $ctx->cg->get(CoinGecko::sCategoriesList());
        $out = [];
        if ($r['ok']) {
            foreach ((array) $r['json'] as $c) {
                $id = isset($c['category_id']) ? (string) $c['category_id'] : '';
                if (preg_match('/(^|-)xstocks?(-|$)/', $id) || $id === 'tokenized-stock') {
                    $out[$id] = (string) $c['name'];
                }
            }
        }
        return $out ?: self::DEFAULT_CATS;
    }

    // The board entry the user means: mint, ticker (with or without the x), CoinGecko id, then name.
    private static function find(array $stocks, string $q)
    {
        foreach ($stocks as $id => $st) {
            if ($st['mint'] === $q) {
                return $id;
            }
        }
        $l = strtolower($q);
        $words = array_merge([$l], explode(' ', $l));
        foreach ($words as $w) {
            foreach ($stocks as $id => $st) {
                $s = strtolower($st['sym']);
                if ($s === $w || $id === $w || $s === $w . 'x') {
                    return $id;
                }
            }
        }
        foreach ($words as $w) {
            if (strlen($w) < 3) {
                continue;
            }
            foreach ($stocks as $id => $st) {
                if (strpos(strtolower($st['name']), $w) !== false) {
                    return $id;
                }
            }
        }
        return null;
    }

    private static function ev(Ledger $L, array $st): array
    {
        $L->prefix = $st['sym'] . ': ';
        $i = $st['i'];
        $e = [
            'px' => $L->add($st['call'], 'CoinGecko price', $st['px'], 'usd', $i . '.current_price'),
            'chg' => $L->add($st['call'], '24h change', $st['chg'], 'pct', $i . '.price_change_percentage_24h'),
            'mcap' => $L->add($st['call'], 'market cap', $st['mcap'], 'usd_c', $i . '.market_cap'),
            'vol' => $L->add($st['call'], '24h volume', $st['vol'], 'usd_c', $i . '.total_volume'),
            'q' => [],
        ];
        if ($st['oc']) {
            $p = 'data.' . $st['oc']['j'] . '.attributes';
            $e['dex'] = $L->add($st['oc']['call'], 'Solana DEX price', $st['dex'], 'usd', $p . '.price_usd');
            $e['liq'] = $L->add($st['oc']['call'], 'Solana DEX liquidity', $st['liq'], 'usd_c', $p . '.total_reserve_in_usd');
            $e['dvol'] = $L->add($st['oc']['call'], '24h Solana DEX volume', $st['dvol'], 'usd_c', $p . '.volume_usd.h24');
        }
        $e['gap'] = $st['gap'] !== null ? $L->derive('price gap on Solana', round($st['gap'], 3), 'pct', 'Solana DEX price divided by the CoinGecko aggregate price, minus 1', [$e['dex'], $e['px']]) : null;
        $e['turn'] = $st['turn'] !== null ? $L->derive('24h volume to market cap', round($st['turn'], 3), 'pct_abs', '24h volume divided by market cap', [$e['vol'], $e['mcap']]) : null;
        foreach ($st['q'] as $usd => $x) {
            $tag = self::usdK($usd);
            $ref = $x['ref'] === 'dex' ? $e['dex'] : $e['px'];
            $eS = $L->derive('Jupiter test sale ' . $tag, $usd, 'usd_c', 'Tokens worth this much at the ' . ($x['ref'] === 'dex' ? 'Solana DEX' : 'CoinGecko') . ' price, the amount quoted', [$ref]);
            if (!$x['ok']) {
                $e['q'][$usd] = ['size' => $eS];
                continue;
            }
            $eOut = $L->add($x['call'], 'USDC received for ' . $tag . ' worth', $x['out'], 'usd', 'outAmount');
            $eLoss = $L->derive('Jupiter result selling ' . $tag, round($x['loss'], 3), 'pct', 'USDC received divided by the sale size, minus 1', [$eOut, $eS]);
            $e['q'][$usd] = [
                'size' => $eS, 'out' => $eOut, 'loss' => $eLoss,
                'cost' => $L->derive('exit cost selling ' . $tag, round(-$x['loss'], 3), 'pct_abs', 'Minus the Jupiter result: what the sale gives up against the reference price', [$eLoss]),
                'imp' => $L->add($x['call'], 'Jupiter price impact selling ' . $tag, round($x['imp'], 4), 'pct_abs', 'priceImpactPct'),
            ];
        }
        $L->prefix = '';
        return $e;
    }

    // One summary line for a stock.
    private static function line(Ledger $L, array $x): string
    {
        $e = $x['e'];
        $s = self::b($x) . ' (' . self::nm($x) . '): ' . $L->t($e['px']) . ', ' . $L->t($e['chg']) . ' in 24h, ' . $L->t($e['mcap']) . ' of market cap; on Solana ';
        $s .= $x['liq'] > 0 ? $L->t($e['liq']) . ' of liquidity' . (!empty($e['gap']) ? ', priced ' . $L->t($e['gap']) . ' from CoinGecko' : '') : 'no DEX pool that CoinGecko tracks';
        if (isset($x['q'][self::SALE])) {
            $s .= $x['q'][self::SALE]['ok'] ? ', and a ⟦' . self::usdK(self::SALE) . '⟧ Jupiter exit carries ' . self::res($L, $x, self::SALE) : ', and no Jupiter route for ⟦' . self::usdK(self::SALE) . '⟧';
        }
        return $s . '.';
    }

    // The flags of a stock in words, with their figures.
    private static function reasons(Ledger $L, array $x): string
    {
        $e = $x['e'];
        $out = [];
        $fl = $x['fl'];
        if (isset($fl['liq'])) {
            $out[] = $x['liq'] > 0 ? ($fl['liq'] === 'fail' ? 'only ' : '') . $L->t($e['liq']) . ' of Solana DEX liquidity' : (!empty($e['liq']) ? 'no Solana DEX liquidity (' . $L->t($e['liq']) . ')' : 'no Solana DEX pool that CoinGecko tracks');
        }
        if (isset($fl['gap'])) {
            $out[] = 'a Solana price ' . $L->t($e['gap']) . ' from CoinGecko\'s';
        }
        if (isset($fl['exit'])) {
            $out[] = $x['q'][self::SALE]['ok'] ? 'a ⟦' . self::usdK(self::SALE) . '⟧ exit costing ' . $L->t($e['q'][self::SALE]['cost']) : 'no Jupiter route for ⟦' . self::usdK(self::SALE) . '⟧';
        }
        if (isset($fl['turn'])) {
            $out[] = 'only ' . $L->t($e['turn']) . ' of its market cap traded in 24h';
        }
        return $out ? Token::listJoin($out) : 'no flag';
    }

    private static function badge(array $x): array
    {
        $fl = $x['fl'];
        $lab = ['liq' => $x['liq'] > 0 ? 'Thin liquidity' : 'No Solana pool', 'exit' => 'Costly exit', 'gap' => 'Price gap', 'turn' => 'Little volume'];
        foreach (['fail', 'warn'] as $lvl) {
            foreach (['liq', 'exit', 'gap', 'turn'] as $k) {
                if (isset($fl[$k]) && $fl[$k] === $lvl) {
                    return ['badge' => $lvl, 't' => $lab[$k]];
                }
            }
        }
        return ['badge' => 'pass', 't' => 'Tradable'];
    }

    // "a cost of 0.4% [E]" or, when the sale beats the reference price, "a premium of +0.1% [E]".
    private static function res(Ledger $L, array $x, int $usd): string
    {
        return $x['q'][$usd]['loss'] > 0 ? 'a premium of ' . $L->t($x['e']['q'][$usd]['loss']) : 'a cost of ' . $L->t($x['e']['q'][$usd]['cost']);
    }

    // The stock's name for prose, without nested parentheses ("Circle Internet Group, Ondo Tokenized Stock").
    private static function nm(array $x): string
    {
        return Token::stripNums(trim(preg_replace('/\s*\(([^)]*)\)/', ', $1', $x['name']), ' ,'));
    }

    private static function b(array $x): string
    {
        return '**' . Token::stripNums($x['sym']) . '**';
    }

    private static function usdK(int $usd): string
    {
        return $usd >= 1000 ? '$' . ($usd / 1000) . 'K' : '$' . $usd;
    }
}
