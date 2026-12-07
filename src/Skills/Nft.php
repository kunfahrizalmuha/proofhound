<?php
namespace Proofhound\Skills;

use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// NFT due diligence for Solana collections. With a name it finds the collection through
// CoinGecko search, reads its floor, volume, holders and thirty-day history, and checks
// trend, demand, holder spread, drawdown and liquidity for someone buying at the floor.
// Without a name it ranks the Solana NFT board by market cap. Every run also checks
// that CoinGecko's NFT figures are fresh: when the daily series last moved, and whether
// the USD figures still use an old SOL price.
class Nft
{
    const ROWS = 12;
    // Hours since CoinGecko's series last moved before the data counts as old, then stale.
    // Live data moves at least daily: the USD floor follows SOL's price even when the SOL floor holds.
    const WARN_HOURS = 48;
    const STALE_HOURS = 96;
    // Gap between the SOL price behind CoinGecko's USD figures and spot, in percent.
    const BASIS_GAP = 10;
    const FILLER = ['due', 'diligence', 'dd', 'check', 'show', 'me', 'the', 'of', 'for', 'on', 'about', 'solana', 'sol', 'research', 'analyze', 'analyse', 'look', 'at', 'into', 'please', 'what', 'whats', "what's", 'is', 'how', 'a', 'an', 'price', 'prices', 'run', 'tell', 'give', 'get', 'buy', 'good', 'worth', 'it', 'safe', 'legit', 'now', 'today', 'and', 'or', 'should', 'i'];

    public static function meta(): array
    {
        return [
            'kind' => 'nft',
            'label' => 'NFT check',
            'cmd' => 'nft',
            'emoji' => "\u{1F5BC}",
            'mcp' => 'nft_due_diligence',
            'needs' => 'query',
            'optional' => true,
            'match' => '/\bnfts?\b|floor price|\bcollections?\b/',
            'plan' => 'Plan: find the Solana collection on CoinGecko, read its floor, volume, holders and thirty-day history, check that the data is fresh, then judge what buying at the floor means.',
            'blurb' => 'A check of a Solana NFT collection: the lowest price (the floor) over time, trading, how spread out the owners are, and how fresh the data is.',
            'every' => null,
            'example' => 'Mad Lads',
        ];
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $q = self::clean(isset($opt['arg']) ? (string) $opt['arg'] : '');
        return $q === '' ? self::board($ctx) : self::collection($ctx, $q);
    }

    // ---- One collection ----

    private static function collection(Ctx $ctx, string $q): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', 'Finding "' . $q . '" among CoinGecko\'s NFT collections');
        $sr = $ctx->cg->get(['path' => '/search', 'params' => ['query' => $q], 'ttl' => 600, 'label' => 'Search NFT collections', 'docs' => 'search-data']);
        if (!$sr['ok']) {
            $ctx->end($s, 'error', 'Search failed');
            return ['ok' => false, 'error' => 'CoinGecko search did not answer: ' . $sr['error'] . '. Try again in a minute.'];
        }
        $cands = [];
        $ql = strtolower($q);
        foreach ((array) dig($sr['json'], 'nfts', []) as $n) {
            if (empty($n['id'])) {
                continue;
            }
            $exact = strtolower((string) $n['name']) === $ql || strtolower((string) $n['symbol']) === $ql || $n['id'] === preg_replace('/[^a-z0-9]+/', '-', $ql);
            $cands[] = ['id' => (string) $n['id'], 'name' => (string) $n['name'], 'exact' => $exact];
        }
        usort($cands, function ($a, $b) {
            return (int) $b['exact'] - (int) $a['exact'];
        });
        $cands = array_slice($cands, 0, 4);
        if (!$cands) {
            $ctx->end($s, 'error', 'No match');
            return ['ok' => false, 'error' => 'CoinGecko has no NFT collection matching "' . $q . '". Check the spelling or use the full collection name, for example Mad Lads or Tensorians, or ask for the NFT board without a name to see the largest Solana collections.'];
        }
        // Several matches: read them quietly and keep the first one on Solana.
        $pick = null;
        $other = null;
        $spec = function ($id, $rec) {
            return ['path' => '/nfts/' . rawurlencode($id), 'ttl' => 300, 'label' => 'NFT collection data', 'docs' => 'nfts-id', 'record' => $rec];
        };
        if (count($cands) === 1) {
            $pick = $cands[0];
        } else {
            $specs = [];
            foreach ($cands as $i => $c) {
                $specs['c' . $i] = $spec($c['id'], false);
            }
            $pr = $ctx->cg->batch($specs);
            foreach ($cands as $i => $c) {
                $x = $pr['c' . $i];
                if (!$x['ok']) {
                    continue;
                }
                if (dig($x['json'], 'asset_platform_id') === 'solana') {
                    $pick = $c;
                    break;
                }
                $other = $other ?: ['name' => $c['name'], 'platform' => (string) dig($x['json'], 'asset_platform_id')];
            }
            if (!$pick) {
                $ctx->end($s, 'error', 'Not on Solana');
                return ['ok' => false, 'error' => $other
                    ? '"' . $other['name'] . '" is an NFT collection on ' . ($other['platform'] !== '' ? $other['platform'] : 'another chain') . ', not Solana. This check covers Solana collections only, for example Mad Lads or Tensorians.'
                    : 'CoinGecko did not return data for the collections matching "' . $q . '". Try again in a minute.'];
            }
        }
        $ctx->end($s, 'ok', 'Matched ' . $pick['name']);

        $s = $ctx->begin('fetch', 'Reading ' . $pick['name'] . ': floor, volume, holders and thirty-day history');
        $id = rawurlencode($pick['id']);
        $nspec = $spec($pick['id'], true);
        $nspec['label'] = 'NFT collection data: ' . $pick['name'];
        $r = $ctx->cg->batch([
            'nft' => $nspec,
            'chart' => ['path' => '/nfts/' . $id . '/market_chart', 'params' => ['days' => 30], 'ttl' => 900, 'label' => 'Floor and volume history, 30 days', 'docs' => 'nfts-id-market-chart'],
            'price' => self::priceSpec(),
        ]);
        if (!$r['nft']['ok']) {
            $ctx->end($s, 'error', 'No collection data');
            return ['ok' => false, 'error' => 'CoinGecko did not return data for ' . $pick['name'] . ': ' . $r['nft']['error'] . '.'];
        }
        $j = $r['nft']['json'];
        if (dig($j, 'asset_platform_id') !== 'solana') {
            $ctx->end($s, 'error', 'Not on Solana');
            return ['ok' => false, 'error' => '"' . $pick['name'] . '" is an NFT collection on ' . (dig($j, 'asset_platform_id') ?: 'another chain') . ', not Solana. This check covers Solana collections only, for example Mad Lads or Tensorians.'];
        }
        $ctx->end($s, 'ok', count(array_filter($r, function ($x) {
            return $x['ok'];
        })) . ' of ' . count($r) . ' CoinGecko endpoints answered');

        $nc = $r['nft']['call'];
        $name = (string) dig($j, 'name', $pick['name']);
        $g = function ($path) use ($j) {
            return num(dig($j, $path));
        };
        $f['floor'] = $L->add($nc, 'Floor price in SOL', $g('floor_price.native_currency'), 'sol', 'floor_price.native_currency');
        if (!$f['floor'] || $L->v($f['floor']) <= 0) {
            return ['ok' => false, 'error' => 'CoinGecko has no floor price for ' . $name . ', so there is no market to judge. Try a collection that trades, for example Mad Lads or Tensorians.'];
        }
        $f['floor_usd'] = $L->add($nc, 'Floor price in USD', $g('floor_price.usd'), 'usd', 'floor_price.usd');
        $f['mcap'] = $L->add($nc, 'Market cap in USD', $g('market_cap.usd'), 'usd_c', 'market_cap.usd');
        $f['mcap_sol'] = $L->add($nc, 'Market cap in SOL', $g('market_cap.native_currency'), 'sol', 'market_cap.native_currency');
        $f['vol'] = $L->add($nc, '24h volume in SOL', $g('volume_24h.native_currency'), 'sol', 'volume_24h.native_currency');
        $f['vol_usd'] = $L->add($nc, '24h volume in USD', $g('volume_24h.usd'), 'usd_c', 'volume_24h.usd');
        $f['rank'] = $L->add($nc, 'NFT market cap rank', $g('market_cap_rank'), 'count', 'market_cap_rank');
        $f['f24'] = $L->add($nc, 'Floor change, 24h (SOL)', $g('floor_price_24h_percentage_change.native_currency'), 'pct', 'floor_price_24h_percentage_change.native_currency');
        foreach (['7d', '14d', '30d'] as $w) {
            $f['f' . $w] = $L->add($nc, 'Floor change, ' . $w . ' (SOL)', $g('floor_price_' . $w . '_percentage_change.native_currency'), 'pct', 'floor_price_' . $w . '_percentage_change.native_currency');
        }
        $f['holders'] = $L->add($nc, 'Unique holders', $g('number_of_unique_addresses'), 'count', 'number_of_unique_addresses');
        $f['supply'] = $L->add($nc, 'Total supply', $g('total_supply'), 'count', 'total_supply');
        $f['sales'] = $L->add($nc, 'Sales in the last 24h', $g('one_day_sales'), 'count', 'one_day_sales');
        $f['avg_sale'] = $L->add($nc, 'Average sale price, 24h', $g('one_day_average_sale_price'), 'sol', 'one_day_average_sale_price');
        $f['ath'] = $L->add($nc, 'All-time high floor in SOL', $g('ath.native_currency'), 'sol', 'ath.native_currency');
        $f['ath_chg'] = $L->add($nc, 'Floor change from the all-time high (SOL)', $g('ath_change_percentage.native_currency'), 'pct', 'ath_change_percentage.native_currency');
        $athTs = strtotime((string) dig($j, 'ath_date.native_currency'));
        $f['ath_date'] = $athTs ? $L->add($nc, 'Date of the all-time high', $athTs, 'time', 'ath_date.native_currency', ['display' => gmdate('M j, Y', $athTs)]) : null;
        $hol = $L->v($f['holders']);
        $sup = $L->v($f['supply']);
        if ($hol !== null && $sup) {
            $hpi = $hol / $sup;
            $f['hpi'] = $L->derive('Unique holders per item', round($hpi, 4), 'ratio', 'Unique holders divided by total supply', [$f['holders'], $f['supply']], ['display' => number_format($hpi, 2)]);
        }
        $vs = $L->v($f['vol']);
        $ms = $L->v($f['mcap_sol']);
        if ($vs !== null && $ms) {
            $f['liq'] = $L->derive('24h volume as a share of market cap', round($vs / $ms * 100, 4), 'pct_abs', '24h volume in SOL divided by market cap in SOL', [$f['vol'], $f['mcap_sol']], ['display' => self::smallPct($vs / $ms * 100)]);
        }

        // Thirty days of floor and volume.
        $charts = [];
        $flat = null;
        if ($r['chart']['ok']) {
            $cc = $r['chart']['call'];
            $fu = (array) dig($r['chart']['json'], 'floor_price_usd', []);
            $vn = (array) dig($r['chart']['json'], 'h24_volume_native', []);
            $fn = (array) dig($r['chart']['json'], 'floor_price_native', []);
            $pts = [];
            foreach ($fu as $p) {
                if (isset($p[0], $p[1]) && num($p[1]) !== null) {
                    $pts[] = [(int) floor($p[0] / 1000), round((float) $p[1], 2)];
                }
            }
            $vals = [];
            foreach ($vn as $p) {
                if (isset($p[1]) && num($p[1]) !== null) {
                    $vals[] = (float) $p[1];
                }
            }
            if ($vals) {
                $avg = array_sum($vals) / count($vals);
                $f['vol_avg'] = $L->derive('Average 24h volume over 30 days (SOL)', round($avg, 4), 'sol', 'Mean of the daily 24h volume points in the thirty-day chart', [], ['call' => $cc, 'path' => 'h24_volume_native']);
                if ($avg > 0 && $vs !== null) {
                    $f['vol_ratio'] = $L->derive('24h volume against its thirty-day average', round($vs / $avg, 3), 'ratio', '24h volume divided by the thirty-day average', [$f['vol'], $f['vol_avg']]);
                }
            }
            $flat = self::moves($r['chart']['json'])['i'] === null && count($fn) >= 7;
            if (count($pts) >= 2) {
                $charts[] = ['title' => 'Floor price in USD, 30 days', 'sub' => $flat ? 'CoinGecko\'s series does not move in this window; see the check on how fresh the data is.' : 'Daily floor from CoinGecko, valued in USD.', 'points' => $pts, 'label' => 'Floor', 'date' => 'M j'];
            }
        }

        // Freshness: when the daily series last moved, and the SOL price behind the USD figures.
        $fresh = self::freshness($ctx, $pick['id'], $r['chart'], $f);
        self::basis($L, $r['price'], $f, $f['floor_usd'], $f['floor'], 'Floor in USD divided by floor in SOL');
        if (isset($f['spot']) && $L->has($f['floor'])) {
            $f['floor_now'] = $L->derive('Floor at today\'s SOL price', round($L->v($f['floor']) * $L->v($f['spot']), 2), 'usd', 'Floor in SOL times the current SOL price', [$f['floor'], $f['spot']]);
        }

        // Checks.
        $checks = [];
        $checks[] = self::freshCheck($L, $f, $fresh, $flat);
        if (isset($f['gap'])) {
            $checks[] = self::basisCheck($L, $f);
        }
        $f7 = $L->v($f['f7d']);
        $f30 = $L->v($f['f30d']);
        if ($f7 === null && $f30 === null) {
            $checks[] = Risk::check('floor_trend', 'Lowest price trend', 'unknown', 'CoinGecko shows no seven-day or thirty-day change in the floor (the lowest asking price) of this collection.', []);
        } else {
            $st = (($f30 !== null && $f30 <= -30) || ($f7 !== null && $f7 <= -20)) ? 'fail' : ((($f30 !== null && $f30 < -5) || ($f7 !== null && $f7 < -5)) ? 'warn' : 'pass');
            $old = isset($f['age']) && $L->v($f['age']) > self::STALE_HOURS;
            $checks[] = Risk::check('floor_trend', 'Lowest price trend', $st, 'The floor (the lowest asking price for one item) changed by ' . $L->t($f['f7d']) . ' in SOL over seven days, ' . $L->t($f['f14d']) . ' over fourteen days and ' . $L->t($f['f30d']) . ' over thirty days' . ($old ? ', as of CoinGecko\'s last update on ' . $L->t($f['moved']) : '') . '. Caution if it falls more than ⟦5%⟧ over a week or a month, fail if it falls ⟦20%⟧ in a week or ⟦30%⟧ in a month. A falling floor means the items are losing value.', [$f['f7d'], $f['f30d']]);
        }
        if ($flat) {
            $checks[] = Risk::check('volume_trend', 'Trading volume versus its usual level', 'unknown', 'CoinGecko shows the same trading volume for every day of the last thirty days, so there is no trend to judge.', []);
        } elseif (isset($f['vol_ratio'])) {
            $vr = (float) $L->v($f['vol_ratio']);
            $checks[] = Risk::check('volume_trend', 'Trading volume versus its usual level', $vr < 0.4 ? 'fail' : (($vr < 0.75 || $vr > 3) ? 'warn' : 'pass'), 'In the last 24h, ' . $L->t($f['vol']) . ' worth of items changed hands. That is ' . $L->t($f['vol_ratio']) . ' the daily average of ' . $L->t($f['vol_avg']) . ' over the past thirty days. Caution under ⟦0.75x⟧ or over ⟦3x⟧ (a sudden spike), fail under ⟦0.4x⟧, which means buyers are leaving.', [$f['vol_ratio']]);
        } else {
            $checks[] = Risk::check('volume_trend', 'Trading volume versus its usual level', 'unknown', 'CoinGecko has no trading volume history for this collection.', []);
        }
        if (isset($f['hpi'])) {
            $h = (float) $L->v($f['hpi']);
            $checks[] = Risk::check('holders', 'Owners per item', $h >= 0.4 ? 'pass' : ($h >= 0.2 ? 'warn' : 'fail'), $L->t($f['holders']) . ' different wallets own the ' . $L->t($f['supply']) . ' items in this collection, or ' . $L->t($f['hpi']) . ' owners per item. Caution below ⟦0.4⟧, fail below ⟦0.2⟧. When a few wallets hold many items, they can list them all at once and push the floor price down.', [$f['hpi']]);
        } else {
            $checks[] = Risk::check('holders', 'Owners per item', 'unknown', 'CoinGecko does not show how many wallets own this collection or how many items it has.', []);
        }
        if ($L->has($f['ath_chg'])) {
            $a = (float) $L->v($f['ath_chg']);
            $checks[] = Risk::check('drawdown', 'Drop from its highest price ever', $a > -50 ? 'pass' : ($a > -85 ? 'warn' : 'fail'), 'The floor price is ' . $L->t($f['ath_chg']) . ' compared with its highest ever, ' . $L->t($f['ath']) . ($f['ath_date'] ? ', reached on ' . $L->t($f['ath_date']) : '') . '. Caution if it is down more than ⟦50%⟧, fail beyond ⟦85%⟧. People who bought near the top are sitting on big losses and may sell as soon as the price rises a little.', [$f['ath_chg']]);
        }
        if (isset($f['liq'])) {
            $lq = (float) $L->v($f['liq']);
            $checks[] = Risk::check('liquidity', 'How easy it is to sell', $lq >= 0.2 ? 'pass' : ($lq >= 0.05 ? 'warn' : 'fail'), 'In the last 24h, trading came to ' . $L->t($f['liq']) . ' of the total value of the collection (its market cap)' . ($L->has($f['sales']) ? ', from ' . $L->t($f['sales']) . ' sales' . ($L->has($f['avg_sale']) ? ' at an average price of ' . $L->t($f['avg_sale']) : '') : '') . '. Caution under ⟦0.2%⟧ a day, fail under ⟦0.05%⟧. Below those levels, selling more than one or two items quickly means pricing them under the floor.', [$f['liq']]);
        }

        $data = ['mode' => 'collection', 'id' => $pick['id'], 'name' => $name, 'flat' => $flat, 'frozen' => $fresh && $fresh['ts'] === null, 'tables' => [], 'charts' => $charts];
        $img = dig($j, 'image.small');
        return ['ok' => true, 'subject' => ['name' => $name, 'symbol' => strtoupper((string) dig($j, 'symbol', 'NFT')), 'image' => $img ?: null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    // ---- The Solana NFT board ----

    private static function board(Ctx $ctx): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', 'Reading the Solana NFT board on CoinGecko');
        $r = $ctx->cg->batch([
            'mk' => ['path' => '/nfts/markets', 'params' => ['asset_platform_id' => 'solana', 'order' => 'market_cap_usd_desc', 'per_page' => 20, 'page' => 1], 'ttl' => 600, 'label' => 'Solana NFT collections by market cap', 'docs' => 'nfts-markets'],
            'price' => self::priceSpec(),
        ]);
        if (!$r['mk']['ok']) {
            $ctx->end($s, 'error', 'No board');
            return ['ok' => false, 'error' => 'CoinGecko did not return the Solana NFT board: ' . $r['mk']['error'] . '. Try again in a minute.'];
        }
        $mc = $r['mk']['call'];
        $rows = [];
        foreach ((array) $r['mk']['json'] as $i => $c) {
            if (isset($c['asset_platform_id']) && $c['asset_platform_id'] !== 'solana') {
                continue;
            }
            $fs = num(dig($c, 'floor_price.native_currency'));
            if ($fs === null || $fs <= 0 || empty($c['id'])) {
                continue;
            }
            $nm = (string) $c['name'];
            $L->prefix = $nm . ': ';
            $p = $i . '.';
            $rows[] = [
                'id' => $c['id'], 'name' => $nm, 'symbol' => (string) (isset($c['symbol']) ? $c['symbol'] : ''), 'image' => dig($c, 'image.small'),
                'f24' => num(dig($c, 'floor_price_24h_percentage_change.native_currency')),
                'e_floor' => $L->add($mc, 'floor in SOL', $fs, 'sol', $p . 'floor_price.native_currency'),
                'e_floor_usd' => $L->add($mc, 'floor in USD', num(dig($c, 'floor_price.usd')), 'usd', $p . 'floor_price.usd'),
                'e_vol' => $L->add($mc, '24h volume in USD', num(dig($c, 'volume_24h.usd')), 'usd_c', $p . 'volume_24h.usd'),
                'e_vol_sol' => $L->add($mc, '24h volume in SOL', num(dig($c, 'volume_24h.native_currency')), 'sol', $p . 'volume_24h.native_currency'),
                'e_mcap' => $L->add($mc, 'market cap in USD', num(dig($c, 'market_cap.usd')), 'usd_c', $p . 'market_cap.usd'),
                'e_f24' => $L->add($mc, 'floor change, 24h (SOL)', num(dig($c, 'floor_price_24h_percentage_change.native_currency')), 'pct', $p . 'floor_price_24h_percentage_change.native_currency'),
                'e_holders' => $L->add($mc, 'unique holders', num(isset($c['number_of_unique_addresses']) ? $c['number_of_unique_addresses'] : null), 'count', $p . 'number_of_unique_addresses'),
                'rate' => num(dig($c, 'floor_price.usd')) !== null ? num(dig($c, 'floor_price.usd')) / $fs : null,
            ];
            $L->prefix = '';
            if (count($rows) >= self::ROWS) {
                break;
            }
        }
        if (!$rows) {
            $ctx->end($s, 'error', 'Empty board');
            return ['ok' => false, 'error' => 'CoinGecko returned no Solana NFT collections with a floor price. Try again later.'];
        }
        $ctx->end($s, 'ok', count($rows) . ' Solana collections ranked');

        // Freshness, read from the largest collection's marketplace floors.
        $s = $ctx->begin('fetch', 'Checking how fresh CoinGecko\'s NFT figures are');
        $ch = $ctx->cg->get(['path' => '/nfts/' . rawurlencode($rows[0]['id']) . '/market_chart', 'params' => ['days' => 30], 'ttl' => 900, 'label' => 'Floor and volume history, 30 days: ' . $rows[0]['name'], 'docs' => 'nfts-id-market-chart']);
        $fresh = self::freshness($ctx, $rows[0]['id'], $ch, $f);
        $rates = array_values(array_filter(array_column($rows, 'rate')));
        if ($rates) {
            sort($rates);
            $mid = $rates[(int) floor((count($rates) - 1) / 2)];
            $f['rate_med'] = $L->derive('Median SOL price behind the board\'s USD floors', round($mid, 2), 'usd', 'Median of floor in USD divided by floor in SOL across the board', array_column($rows, 'e_floor_usd'));
            self::basis($L, $r['price'], $f, $f['rate_med'], null, null);
        }
        $ctx->end($s, isset($f['age']) && $L->v($f['age']) > self::STALE_HOURS ? 'warn' : 'ok', isset($f['age']) ? 'Series last moved ' . $L->d($f['age']) . ' ago' : 'No series to date the figures');

        $f['n'] = $L->derive('Collections on the board', count($rows), 'count', 'Solana collections with a floor price, largest market cap first', [], ['call' => $mc, 'path' => '[*]']);
        $f['mcap_sum'] = $L->derive('Combined market cap of the board', round(array_sum(array_map(function ($x) use ($L) {
            return (float) $L->v($x['e_mcap']);
        }, $rows)), 2), 'usd_c', 'Sum of market caps of the collections on the board', array_column($rows, 'e_mcap'));
        $f['vol_sum'] = $L->derive('Combined 24h volume of the board', round(array_sum(array_map(function ($x) use ($L) {
            return (float) $L->v($x['e_vol']);
        }, $rows)), 2), 'usd_c', 'Sum of 24h volumes of the collections on the board', array_column($rows, 'e_vol'));

        $movers = array_values(array_filter($rows, function ($x) {
            return $x['f24'] !== null;
        }));
        usort($movers, function ($a, $b) {
            return $b['f24'] <=> $a['f24'];
        });
        $up = array_values(array_filter(array_slice($movers, 0, 3), function ($x) {
            return $x['f24'] > 0;
        }));
        $down = array_values(array_filter(array_slice(array_reverse($movers), 0, 3), function ($x) {
            return $x['f24'] < 0;
        }));

        $trows = [];
        foreach ($rows as $x) {
            $trows[] = [
                ['tok' => ['symbol' => $x['name'], 'name' => strlen($x['symbol']) <= 12 ? $x['symbol'] : '', 'image' => $x['image']]],
                ['t' => $L->d($x['e_floor']), 'sub' => $L->d($x['e_floor_usd']), 'e' => $x['e_floor']],
                $x['e_vol'] ? ['e' => $x['e_vol']] : 'n/a',
                $x['e_f24'] ? ['chg' => $x['f24'], 'e' => $x['e_f24']] : 'n/a',
                $x['e_holders'] ? ['e' => $x['e_holders']] : 'n/a',
                ['e' => $x['e_mcap']],
            ];
        }
        $stale = (isset($f['age']) && $L->v($f['age']) > self::STALE_HOURS) || (isset($f['gap']) && abs($L->v($f['gap'])) > self::BASIS_GAP);
        $tables = [['title' => 'Solana NFT collections by market cap', 'sub' => $stale ? 'From CoinGecko. These figures look frozen; see the check on how fresh the data is before relying on them.' : 'From CoinGecko, largest market cap first. Floor change is measured in SOL.', 'call' => $mc, 'cols' => ['Collection', ['t' => 'Floor', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Floor 24h', 'num' => true], ['t' => 'Holders', 'num' => true], ['t' => 'Market cap', 'num' => true, 'hide' => true]], 'rows' => $trows]];

        $checks = [self::freshCheck($L, $f, $fresh, null, $rows[0]['name'])];
        if (isset($f['gap'])) {
            $checks[] = self::basisCheck($L, $f);
        }
        $data = ['mode' => 'board', 'rows' => $rows, 'up' => $up, 'down' => $down, 'stale' => $stale, 'fresh' => $fresh, 'tables' => $tables, 'charts' => []];
        return ['ok' => true, 'subject' => ['name' => 'Solana NFT board', 'symbol' => 'NFT', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    // ---- Shared reads and checks ----

    private static function priceSpec(): array
    {
        return ['path' => '/simple/price', 'params' => ['ids' => 'solana', 'vs_currencies' => 'usd', 'include_24hr_change' => 'true'], 'ttl' => 60, 'label' => 'SOL price', 'docs' => 'simple-price'];
    }

    // The last daily point whose floor in SOL, floor in USD or 24h volume differs from the one before.
    private static function moves($json): array
    {
        $fn = array_values((array) dig($json, 'floor_price_native', []));
        $fu = array_values((array) dig($json, 'floor_price_usd', []));
        $vn = array_values((array) dig($json, 'h24_volume_native', []));
        $last = null;
        $prev = null;
        foreach ($fn as $i => $p) {
            if (!isset($p[0], $p[1])) {
                continue;
            }
            $key = round((float) $p[1], 6) . '|' . round((float) (isset($fu[$i][1]) ? $fu[$i][1] : 0), 4) . '|' . round((float) (isset($vn[$i][1]) ? $vn[$i][1] : 0), 6);
            if ($prev !== null && $key !== $prev) {
                $last = $i;
            }
            $prev = $key;
        }
        return ['n' => count($fn), 'i' => $last, 'ts' => $last !== null ? (int) floor($fn[$last][0] / 1000) : null];
    }

    // When CoinGecko's series for a collection last moved. A flat thirty-day window is dated with the yearly chart.
    private static function freshness(Ctx $ctx, string $id, array $chart, array &$f)
    {
        $L = $ctx->L;
        if (!$chart['ok']) {
            return null;
        }
        $m = self::moves($chart['json']);
        $call = $chart['call'];
        $window = 'thirty-day';
        if ($m['i'] === null && $m['n'] >= 7) {
            $y = $ctx->cg->get(['path' => '/nfts/' . rawurlencode($id) . '/market_chart', 'params' => ['days' => 365], 'ttl' => 3600, 'label' => 'Floor and volume history, 365 days, to date the last change', 'docs' => 'nfts-id-market-chart']);
            if ($y['ok']) {
                $m = self::moves($y['json']);
                $call = $y['call'];
                $window = 'one-year';
            }
        }
        if ($m['ts'] === null) {
            return $m['n'] >= 7 ? ['ts' => null, 'window' => $window] : null;
        }
        $f['moved'] = $L->derive('Last change in CoinGecko\'s daily series', $m['ts'], 'time', 'Time of the last daily point whose floor in SOL, floor in USD or 24h volume differs from the point before', [], ['call' => $call, 'path' => 'floor_price_native', 'display' => gmdate('M j, Y', $m['ts'])]);
        $f['age'] = $L->derive('Time since the series last changed', round(max(0, time() - $m['ts']) / 3600, 2), 'hours', 'Now minus the time of the last change', [$f['moved']]);
        return ['ts' => $m['ts'], 'window' => $window];
    }

    // The SOL price implied by CoinGecko's USD figures, against the spot price.
    private static function basis(Ledger $L, array $pr, array &$f, $eUsd, $eSol, $formula)
    {
        if (!$pr['ok']) {
            return;
        }
        $f['spot'] = $L->add($pr['call'], 'SOL price', num(dig($pr['json'], 'solana.usd')), 'usd', 'solana.usd');
        if (!$f['spot']) {
            return;
        }
        $rate = $eSol ? ($L->v($eSol) ? $L->v($eUsd) / $L->v($eSol) : null) : $L->v($eUsd);
        if ($rate === null) {
            return;
        }
        if ($eSol) {
            $f['rate'] = $L->derive('SOL price behind CoinGecko\'s USD figures', round($rate, 2), 'usd', $formula, [$eUsd, $eSol]);
        } else {
            $f['rate'] = $eUsd;
        }
        $f['gap'] = $L->derive('Gap between that SOL price and spot', round(($rate / $L->v($f['spot']) - 1) * 100, 2), 'pct', 'SOL price behind the USD figures divided by the spot SOL price, minus 1', [$f['rate'], $f['spot']]);
    }

    private static function freshCheck(Ledger $L, array $f, $fresh, $flat, $who = null): array
    {
        $where = $who ? ' for **' . Token::stripNums($who) . '**, the biggest collection,' : ' for this collection';
        if (!$fresh) {
            return Risk::check('freshness', 'How fresh the data is', 'unknown', 'CoinGecko gave no day-by-day history' . $where . ' to show how old its numbers are.', []);
        }
        if ($fresh['ts'] === null) {
            return Risk::check('freshness', 'How fresh the data is', 'fail', 'CoinGecko\'s floor price, dollar floor price and trading volume' . $where . ' did not change even once in its ' . $fresh['window'] . ' history. The numbers are frozen, so they may be out of date. Check the live floor price on Magic Eden or Tensor before you buy or sell.', []);
        }
        $age = (float) $L->v($f['age']);
        $st = $age > self::STALE_HOURS ? 'fail' : ($age > self::WARN_HOURS ? 'warn' : 'pass');
        $detail = 'CoinGecko\'s floor price, dollar floor price and trading volume' . $where . ' last changed on ' . $L->t($f['moved']) . ', ' . $L->t($f['age']) . ' ago.';
        if ($st !== 'pass') {
            $detail .= ' Live numbers change every day, because the dollar floor price follows the price of SOL even when the floor in SOL stays the same. So these numbers are frozen at that date. Caution after ⟦48 hours⟧, fail after ⟦96 hours⟧. Check the live floor price on Magic Eden or Tensor before you buy or sell.';
        } else {
            $detail .= ' That is recent enough to use.';
        }
        return Risk::check('freshness', 'How fresh the data is', $st, $detail, [$f['age']]);
    }

    private static function basisCheck(Ledger $L, array $f): array
    {
        $gap = (float) $L->v($f['gap']);
        $off = abs($gap) > self::BASIS_GAP;
        return Risk::check('usd_basis', 'SOL price used for the dollar figures', $off ? 'warn' : 'pass', 'To turn prices into dollars, CoinGecko uses a SOL price of ' . $L->t($f['rate']) . ', but SOL costs ' . $L->t($f['spot']) . ' right now, a gap of ' . $L->t($f['gap']) . '. ' . ($off
            ? 'So the dollar floor prices, volumes and total values shown are ' . ($gap > 0 ? 'higher than they really are' : 'lower than they really are') . '. Compare collections in SOL instead. Caution beyond a ⟦10%⟧ gap.'
            : 'That is within ⟦10%⟧, so the dollar figures match today\'s SOL price.'), [$f['gap']]);
    }

    public static function memo(array $T, Ledger $L): array
    {
        return $T['data']['mode'] === 'board' ? self::memoBoard($T, $L) : self::memoCollection($T, $L);
    }

    private static function memoCollection(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        $nm = '**' . Token::stripNums($d['name']) . '**';
        $words = [
            'freshness' => ['fail' => 'CoinGecko\'s figures for it are stale', 'warn' => 'CoinGecko\'s figures for it may be frozen'],
            'usd_basis' => ['warn' => 'its USD figures use an old SOL price'],
            'floor_trend' => ['fail' => 'the floor is falling fast', 'warn' => 'the floor is slipping'],
            'volume_trend' => ['fail' => 'volume has dried up', 'warn' => 'volume is off its usual level'],
            'holders' => ['fail' => 'ownership is concentrated', 'warn' => 'ownership is fairly concentrated'],
            'drawdown' => ['fail' => 'the floor sits far below its peak', 'warn' => 'the floor is well below its peak'],
            'liquidity' => ['fail' => 'trading is very thin', 'warn' => 'trading is thin'],
        ];
        $issues = [];
        foreach ($T['checks'] as $c) {
            if (isset($words[$c['key']][$c['status']])) {
                $issues[] = $words[$c['key']][$c['status']];
            }
        }
        $sum = $issues ? 'Caution on ' . $nm . ': ' . Token::listJoin($issues) . '.' : $nm . ' clears every NFT check that had data.';
        $stale = $d['frozen'] || (isset($f['age']) && $L->v($f['age']) > self::STALE_HOURS);
        $sum .= ' ' . ($stale ? 'At CoinGecko\'s last update the floor was ' : 'The floor is ') . $t('floor') . ($has('floor_usd') ? ' (' . $t('floor_usd') . ')' : '') . ($has('vol') ? ' with 24h volume of ' . $t('vol') : '') . ($has('mcap') ? ' and a market cap of ' . $t('mcap') : '') . '.';
        if ($has('f7d') || $has('holders')) {
            $sum .= ' ' . ($has('f7d') ? 'In SOL it moved ' . $t('f7d') . ' over seven days and ' . $t('f30d') . ' over thirty' : '') . ($has('f7d') && $has('holders') ? ', and ' : '') . ($has('holders') ? $t('holders') . ' wallets hold its ' . $t('supply') . ' items' : '') . '.';
        }
        if (isset($f['gap']) && abs($L->v($f['gap'])) > self::BASIS_GAP && $has('floor_now')) {
            $sum .= ' At today\'s SOL price of ' . $t('spot') . ' that floor is worth ' . $t('floor_now') . ', not the ' . $t('floor_usd') . ' CoinGecko shows.';
        }

        $sections = [];
        $lines = [];
        $lines[] = '- **Entry:** one item at the floor costs ' . $t('floor') . (isset($f['floor_now']) ? ', about ' . $t('floor_now') . ' at today\'s SOL price' : ($has('floor_usd') ? ', about ' . $t('floor_usd') : '')) . '.';
        if ($has('sales') || isset($f['liq'])) {
            $lines[] = '- **Exit:** ' . ($has('sales') ? $t('sales') . ($L->v($f['sales']) == 1 ? ' sale' : ' sales') . ' went through in the last day' : 'CoinGecko reports no sales count') . (isset($f['liq']) ? ' and 24h volume is ' . $t('liq') . ' of the market cap' : '') . '. Selling fast usually means listing under the floor, so size a position you can hold.';
        }
        if ($has('f7d')) {
            $lines[] = '- **Trend:** the floor moved ' . $t('f7d') . ' in SOL over seven days, ' . ($L->v($f['f7d']) < 0 ? 'so a buy now catches a falling price unless it steadies.' : 'so a buy now pays up after a run.');
        }
        if (isset($f['hpi'])) {
            $lines[] = '- **Holders:** ' . $t('hpi') . ' unique holders per item' . ($L->v($f['hpi']) >= 0.4 ? ' spreads supply across many wallets, so no single seller sets the floor.' : ' means a few wallets hold many items and can push the floor down when they sell.');
        }
        if ($has('ath_chg')) {
            $lines[] = '- **Peak:** the floor is ' . $t('ath_chg') . ' from its high of ' . $t('ath') . '. ' . ($L->v($f['ath_chg']) < -50 ? 'Most earlier buyers are under water, which tends to cap bounces.' : 'It still trades near its best levels.');
        }
        if ($d['frozen'] || (isset($f['age']) && $L->v($f['age']) > self::WARN_HOURS)) {
            $lines[] = '- **Check first:** ' . ($d['frozen'] ? 'CoinGecko\'s figures for it did not change in the past year.' : 'CoinGecko\'s figures for it last changed on ' . $t('moved') . '.') . ' Look up the live floor and recent sales on Magic Eden or Tensor before you buy.';
        }
        $sections[] = ['title' => 'Buying at the floor', 'md' => implode("\n", $lines)];

        $lines = [];
        if ($has('f24')) {
            $lines[] = '- Floor change in SOL: ' . $t('f24') . ' in 24h, ' . $t('f7d') . ' over seven days, ' . $t('f14d') . ' over fourteen and ' . $t('f30d') . ' over thirty.';
        }
        if ($d['flat']) {
            $lines[] = '- 24h volume of ' . $t('vol') . ($has('vol_usd') ? ' (' . $t('vol_usd') . ')' : '') . '; the thirty-day series repeats that one value.';
        } elseif (isset($f['vol_ratio'])) {
            $lines[] = '- 24h volume of ' . $t('vol') . ($has('vol_usd') ? ' (' . $t('vol_usd') . ')' : '') . ' against a thirty-day average of ' . $t('vol_avg') . ', ' . $t('vol_ratio') . ' the usual pace.';
        }
        if ($has('rank')) {
            $lines[] = '- CoinGecko NFT market cap rank ' . $t('rank') . ', market cap ' . $t('mcap_sol') . '.';
        }
        if ($lines) {
            $sections[] = ['title' => 'Market figures', 'md' => implode("\n", $lines)];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }

    private static function memoBoard(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $nm = function ($x) {
            return '**' . Token::stripNums($x['name']) . '**';
        };
        $lead = $d['rows'][0];
        if ($d['stale']) {
            $sum = 'CoinGecko\'s Solana NFT board looks frozen' . (isset($f['moved']) ? ': the figures for ' . $nm($lead) . ' last changed on ' . $t('moved') : '') . (isset($f['gap']) && abs($L->v($f['gap'])) > self::BASIS_GAP ? (isset($f['moved']) ? ', and' : ':') . ' its USD floors value SOL at ' . $t('rate_med') . ' while SOL trades at ' . $t('spot') : '') . '. Read it as a snapshot from then.';
        } else {
            $sum = 'The ' . $t('n') . ' largest Solana NFT collections on CoinGecko are worth ' . $t('mcap_sum') . ' together and traded ' . $t('vol_sum') . ' in 24h.';
        }
        $sum .= ' ' . $nm($lead) . ' leads with a market cap of ' . $L->t($lead['e_mcap']) . ' and a floor of ' . $L->t($lead['e_floor']) . '.';
        $mv = [];
        $are = $d['stale'] ? 'were ' : 'are ';
        $is = $d['stale'] ? 'was ' : 'is ';
        if ($d['up']) {
            $mv[] = 'the biggest 24h floor gain' . (count($d['up']) > 1 ? 's ' . $are : ' ' . $is) . Token::listJoin(array_map(function ($x) use ($L, $nm) {
                return $nm($x) . ' (' . $L->t($x['e_f24']) . ')';
            }, array_slice($d['up'], 0, 2)));
        }
        if ($d['down']) {
            $mv[] = 'the biggest drop' . (count($d['down']) > 1 ? 's ' . $are : ' ' . $is) . Token::listJoin(array_map(function ($x) use ($L, $nm) {
                return $nm($x) . ' (' . $L->t($x['e_f24']) . ')';
            }, array_slice($d['down'], 0, 2)));
        }
        $sum .= $mv ? ($d['stale'] ? ' At that point, in SOL, ' : ' In SOL, ') . implode(' and ', $mv) . '.' : ' No collection on the board moved its floor in the last 24h.';

        $sections = [];
        $lines = [];
        foreach (array_merge(array_slice($d['up'], 0, 3), array_slice($d['down'], 0, 3)) as $x) {
            $lines[] = '- ' . $nm($x) . ': floor ' . $L->t($x['e_f24']) . ' in 24h to ' . $L->t($x['e_floor']) . ', on ' . $L->t($x['e_vol_sol']) . ' of volume.';
        }
        if ($lines) {
            $sections[] = ['title' => $d['stale'] ? 'Biggest movers at the last update' : 'Biggest movers', 'md' => implode("\n", $lines)];
        }
        $lines = [];
        $lines[] = '- Together the board is worth ' . $t('mcap_sum') . ' and traded ' . $t('vol_sum') . ' in 24h.';
        if ($d['stale']) {
            $lines[] = '- The figures look frozen, so treat ranks and floors as a snapshot and check live floors on Magic Eden or Tensor before acting.';
            if (isset($f['gap']) && abs($L->v($f['gap'])) > self::BASIS_GAP) {
                $lines[] = '- USD values use an old SOL price; compare collections by their SOL floor instead.';
            }
        }
        $lines[] = '- For full due diligence on one collection, ask for it by name, for example [Mad Lads](/?q=' . rawurlencode('nft Mad Lads') . ').';
        $sections[] = ['title' => 'How to read the board', 'md' => implode("\n", $lines)];
        return ['summary' => $sum, 'sections' => $sections];
    }

    public static function title(array $T): string
    {
        $d = $T['data'];
        return ($d['mode'] === 'board' ? 'Solana NFT board' : $d['name'] . ' NFT check') . ', ' . gmdate('M j, H:i') . ' UTC';
    }

    // Strip request words around the collection name: "check the floor of mad lads nft" reads "mad lads".
    private static function clean(string $q): string
    {
        $q = preg_replace('/\b(?:nfts?|collections?|floor(?:\s+prices?)?)\b/i', ' ', $q);
        $w = preg_split('/\s+/', trim((string) $q));
        $norm = function ($x) {
            return strtolower(trim((string) $x, " \t?!.,'\""));
        };
        while ($w && ($norm($w[0]) === '' || in_array($norm($w[0]), self::FILLER, true))) {
            array_shift($w);
        }
        while ($w && ($norm($w[count($w) - 1]) === '' || in_array($norm($w[count($w) - 1]), self::FILLER, true))) {
            array_pop($w);
        }
        return trim(implode(' ', $w), " \t?!.,'\"");
    }

    // Volume shares are small: keep two significant digits instead of rounding to zero.
    private static function smallPct(float $v): string
    {
        return abs($v) >= 1 ? Format::pct($v, false) : Format::sig(abs($v), 2) . '%';
    }
}
