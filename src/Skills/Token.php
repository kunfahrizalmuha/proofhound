<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Jupiter;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Token due diligence. collect() gathers and records evidence, checks()
// scores it, memo() writes the report. Rule thresholds are written as
// ⟦value⟧ so the reader and the Verifier can tell policy from data.
class Token
{
    // Money in the pool locked or burned. Probed on Dec 7, 2026: older Raydium pools of WIF, POPCAT, AVA and
    // jellyjelly sit at 99% or more, BONK's Orca pool and BOME's Raydium pool near 0%, pump.fun graduates on
    // PumpSwap at 100% (burned at migration) or near 0% (pools made by hand). Concentrated pools hold LP positions
    // as NFTs, so an established token is never failed for this; a young unlisted one is.
    const LOCK_OK = 90;          // percent locked or burned that counts as locked
    const LOCK_LOW = 10;         // under this, a young token's pool money can be taken out almost entirely
    const LOCK_YOUNG_DAYS = 30;  // a token younger than this and not listed on CoinGecko is held to the rule

    // The real-wallet sale: a small sale built by Jupiter for a top holder that is an ordinary wallet, simulated on
    // Solana with no signature. Nothing is signed or sent.
    const SELL_TEST_USD = 20;       // size of the simulated sale at the CoinGecko price
    const SELL_TEST_MIN_SOL = 0.01; // the test wallet must hold this much SOL for the network fee
    const SYSTEM_PROGRAM = '11111111111111111111111111111111';

    public static function collect(Ctx $ctx, string $mint, array $opt = []): array
    {
        $L = $ctx->L;
        $f = [];
        $data = ['pools' => [], 'holders' => [], 'series' => [], 'hourly' => [], 'insights' => [], 'peers' => [], 'categories' => [], 'socials' => []];

        // 1. CoinGecko onchain data, all at once.
        $s = $ctx->begin('fetch', 'Pulling market data, pools, holders and security flags from CoinGecko');
        $specs = [
            'token' => CoinGecko::sToken($mint),
            'info' => CoinGecko::sTokenInfo($mint),
            'holders' => CoinGecko::sHolders($mint),
            'pools' => CoinGecko::sPools($mint),
            'day' => CoinGecko::sOhlcv($mint, 'day', 1, 31),
            'hour' => CoinGecko::sOhlcv($mint, 'hour', 1, 48),
            'sol' => CoinGecko::sSimplePrice(['solana']),
            'trend' => CoinGecko::sTrendingPools('1h'),
        ];
        if (empty($opt['light'])) {
            $specs['hchart'] = CoinGecko::sHoldersChart($mint, '30');
            $specs['trades'] = CoinGecko::sTrades($mint, 0);
        }
        $r = $ctx->cg->batch($specs);
        $answered = 0;
        foreach ($r as $x) {
            $answered += $x['ok'] ? 1 : 0;
        }
        if (!$r['token']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko returned no onchain data for this mint');
            return ['ok' => false, 'error' => 'CoinGecko has no Solana market data for this mint. It may not trade on any DEX yet.'];
        }
        $ctx->end($s, 'ok', $answered . ' of ' . count($r) . ' CoinGecko endpoints answered');

        $tc = $r['token']['call'];
        $ta = dig($r['token']['json'], 'data.attributes', []);
        $ia = $r['info']['ok'] ? dig($r['info']['json'], 'data.attributes', []) : [];
        $ic = $r['info']['call'];
        $dec = (int) (isset($ta['decimals']) ? $ta['decimals'] : 0);
        $coinId = !empty($ta['coingecko_coin_id']) ? $ta['coingecko_coin_id'] : (!empty($ia['coingecko_coin_id']) ? $ia['coingecko_coin_id'] : null);
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : (isset($ia['image_url']) ? $ia['image_url'] : null);
        $subject = [
            'mint' => $mint,
            'name' => isset($ta['name']) ? $ta['name'] : 'Unknown token',
            'symbol' => isset($ta['symbol']) ? $ta['symbol'] : '?',
            'image' => $image,
            'coin_id' => $coinId,
            'decimals' => $dec,
        ];

        $f['price'] = $L->add($tc, 'Price', num(dig($ta, 'price_usd')), 'usd', 'data.attributes.price_usd');
        $f['fdv'] = $L->add($tc, 'Fully diluted value', num(dig($ta, 'fdv_usd')), 'usd_c', 'data.attributes.fdv_usd');
        $f['mcap'] = $L->add($tc, 'Market cap (onchain)', num(dig($ta, 'market_cap_usd')), 'usd_c', 'data.attributes.market_cap_usd');
        $f['liq'] = $L->add($tc, 'DEX liquidity across all pools', num(dig($ta, 'total_reserve_in_usd')), 'usd_c', 'data.attributes.total_reserve_in_usd');
        $f['vol24'] = $L->add($tc, '24h DEX volume', num(dig($ta, 'volume_usd.h24')), 'usd_c', 'data.attributes.volume_usd.h24');
        $f['supply'] = $L->add($tc, 'Total supply', num(dig($ta, 'normalized_total_supply')), 'amount', 'data.attributes.normalized_total_supply');
        if ($L->has($f['vol24']) && $L->has($f['liq']) && $L->v($f['liq']) > 0) {
            $f['turnover'] = $L->derive('24h volume to liquidity', round($L->v($f['vol24']) / $L->v($f['liq']), 3), 'ratio', '24h DEX volume divided by DEX liquidity', [$f['vol24'], $f['liq']]);
        }
        if ($r['sol']['ok']) {
            $f['sol_price'] = $L->add($r['sol']['call'], 'SOL price', num(dig($r['sol']['json'], 'solana.usd')), 'usd', 'solana.usd');
            $f['sol_24h'] = $L->add($r['sol']['call'], 'SOL 24h change', num(dig($r['sol']['json'], 'solana.usd_24h_change')), 'pct', 'solana.usd_24h_change');
        }

        // Token info: security flags and holder distribution.
        if ($ia) {
            $f['gt_score'] = $L->add($ic, 'GeckoTerminal trust score', num(dig($ia, 'gt_score')), 'score', 'data.attributes.gt_score');
            $f['holders'] = $L->add($ic, 'Holder count', num(dig($ia, 'holders.count')), 'count', 'data.attributes.holders.count');
            $f['top10'] = $L->add($ic, 'Supply held by the top 10 holders', num(dig($ia, 'holders.distribution_percentage.top_10')), 'pct_abs', 'data.attributes.holders.distribution_percentage.top_10');
            $f['top11_20'] = $L->add($ic, 'Supply held by holders ranked 11 to 20', num(dig($ia, 'holders.distribution_percentage.11_20')), 'pct_abs', 'data.attributes.holders.distribution_percentage.11_20');
            $f['dev_pct'] = $L->add($ic, 'Developer wallet holding', num(dig($ia, 'developer_holding_percentage')), 'pct_abs', 'data.attributes.developer_holding_percentage');
            $cgMint = dig($ia, 'mint_authority');
            $cgFreeze = dig($ia, 'freeze_authority');
            $hp = dig($ia, 'is_honeypot');
            $f['cg_mint'] = $L->add($ic, 'Mint authority (CoinGecko)', $cgMint, 'text', 'data.attributes.mint_authority', ['display' => $cgMint === 'no' ? 'Revoked' : ($cgMint === 'yes' ? 'Active' : 'Unknown')]);
            $f['cg_freeze'] = $L->add($ic, 'Freeze authority (CoinGecko)', $cgFreeze, 'text', 'data.attributes.freeze_authority', ['display' => $cgFreeze === 'no' ? 'Revoked' : ($cgFreeze === 'yes' ? 'Active' : 'Unknown')]);
            $f['honeypot'] = $L->add($ic, 'Honeypot flag', $hp, 'text', 'data.attributes.is_honeypot', ['display' => $hp === 'yes' ? 'Flagged as honeypot' : ($hp === 'no' ? 'Not flagged' : 'Not assessed')]);
            $sites = array_values(array_filter((array) dig($ia, 'websites', [])));
            $data['socials'] = [
                'website' => $sites ? $sites[0] : null,
                'twitter' => dig($ia, 'twitter_handle'),
                'telegram' => dig($ia, 'telegram_handle'),
                'discord' => dig($ia, 'discord_url'),
            ];
            $f['socials'] = $L->add($ic, 'Listed links', count(array_filter($data['socials'])), 'count', 'data.attributes.websites, twitter_handle, telegram_handle, discord_url');
            $data['categories'] = (array) dig($ia, 'categories', []);
            $data['gt_details'] = dig($ia, 'gt_score_details');
            $data['gt_verified'] = !empty($ia['gt_verified']);
            $data['nsfw'] = !empty($ia['is_nsfw']);
            $data['socials']['farcaster'] = dig($ia, 'farcaster_url');
            $data['socials']['zora'] = dig($ia, 'zora_url');
            $f['top21_40'] = $L->add($ic, 'Supply held by holders ranked 21 to 40', num(dig($ia, 'holders.distribution_percentage.21_40')), 'pct_abs', 'data.attributes.holders.distribution_percentage.21_40');
            $f['rest'] = $L->add($ic, 'Supply held by all other holders', num(dig($ia, 'holders.distribution_percentage.rest')), 'pct_abs', 'data.attributes.holders.distribution_percentage.rest');
            $dev = (string) dig($ia, 'developer_address', '');
            if (is_sol_address($dev)) {
                $data['dev_address'] = $dev;
                $f['dev_addr'] = $L->add($ic, 'Developer wallet', $dev, 'text', 'data.attributes.developer_address', ['display' => short_addr($dev, 5, 5)]);
            }
            $lp = dig($ia, 'launchpad_details');
            if (is_array($lp) && isset($lp['graduation_percentage'])) {
                $done = !empty($lp['completed']);
                $data['launchpad'] = ['progress' => num($lp['graduation_percentage']), 'completed' => $done, 'completed_at' => !empty($lp['completed_at']) ? strtotime($lp['completed_at']) : null, 'pool' => isset($lp['migrated_destination_pool_address']) ? $lp['migrated_destination_pool_address'] : null];
                $f['lp_progress'] = $L->add($ic, 'Bonding curve progress', num($lp['graduation_percentage']), 'pct_abs', 'data.attributes.launchpad_details.graduation_percentage');
                $f['lp_done'] = $L->add($ic, 'Graduated from the launchpad', $done ? 'yes' : 'no', 'text', 'data.attributes.launchpad_details.completed', ['display' => $done ? 'Yes' : 'Not yet']);
                if ($done && $data['launchpad']['completed_at']) {
                    $f['lp_at'] = $L->add($ic, 'Graduated at', $data['launchpad']['completed_at'], 'time', 'data.attributes.launchpad_details.completed_at');
                }
            }
            $data['description'] = self::firstSentence((string) dig($ia, 'description', ''));
        }

        // Top holders list (Analyst plan endpoint).
        if ($r['holders']['ok']) {
            $hc = $r['holders']['call'];
            $list = (array) dig($r['holders']['json'], 'data.attributes.holders', []);
            $sum = 0.0;
            foreach (array_slice($list, 0, 10) as $i => $h) {
                $pct = num($h['percentage']);
                $sum += (float) $pct;
                $data['holders'][] = [
                    'rank' => (int) $h['rank'],
                    'address' => $h['address'],
                    'label' => $h['label'],
                    'pct' => $pct,
                    'value' => num($h['value']),
                    'amount' => isset($h['amount']) ? num($h['amount']) : null,
                    'e' => $L->add($hc, 'Holder #' . (int) $h['rank'] . ' share of supply', $pct, 'pct_abs', 'data.attributes.holders.' . $i . '.percentage'),
                ];
            }
            if ($list) {
                $f['top1'] = $data['holders'][0]['e'];
                if (!$L->has(isset($f['top10']) ? $f['top10'] : null) && count($list) >= 10) {
                    $f['top10'] = $L->derive('Supply held by the top 10 holders', round($sum, 2), 'pct_abs', 'Sum of the 10 largest holder percentages', [], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].percentage']);
                }
            }
        }

        // Pools.
        if ($r['pools']['ok']) {
            $pc = $r['pools']['call'];
            $rows = [];
            foreach ((array) dig($r['pools']['json'], 'data', []) as $i => $p) {
                $a = $p['attributes'];
                $rows[] = [
                    'i' => $i,
                    'address' => $a['address'],
                    'name' => $a['name'],
                    'dex' => dig($p, 'relationships.dex.data.id'),
                    'liq' => (float) num($a['reserve_in_usd']),
                    'vol24' => (float) num(dig($a, 'volume_usd.h24')),
                    'chg1h' => num(dig($a, 'price_change_percentage.h1')),
                    'chg6h' => num(dig($a, 'price_change_percentage.h6')),
                    'chg24' => num(dig($a, 'price_change_percentage.h24')),
                    'buys24' => (int) dig($a, 'transactions.h24.buys', 0),
                    'sells24' => (int) dig($a, 'transactions.h24.sells', 0),
                    'tx' => (array) dig($a, 'transactions', []),
                    'vol' => (array) dig($a, 'volume_usd', []),
                    'chg' => (array) dig($a, 'price_change_percentage', []),
                    'native' => num(isset($a['base_token_price_native_currency']) ? $a['base_token_price_native_currency'] : null),
                    'is_base' => (string) dig($p, 'relationships.base_token.data.id') === 'solana_' . $mint,
                    'created' => $a['pool_created_at'] ? strtotime($a['pool_created_at']) : null,
                ];
            }
            $active = array_values(array_filter($rows, function ($x) {
                return $x['liq'] >= 1000;
            }));
            usort($rows, function ($a, $b) {
                return $b['liq'] <=> $a['liq'];
            });
            $data['pools'] = array_slice($rows, 0, 8);
            $data['pools_call'] = $pc;
            $f['pool_count'] = $L->derive('Pools with real liquidity', count($active), 'count', 'Pools in the response with reserve_in_usd of at least 1,000 USD', [], ['call' => $pc, 'path' => 'data[*].attributes.reserve_in_usd']);
            if ($rows) {
                $top = $rows[0];
                $ti = $top['i'];
                $data['top_pool'] = $top;
                $f['top_liq'] = $L->add($pc, 'Liquidity in the deepest pool', $top['liq'], 'usd_c', 'data.' . $ti . '.attributes.reserve_in_usd');
                $f['buys24'] = $L->add($pc, '24h buys in the deepest pool', $top['buys24'], 'count', 'data.' . $ti . '.attributes.transactions.h24.buys');
                $f['sells24'] = $L->add($pc, '24h sells in the deepest pool', $top['sells24'], 'count', 'data.' . $ti . '.attributes.transactions.h24.sells');
                if ($top['buys24'] + $top['sells24'] > 0) {
                    $f['buy_share'] = $L->derive('Share of trades that were buys', round(100 * $top['buys24'] / ($top['buys24'] + $top['sells24']), 1), 'pct_abs', 'Buys divided by buys plus sells, deepest pool, 24h', [$f['buys24'], $f['sells24']]);
                }
                $f['pool_chg1h'] = $L->add($pc, '1h price change (deepest pool)', $top['chg1h'], 'pct', 'data.' . $ti . '.attributes.price_change_percentage.h1');
                $base = 'data.' . $ti . '.attributes.';
                $f['pool_chg5m'] = $L->add($pc, '5m price change (deepest pool)', num(isset($top['chg']['m5']) ? $top['chg']['m5'] : null), 'pct', $base . 'price_change_percentage.m5');
                $f['pool_chg6h'] = $L->add($pc, '6h price change (deepest pool)', $top['chg6h'], 'pct', $base . 'price_change_percentage.h6');
                foreach (['m5' => '5m', 'h1' => '1h', 'h6' => '6h'] as $w => $wl) {
                    $f['buys_' . $w] = $L->add($pc, $wl . ' buys in the deepest pool', isset($top['tx'][$w]['buys']) ? (int) $top['tx'][$w]['buys'] : null, 'count', $base . 'transactions.' . $w . '.buys');
                    $f['sells_' . $w] = $L->add($pc, $wl . ' sells in the deepest pool', isset($top['tx'][$w]['sells']) ? (int) $top['tx'][$w]['sells'] : null, 'count', $base . 'transactions.' . $w . '.sells');
                    $f['vol_' . $w] = $L->add($pc, $wl . ' volume in the deepest pool', num(isset($top['vol'][$w]) ? $top['vol'][$w] : null), 'usd_c', $base . 'volume_usd.' . $w);
                }
                $f['buyers24'] = $L->add($pc, '24h unique buyers (deepest pool)', isset($top['tx']['h24']['buyers']) ? (int) $top['tx']['h24']['buyers'] : null, 'count', $base . 'transactions.h24.buyers');
                $f['sellers24'] = $L->add($pc, '24h unique sellers (deepest pool)', isset($top['tx']['h24']['sellers']) ? (int) $top['tx']['h24']['sellers'] : null, 'count', $base . 'transactions.h24.sellers');
                if ($top['is_base'] && $top['native'] !== null) {
                    $f['price_sol'] = $L->add($pc, 'Price in SOL', $top['native'], 'sol', $base . 'base_token_price_native_currency');
                }
                if ($L->has(isset($f['sol_price']) ? $f['sol_price'] : null) && $L->v($f['sol_price']) > 0) {
                    $f['pool_sol'] = $L->derive('SOL side of the deepest pool, about half its liquidity', round($top['liq'] / 2 / $L->v($f['sol_price']), 2), 'sol', 'Liquidity of the deepest pool divided by two, divided by the SOL price', [$f['top_liq'], $f['sol_price']]);
                }
                $data['dexes'] = array_values(array_unique(array_filter(array_column($rows, 'dex'))));
                if (!empty($data['launchpad']['pool'])) {
                    foreach ($rows as $x) {
                        if ($x['address'] === $data['launchpad']['pool']) {
                            $data['launchpad']['dex'] = $x['dex'];
                        }
                    }
                }
                $f['pool_chg24'] = $L->add($pc, '24h price change (deepest pool)', $top['chg24'], 'pct', 'data.' . $ti . '.attributes.price_change_percentage.h24');
            }
            $oldest = null;
            foreach ($active as $x) {
                if ($x['created'] && ($oldest === null || $x['created'] < $oldest['created'])) {
                    $oldest = $x;
                }
            }
            if ($oldest) {
                $f['pool_age'] = $L->derive('Age of the oldest active pool', round((time() - $oldest['created']) / 3600, 3), 'hours', 'Now minus pool_created_at of the oldest pool with liquidity', [], ['call' => $pc, 'path' => 'data.' . $oldest['i'] . '.attributes.pool_created_at']);
            }
        }

        // Money in the pool locked or burned. Only the pool detail carries it (the pools list does not), so the two
        // deepest pools are read and the first that reports a lock is used.
        if (!empty($data['pools'])) {
            $lockSpecs = [];
            foreach (array_slice($data['pools'], 0, 2) as $k => $x) {
                if (!empty($x['address'])) {
                    $lockSpecs['p' . $k] = ['path' => '/onchain/networks/solana/pools/' . $x['address'], 'ttl' => 600, 'label' => 'Pool detail, ' . $x['name'] . ': money locked', 'docs' => 'pool-address'];
                }
            }
            $lr = $lockSpecs ? $ctx->cg->batch($lockSpecs) : [];
            foreach (array_slice($data['pools'], 0, 2) as $k => $x) {
                $res = isset($lr['p' . $k]) ? $lr['p' . $k] : null;
                $v = $res && $res['ok'] ? num(dig($res['json'], 'data.attributes.locked_liquidity_percentage')) : null;
                if ($v !== null) {
                    $f['lp_locked'] = $L->add($res['call'], 'Share of the main pool locked or burned', (float) $v, 'pct_abs', 'data.attributes.locked_liquidity_percentage');
                    $data['lock_pool'] = ['name' => $x['name'], 'dex' => $x['dex'], 'rank' => $k];
                    break;
                }
            }
            if (!isset($data['lock_pool'])) {
                $data['lock_dexes'] = array_values(array_unique(array_filter(array_column(array_slice($data['pools'], 0, 2), 'dex'))));
            }
        }

        // Trending on CoinGecko: the token's place among Solana's trending pools in the last hour.
        if ($r['trend']['ok']) {
            foreach (array_values((array) dig($r['trend']['json'], 'data', [])) as $i => $p) {
                if ((string) dig($p, 'relationships.base_token.data.id') === 'solana_' . $mint) {
                    $f['trend_rank'] = $L->add($r['trend']['call'], 'Rank in CoinGecko trending pools (Solana, 1h)', $i + 1, 'count', 'data.' . $i, ['display' => '#' . ($i + 1)]);
                    break;
                }
            }
        }

        // Daily candles: returns, drawdown, volatility.
        if ($r['day']['ok']) {
            $dc = $r['day']['call'];
            $rows = array_reverse((array) dig($r['day']['json'], 'data.attributes.ohlcv_list', []));
            $closes = [];
            foreach ($rows as $row) {
                $closes[] = (float) $row[4];
                $data['series'][] = [(int) $row[0], (float) $row[4], (float) $row[5]];
            }
            $data['series_call'] = $dc;
            $hi = null;
            foreach ($rows as $k => $row) {
                if ($hi === null || (float) $row[2] > (float) $rows[$hi][2]) {
                    $hi = $k;
                }
            }
            if ($hi !== null && (float) $rows[$hi][2] > 0) {
                $f['win_high'] = $L->add($dc, 'Highest price in the daily candles', (float) $rows[$hi][2], 'usd', 'data.attributes.ohlcv_list[' . $hi . '].2', ['note' => 'Highest daily high in the window CoinGecko returned']);
                $f['win_high_at'] = $L->add($dc, 'Day of that high', (int) $rows[$hi][0], 'time', 'data.attributes.ohlcv_list[' . $hi . '].0', ['display' => gmdate('M j', (int) $rows[$hi][0])]);
                if ($L->has(isset($f['price']) ? $f['price'] : null)) {
                    $f['win_high_dd'] = $L->derive('Distance from that high', round(($L->v($f['price']) / (float) $rows[$hi][2] - 1) * 100, 2), 'pct', 'Price now divided by the highest daily high, minus 1', [$f['price'], $f['win_high']]);
                }
            }
            $n = count($closes);
            if ($n >= 8 && $closes[$n - 8] > 0) {
                $f['calc7d'] = $L->derive('7d change from daily closes', round(($closes[$n - 1] / $closes[$n - 8] - 1) * 100, 2), 'pct', 'Latest daily close divided by the close 7 days earlier, minus 1', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[*][4]']);
            }
            if ($n >= 2) {
                $peak = $closes[0];
                $dd = 0.0;
                $rets = [];
                for ($i = 1; $i < $n; $i++) {
                    $peak = max($peak, $closes[$i]);
                    if ($peak > 0) {
                        $dd = min($dd, $closes[$i] / $peak - 1);
                    }
                    if ($closes[$i - 1] > 0) {
                        $rets[] = $closes[$i] / $closes[$i - 1] - 1;
                    }
                }
                $f['max_dd'] = $L->derive('Deepest drop from a peak in the window', round($dd * 100, 2), 'pct', 'Minimum over days of close divided by the running maximum close, minus 1', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[*][4]']);
                if (count($rets) >= 5) {
                    $mean = array_sum($rets) / count($rets);
                    $var = 0.0;
                    foreach ($rets as $x) {
                        $var += ($x - $mean) * ($x - $mean);
                    }
                    $f['volatility'] = $L->derive('Daily volatility', round(sqrt($var / (count($rets) - 1)) * 100, 2), 'pct_abs', 'Sample standard deviation of daily close-to-close returns', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list[*][4]']);
                }
                $f['days'] = $L->derive('Days of price history', $n, 'count', 'Daily candles returned', [], ['call' => $dc, 'path' => 'data.attributes.ohlcv_list']);
            }
        }
        if ($r['hour']['ok']) {
            $hrows = array_reverse((array) dig($r['hour']['json'], 'data.attributes.ohlcv_list', []));
            foreach ($hrows as $row) {
                $data['hourly'][] = [(int) $row[0], (float) $row[1], (float) $row[2], (float) $row[3], (float) $row[4], (float) $row[5]];
            }
            $data['hourly_call'] = $r['hour']['call'];
        }

        // Holder trend over 30 days.
        if (isset($r['hchart']) && $r['hchart']['ok']) {
            $hcc = $r['hchart']['call'];
            $pts = [];
            foreach ((array) dig($r['hchart']['json'], 'data.attributes.token_holders_list', []) as $row) {
                $ts = strtotime((string) $row[0]);
                if ($ts && is_numeric($row[1])) {
                    $pts[] = [$ts, (float) $row[1]];
                }
            }
            if (count($pts) >= 2) {
                $data['holder_series'] = $pts;
                $data['holder_call'] = $hcc;
                $last = $pts[count($pts) - 1];
                $ref7 = null;
                foreach ($pts as $pt) {
                    if ($pt[0] <= $last[0] - 7 * 86400) {
                        $ref7 = $pt;
                    }
                }
                if ($ref7 && $ref7[1] > 0) {
                    $f['holders_7d'] = $L->derive('Holder count change over 7 days', round(($last[1] / $ref7[1] - 1) * 100, 2), 'pct', 'Latest holder count divided by the count 7 days earlier, minus 1', [], ['call' => $hcc, 'path' => 'data.attributes.token_holders_list']);
                }
                if ($pts[0][1] > 0 && $last[0] - $pts[0][0] >= 20 * 86400) {
                    $f['holders_30d'] = $L->derive('Holder count change over the chart window', round(($last[1] / $pts[0][1] - 1) * 100, 2), 'pct', 'Latest holder count divided by the first count in the 30 day chart, minus 1', [], ['call' => $hcc, 'path' => 'data.attributes.token_holders_list']);
                }
            }
        }

        // Trade forensics: who is actually trading.
        if (isset($r['trades']) && $r['trades']['ok']) {
            $trc = $r['trades']['call'];
            $byWallet = [];
            $buyW = [];
            $sellW = [];
            $total = 0.0;
            $n = 0;
            $oldest = null;
            foreach ((array) dig($r['trades']['json'], 'data', []) as $t) {
                $a = $t['attributes'];
                if (!empty($a['is_anomalous'])) {
                    continue;
                }
                $v = (float) num($a['volume_in_usd']);
                $w = (string) $a['tx_from_address'];
                $byWallet[$w] = (isset($byWallet[$w]) ? $byWallet[$w] : 0) + $v;
                if ($a['kind'] === 'buy') {
                    $buyW[$w] = true;
                } else {
                    $sellW[$w] = true;
                }
                $total += $v;
                $n++;
                $ts = strtotime((string) $a['block_timestamp']);
                $oldest = $oldest === null ? $ts : min($oldest, $ts);
            }
            if ($n >= 20 && $total > 0 && $byWallet) {
                arsort($byWallet);
                $top3 = array_sum(array_slice($byWallet, 0, 3));
                $bothVol = 0.0;
                foreach (array_keys(array_intersect_key($buyW, $sellW)) as $w) {
                    $bothVol += $byWallet[$w];
                }
                $opts = ['call' => $trc, 'path' => 'data[*].attributes'];
                $f['tr_n'] = $L->derive('Trades in the sample', $n, 'count', 'Recent trades across all pools, anomalies excluded', [], $opts);
                $f['tr_wallets'] = $L->derive('Distinct wallets in the trade sample', count($byWallet), 'count', 'Distinct tx_from_address values', [], $opts);
                $f['tr_hours'] = $L->derive('Time span of the trade sample', round((time() - $oldest) / 3600, 2), 'hours', 'Now minus the oldest block_timestamp in the sample', [], $opts);
                $f['tr_top3'] = $L->derive('Volume share of the 3 most active wallets', round(100 * $top3 / $total, 1), 'pct_abs', 'Volume of the 3 wallets with the most volume, divided by all volume in the sample', [], $opts);
                $f['tr_round'] = $L->derive('Volume share of wallets that both bought and sold', round(100 * $bothVol / $total, 1), 'pct_abs', 'Volume of wallets with at least one buy and one sell, divided by all volume in the sample', [], $opts);
                $f['tr_per_wallet'] = $L->derive('Trades per wallet', round($n / count($byWallet), 2), 'ratio', 'Trades divided by distinct wallets', [$f['tr_n'], $f['tr_wallets']]);
            }
        }

        // Copycats: other Solana tokens using the same ticker.
        $sym = trim(str_replace('$', '', (string) $subject['symbol']));
        if (empty($opt['light']) && $sym !== '' && strlen($sym) <= 20 && !in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true)) {
            $s = $ctx->begin('copycat', 'Looking for other Solana tokens that use the ticker ' . strtoupper($sym));
            $cp = $ctx->cg->get(CoinGecko::sSearchPools($sym));
            $others = [];
            if ($cp['ok']) {
                $meta = [];
                foreach ((array) dig($cp['json'], 'included', []) as $inc) {
                    if (isset($inc['type']) && $inc['type'] === 'token') {
                        $meta[$inc['id']] = $inc['attributes'];
                    }
                }
                foreach ((array) dig($cp['json'], 'data', []) as $p) {
                    $liq = (float) num(dig($p, 'attributes.reserve_in_usd'));
                    foreach (['base_token', 'quote_token'] as $side) {
                        $tid = (string) dig($p, 'relationships.' . $side . '.data.id');
                        if (strpos($tid, 'solana_') !== 0 || substr($tid, 7) === $mint) {
                            continue;
                        }
                        $m = isset($meta[$tid]) ? $meta[$tid] : [];
                        $osym = strtolower(trim(str_replace('$', '', (string) (isset($m['symbol']) ? $m['symbol'] : ''))));
                        if ($osym !== strtolower($sym)) {
                            continue;
                        }
                        $om = substr($tid, 7);
                        if (!isset($others[$om])) {
                            $others[$om] = ['mint' => $om, 'symbol' => $m['symbol'], 'name' => isset($m['name']) ? $m['name'] : '', 'coin_id' => isset($m['coingecko_coin_id']) ? $m['coingecko_coin_id'] : null, 'image' => isset($m['image_url']) && strpos((string) $m['image_url'], 'missing') === false ? $m['image_url'] : null, 'liq' => 0.0];
                        }
                        $others[$om]['liq'] += $liq;
                    }
                }
                $others = array_values(array_filter($others, function ($o) {
                    return $o['liq'] >= 1000 || $o['coin_id'];
                }));
                usort($others, function ($a, $b) {
                    return $b['liq'] <=> $a['liq'];
                });
                $cpc = $cp['call'];
                $f['copycats'] = $L->derive('Other Solana tokens using this ticker', count($others), 'count', 'Distinct tokens in the pool search with the same symbol, excluding this mint, with a CoinGecko listing or at least 1,000 USD of liquidity', [], ['call' => $cpc, 'path' => 'included[*].attributes.symbol']);
                foreach (array_slice($others, 0, 5) as $k => $o) {
                    $others[$k]['e'] = $L->derive('Liquidity of another ' . strtoupper($sym) . ' token (' . short_addr($o['mint']) . ')', round($o['liq'], 2), 'usd_c', 'Sum of reserve_in_usd across its pools in the search results', [], ['call' => $cpc, 'path' => 'data[*].attributes.reserve_in_usd']);
                }
                $data['copycats'] = array_slice($others, 0, 5);
                $data['copycat_call'] = $cpc;
                $ctx->end($s, 'ok', $others ? count($others) . ' other token(s) use the ticker ' . strtoupper($sym) : 'No other token uses this ticker');
            } else {
                $ctx->end($s, 'warn', 'Pool search unavailable: ' . $cp['error']);
            }
        }

        // 2. Solana itself: the mint account.
        $s = $ctx->begin('chain', 'Reading the mint account directly on Solana');
        $rp = $ctx->sol->rpc('getAccountInfo', [$mint, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint account (jsonParsed)', 120);
        $mi = $rp['ok'] ? Solana::analyzeMint(dig($rp, 'result.value')) : null;
        if ($mi && $mi['is_mint']) {
            $rc = $rp['call'];
            $f['rpc_program'] = $L->add($rc, 'Token program', $mi['program'], 'text', 'value.owner');
            $f['rpc_mint'] = $L->add($rc, 'Mint authority (onchain)', $mi['mint_authority'] ?: 'none', 'text', 'value.data.parsed.info.mintAuthority', ['display' => $mi['mint_authority'] ? 'Active, held by ' . short_addr($mi['mint_authority']) : 'Revoked']);
            $f['rpc_freeze'] = $L->add($rc, 'Freeze authority (onchain)', $mi['freeze_authority'] ?: 'none', 'text', 'value.data.parsed.info.freezeAuthority', ['display' => $mi['freeze_authority'] ? 'Active, held by ' . short_addr($mi['freeze_authority']) : 'Revoked']);
            $f['rpc_supply'] = $L->add($rc, 'Supply (onchain)', $mi['supply'], 'amount', 'value.data.parsed.info.supply');
            $f['rpc_ext'] = $L->add($rc, 'Token-2022 extensions', $mi['extensions'] ? implode(', ', $mi['extensions']) : 'none', 'text', 'value.data.parsed.info.extensions');
            foreach ($mi['risks'] as $k => $rk) {
                if (isset($rk['bps'])) {
                    $mi['risks'][$k]['e'] = $L->add($rc, 'Transfer fee', $rk['bps'], 'bps', 'value.data.parsed.info.extensions[transferFeeConfig].newerTransferFee.transferFeeBasisPoints');
                }
            }
            $ctx->end($s, 'ok', $mi['program'] . '. Mint authority ' . ($mi['mint_authority'] ? 'active' : 'revoked') . ', freeze authority ' . ($mi['freeze_authority'] ? 'active' : 'revoked') . '.');
        } else {
            $ctx->end($s, 'warn', 'Solana RPC did not return a mint account. CoinGecko flags are used instead.');
        }

        if (!empty($data['dev_address'])) {
            $db = $ctx->sol->rpc('getBalance', [$data['dev_address'], ['commitment' => 'confirmed']], 'Developer wallet SOL balance', 300);
            if ($db['ok']) {
                $f['dev_sol'] = $L->add($db['call'], 'Developer wallet SOL balance', round((float) dig($db['result'], 'value', 0) / 1e9, 4), 'sol', 'value');
            }
        }

        // Launch forensics for young tokens: deployer, bundles, snipers.
        $ageH = isset($f['pool_age']) ? $L->v($f['pool_age']) : null;
        if (empty($opt['light']) && $ageH !== null && $ageH < Launch::MAX_AGE_H) {
            $la = Launch::collect($ctx, $mint, ['supply' => $mi && $mi['is_mint'] ? $mi['supply'] : num(dig($ta, 'normalized_total_supply')), 'symbol' => $subject['symbol'], 'program_id' => $mi && $mi['is_mint'] && $mi['program'] === 'Token-2022' ? Solana::TOKEN_2022 : Solana::TOKEN, 'decimals' => $dec], isset($opt['launch_pages']) ? (int) $opt['launch_pages'] : 4);
            if ($la['ok']) {
                $f = array_merge($f, $la['f']);
                $data['launch'] = $la['data'];
            } else {
                $data['launch_skip'] = $la['reason'];
            }
        }

        // 3. Jupiter: what a real trade would do.
        $quote = null;
        if ($mint !== Solana::WSOL && $L->has(isset($f['sol_price']) ? $f['sol_price'] : null)) {
            $s = $ctx->begin('quote', 'Pricing a 1 SOL buy and the sell-back on Jupiter');
            $q = $ctx->jup->quotes(['buy' => ['in' => Solana::WSOL, 'out' => $mint, 'amount' => '1000000000', 'label' => 'Jupiter quote: buy with 1 SOL']]);
            $buy = $q['buy'];
            $quote = ['buy_ok' => $buy['ok'], 'sell_ok' => false, 'route' => [], 'buy_busy' => !empty($buy['busy']), 'sell_busy' => false];
            if ($buy['ok']) {
                $bc = $buy['call'];
                $out = (float) $buy['json']['outAmount'] / pow(10, $dec);
                $f['q_in'] = $L->add($bc, 'Quote size', 1, 'sol', 'inAmount');
                $f['q_out'] = $L->add($bc, 'Tokens received for 1 SOL', $out, 'amount', 'outAmount');
                $f['q_impact'] = $L->add($bc, 'Price impact of the buy', round((float) num($buy['json']['priceImpactPct']) * 100, 4), 'pct_abs', 'priceImpactPct');
                foreach ((array) dig($buy['json'], 'routePlan', []) as $leg) {
                    $quote['route'][] = (string) dig($leg, 'swapInfo.label');
                }
                if ($out > 0 && $L->has($f['price'])) {
                    $implied = $L->v($f['sol_price']) / $out;
                    $f['q_price'] = $L->derive('Price implied by the Jupiter buy', $implied, 'usd', 'SOL price divided by tokens received for 1 SOL', [$f['sol_price'], $f['q_out']]);
                    $f['q_gap'] = $L->derive('Jupiter fill versus CoinGecko price', round(($implied / $L->v($f['price']) - 1) * 100, 2), 'pct', 'Implied price divided by the CoinGecko price, minus 1', [$f['q_price'], $f['price']]);
                }
                $q2 = $ctx->jup->quotes(['sell' => ['in' => $mint, 'out' => Solana::WSOL, 'amount' => (string) $buy['json']['outAmount'], 'label' => 'Jupiter quote: sell the same amount back']]);
                $sell = $q2['sell'];
                $quote['sell_busy'] = !empty($sell['busy']);
                if ($sell['ok']) {
                    $back = (float) $sell['json']['outAmount'] / 1e9;
                    $quote['sell_ok'] = true;
                    $f['q_back'] = $L->add($sell['call'], 'SOL returned by selling back', round($back, 6), 'sol', 'outAmount');
                    $f['q_round'] = $L->derive('Round-trip cost', round((1 - $back) * 100, 2), 'pct_abs', '1 SOL minus the SOL returned, as a percent of 1 SOL', [$f['q_in'], $f['q_back']]);
                }
                $ctx->end($s, 'ok', 'Route: ' . implode(' > ', array_slice($quote['route'], 0, 3)) . ($quote['sell_ok'] ? '. Sell-back route found.' : '. No sell-back route.'));
            } else {
                $ctx->end($s, 'warn', (!empty($buy['busy']) ? '' : 'Jupiter returned no buy route: ') . $buy['error']);
            }
            if (empty($opt['light']) && $L->has($f['price']) && $L->v($f['price']) > 0) {
                $ex = self::exitCurve($ctx, $mint, $dec, $L->v($f['price']), $f['price'], $f['sol_price']);
                $f = array_merge($f, $ex['f']);
                if ($ex['rows']) {
                    $data['exit_curve'] = $ex['rows'];
                }
            }
        }
        $data['quote'] = $quote;

        // 3b. A real holder's sale, simulated on Solana (full checks only; nothing is signed or sent).
        if (empty($opt['light']) && !in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true) && $L->has($f['price']) && $L->v($f['price']) > 0 && !empty($data['holders'])) {
            try {
                // Recent buyers first: a honeypot can let its insiders (often the top holders) sell and block everyone else.
                $buyers = [];
                if (isset($r['trades']) && $r['trades']['ok']) {
                    foreach ((array) dig($r['trades']['json'], 'data', []) as $t) {
                        $ta = isset($t['attributes']) ? $t['attributes'] : [];
                        $w = isset($ta['tx_from_address']) ? (string) $ta['tx_from_address'] : '';
                        if (isset($ta['kind']) && $ta['kind'] === 'buy' && empty($ta['is_anomalous']) && is_sol_address($w) && !in_array($w, $buyers, true)) {
                            $buyers[] = $w;
                        }
                        if (count($buyers) >= 6) {
                            break;
                        }
                    }
                }
                $st = self::sellTest($ctx, $mint, $dec, $data['holders'], $f['price'], $buyers);
            } catch (\Throwable $e) {
                $st = ['f' => [], 'data' => ['status' => 'unknown', 'code' => 'error', 'note' => '']];
                error_log('sell test: ' . $e->getMessage());
            }
            $f = array_merge($f, $st['f']);
            $data['sell_test'] = $st['data'];
        }

        // 4. CoinGecko coin profile, insights and peers when the token is listed.
        if ($coinId) {
            $s = $ctx->begin('profile', 'Loading the CoinGecko coin profile, insights and sector peers');
            $r2 = $ctx->cg->batch([
                'coin' => CoinGecko::sCoin($coinId),
                'insights' => CoinGecko::sInsights($coinId, 5),
                'cats' => CoinGecko::sCategoriesList(),
            ]);
            if ($r2['coin']['ok']) {
                $cj = $r2['coin']['json'];
                $cc = $r2['coin']['call'];
                $f['rank'] = $L->add($cc, 'Market cap rank', num(dig($cj, 'market_cap_rank')), 'count', 'market_cap_rank', ['display' => '#' . (int) dig($cj, 'market_cap_rank')]);
                $f['chg24'] = $L->add($cc, '24h price change', num(dig($cj, 'market_data.price_change_percentage_24h')), 'pct', 'market_data.price_change_percentage_24h');
                $f['chg7d'] = $L->add($cc, '7d price change', num(dig($cj, 'market_data.price_change_percentage_7d')), 'pct', 'market_data.price_change_percentage_7d');
                $f['chg30d'] = $L->add($cc, '30d price change', num(dig($cj, 'market_data.price_change_percentage_30d')), 'pct', 'market_data.price_change_percentage_30d');
                $f['chg1y'] = $L->add($cc, '1y price change', num(dig($cj, 'market_data.price_change_percentage_1y')), 'pct', 'market_data.price_change_percentage_1y');
                $f['ath'] = $L->add($cc, 'All-time high', num(dig($cj, 'market_data.ath.usd')), 'usd', 'market_data.ath.usd');
                $f['ath_chg'] = $L->add($cc, 'Distance from the all-time high', num(dig($cj, 'market_data.ath_change_percentage.usd')), 'pct', 'market_data.ath_change_percentage.usd');
                $athAt = dig($cj, 'market_data.ath_date.usd');
                if ($athAt) {
                    $f['ath_at'] = $L->add($cc, 'Date of the all-time high', strtotime($athAt), 'time', 'market_data.ath_date.usd', ['display' => gmdate('M j, Y', strtotime($athAt))]);
                }
                $f['watchers'] = $L->add($cc, 'CoinGecko users watching it', num(dig($cj, 'watchlist_portfolio_users')), 'count', 'watchlist_portfolio_users');
                $f['sentiment'] = $L->add($cc, 'Sentiment votes up on CoinGecko', num(dig($cj, 'sentiment_votes_up_percentage')), 'pct_abs', 'sentiment_votes_up_percentage');
                $f['cg_mcap'] = $L->add($cc, 'Market cap (all venues)', num(dig($cj, 'market_data.market_cap.usd')), 'usd_c', 'market_data.market_cap.usd');
                $f['cg_vol'] = $L->add($cc, '24h volume (all venues)', num(dig($cj, 'market_data.total_volume.usd')), 'usd_c', 'market_data.total_volume.usd');
                $cats = (array) dig($cj, 'categories', []);
                if ($cats) {
                    $data['categories'] = array_values(array_unique(array_merge($cats, $data['categories'])));
                }
                if (empty($data['description'])) {
                    $data['description'] = self::firstSentence(strip_tags((string) dig($cj, 'description.en', '')));
                }
                $home = array_values(array_filter((array) dig($cj, 'links.homepage', [])));
                if ($home && empty($data['socials']['website'])) {
                    $data['socials']['website'] = $home[0];
                }
                $subject['coin_name'] = dig($cj, 'name');
            }
            if ($r2['insights']['ok']) {
                foreach (array_slice((array) $r2['insights']['json'], 0, 3) as $i => $in) {
                    $ts = isset($in['posted_at']) ? strtotime($in['posted_at']) : null;
                    $data['insights'][] = [
                        'title' => $in['title'],
                        'description' => isset($in['description']) ? $in['description'] : '',
                        'posted_at' => $ts,
                        'e' => $L->add($r2['insights']['call'], 'CoinGecko insight', $in['title'], 'text', $i . '.title', ['display' => $in['title']]),
                    ];
                }
            }
            // Peer group: the most specific category CoinGecko gives the coin.
            $catId = null;
            $catName = null;
            if ($r2['cats']['ok'] && !empty($cats)) {
                $map = [];
                foreach ((array) $r2['cats']['json'] as $c) {
                    $map[strtolower($c['name'])] = $c['category_id'];
                }
                $generic = ['solana ecosystem', 'smart contract platform', 'layer 1 (l1)', 'binance hodlers', 'coinbase 50 index'];
                $ordered = [];
                foreach ($cats as $c) {
                    if (stripos($c, 'solana') !== false && !in_array(strtolower($c), $generic, true)) {
                        $ordered[] = $c;
                    }
                }
                foreach ($cats as $c) {
                    if (!in_array($c, $ordered, true) && !in_array(strtolower($c), $generic, true) && stripos($c, 'portfolio') === false && stripos($c, 'holdings') === false) {
                        $ordered[] = $c;
                    }
                }
                foreach ($ordered as $c) {
                    if (isset($map[strtolower($c)])) {
                        $catId = $map[strtolower($c)];
                        $catName = $c;
                        break;
                    }
                }
            }
            if ($catId) {
                $pm = $ctx->cg->get(CoinGecko::sMarkets($catId, 10));
                if ($pm['ok'] && is_array($pm['json'])) {
                    $mc = $pm['call'];
                    $sevens = [];
                    $pos = null;
                    foreach ($pm['json'] as $i => $p) {
                        $p7 = num(isset($p['price_change_percentage_7d_in_currency']) ? $p['price_change_percentage_7d_in_currency'] : null);
                        $data['peers'][] = [
                            'id' => $p['id'],
                            'name' => $p['name'],
                            'symbol' => strtoupper($p['symbol']),
                            'image' => $p['image'],
                            'mcap' => num($p['market_cap']),
                            'chg24' => num($p['price_change_percentage_24h']),
                            'chg7d' => $p7,
                            'self' => $p['id'] === $coinId,
                        ];
                        if ($p7 !== null && $p['id'] !== $coinId) {
                            $sevens[] = $p7;
                        }
                        if ($p['id'] === $coinId) {
                            $pos = $i + 1;
                            $f['peer_self_7d'] = $L->add($mc, '7d change of the token in its peer list', $p7, 'pct', $i . '.price_change_percentage_7d_in_currency');
                        }
                    }
                    $data['peers_call'] = $mc;
                    $data['peer_category'] = $catName;
                    $f['peer_n'] = $L->derive('Peers compared', count($pm['json']), 'count', 'Largest coins by market cap in the category', [], ['call' => $mc, 'path' => '[*]']);
                    if ($pos) {
                        $f['peer_pos'] = $L->derive('Market cap position among peers', $pos, 'count', 'Position in the category list ordered by market cap', [], ['call' => $mc, 'path' => '[*].market_cap', 'display' => '#' . $pos]);
                    }
                    if (count($sevens) >= 3) {
                        sort($sevens);
                        $mid = (int) floor(count($sevens) / 2);
                        $median = count($sevens) % 2 ? $sevens[$mid] : ($sevens[$mid - 1] + $sevens[$mid]) / 2;
                        $f['peer_median7d'] = $L->derive('Peer median 7d change', round($median, 2), 'pct', 'Median 7d change of the other coins in the category list', [], ['call' => $mc, 'path' => '[*].price_change_percentage_7d_in_currency']);
                    }
                }
            }
            $ctx->end($s, 'ok', ($catName ? 'Peer group: ' . $catName . '. ' : '') . count($data['insights']) . ' recent CoinGecko insights.');
        }
        if (!isset($f['chg24']) || !$L->has($f['chg24'])) {
            $f['chg24'] = isset($f['pool_chg24']) ? $f['pool_chg24'] : null;
        }
        if (!isset($f['chg7d']) || !$L->has($f['chg7d'])) {
            $f['chg7d'] = isset($f['calc7d']) ? $f['calc7d'] : null;
        }

        $s = $ctx->begin('score', 'Scoring the token against the rule set');
        $checks = self::checks($L, $f, $mi, $data, $quote);
        $risk = Risk::score($checks, $L);
        $ctx->end($s, 'ok', $risk['level'] . ' risk, score ' . $risk['score'] . '/100. ' . $risk['fails'] . ' failed, ' . $risk['warns'] . ' caution.');

        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => $risk, 'mint_info' => $mi];
    }

    private static function firstSentence(string $s): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(.{20,260}?[.!?])(\s|$)/u', $s, $m)) {
            return $m[1];
        }
        return rtrim(preg_replace('/\s+\S*$/u', '', mb_substr($s, 0, 220)), ' ,;:') . '...';
    }

    private static function g(array $f, string $k)
    {
        return isset($f[$k]) ? $f[$k] : null;
    }

    // The verdict on the pool lock: pass (locked or burned), info (older or listed token, so it matters less),
    // warn or fail (young unlisted token), curve (still on a launchpad bonding curve) or unknown (no lock reported).
    public static function lockVerdict($pct, bool $young, bool $onCurve): string
    {
        // On a launchpad curve the money sits with the launchpad's program, whatever the pool reports.
        if ($onCurve) {
            return 'curve';
        }
        if ($pct === null) {
            return 'unknown';
        }
        if ((float) $pct >= self::LOCK_OK) {
            return 'pass';
        }
        if (!$young) {
            return 'info';
        }
        return (float) $pct < self::LOCK_LOW ? 'fail' : 'warn';
    }

    // The verdict on a simulated sale: [status, code, note]. Only an error the token itself raises (a frozen
    // account, a transfer that is turned off, a transfer hook or a pause) fails; a fee or slippage stop says nothing
    // about the token, and any other error needs caution.
    public static function sellTestVerdict($err, array $logs): array
    {
        if ($err === null) {
            return ['pass', 'ok', ''];
        }
        $e = is_string($err) ? $err : (string) json_encode($err);
        $text = $e . ' ' . implode(' ', $logs);
        $note = '';
        foreach (array_reverse($logs) as $ln) {
            if (preg_match('/\b(?:Error|error):\s*(.{3,90})$/', (string) $ln, $m)) {
                $note = trim($m[1]);
                break;
            }
        }
        if ($note === '') {
            $note = mb_substr(trim(preg_replace('/[^A-Za-z0-9 :,_]+/', ' ', $e)), 0, 90);
        }
        if (preg_match('/InsufficientFundsForFee|InsufficientFundsForRent|AccountNotFound|InvalidAccountForFee|insufficient lamports/i', $text)) {
            return ['unknown', 'fee', $note];
        }
        if (preg_match('/SlippageToleranceExceeded|exceeds desired slippage|custom program error: 0x1771\b|"Custom":6001\b/i', $text)) {
            return ['unknown', 'slippage', $note];
        }
        if (preg_match('/account is frozen|AccountFrozen|non-?transferable|transfer is disabled|transfers? (?:are |is )?paused|TransferHook|transfer hook|Program (?:TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA|TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb) failed: custom program error: 0x11\b/i', $text)) {
            return ['fail', 'token', $note];
        }
        return ['warn', 'other', $note];
    }

    // A small sale from a real holder's wallet, built by Jupiter and simulated on Solana with no signature. The
    // test wallet is the first top holder with no CoinGecko label (not a pool or an exchange), owned by the system
    // program (an ordinary wallet), with SOL for the fee and tokens in an account that is not frozen.
    private static function sellTest(Ctx $ctx, string $mint, int $dec, array $holders, $ePrice, array $buyers = []): array
    {
        $L = $ctx->L;
        $f = [];
        $out = ['status' => 'unknown', 'code' => 'no_wallet', 'note' => '', 'wallet' => null, 'wallet_kind' => null];
        // Candidates: recent buyers first (ordinary people who bought lately), then unlabeled top holders.
        $cands = [];
        $kinds = [];
        foreach (array_slice($buyers, 0, 6) as $b) {
            if (is_sol_address((string) $b) && !in_array((string) $b, $cands, true)) {
                $cands[] = (string) $b;
                $kinds[] = 'buyer';
            }
        }
        foreach (array_slice($holders, 0, 10) as $h) {
            if (count($cands) >= 10) {
                break;
            }
            if (!empty($h['address']) && is_sol_address((string) $h['address']) && trim((string) $h['label']) === '' && !in_array((string) $h['address'], $cands, true)) {
                $cands[] = (string) $h['address'];
                $kinds[] = 'holder';
            }
        }
        if (!$cands) {
            return ['f' => $f, 'data' => $out];
        }
        $s = $ctx->begin('selltest', 'Simulating a small sale from a real holder\'s wallet on Solana (nothing is signed or sent)');
        $acc = $ctx->sol->rpc('getMultipleAccounts', [$cands, ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0], 'commitment' => 'confirmed']], 'Recent buyers and top holders: owner program and SOL balance');
        if (!$acc['ok']) {
            $out['code'] = 'rpc';
            $ctx->end($s, 'warn', 'Solana did not return the holders\' accounts');
            return ['f' => $f, 'data' => $out];
        }
        $wallets = [];
        foreach ((array) dig($acc['result'], 'value', []) as $i => $a) {
            if (is_array($a) && (string) (isset($a['owner']) ? $a['owner'] : '') === self::SYSTEM_PROGRAM && empty($a['executable']) && (int) (isset($a['lamports']) ? $a['lamports'] : 0) >= self::SELL_TEST_MIN_SOL * 1e9) {
                $wallets[] = ['i' => $i, 'address' => $cands[$i], 'lamports' => (int) $a['lamports'], 'kind' => $kinds[$i]];
            }
        }
        $pick = null;
        foreach (array_slice($wallets, 0, 4) as $w) {
            $ta = $ctx->sol->rpc('getTokenAccountsByOwner', [$w['address'], ['mint' => $mint], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Test wallet ' . short_addr($w['address']) . ': its token account');
            if (!$ta['ok']) {
                continue;
            }
            $best = null;
            foreach ((array) dig($ta['result'], 'value', []) as $j => $x) {
                $amt = (string) dig($x, 'account.data.parsed.info.tokenAmount.amount', '0');
                if ((string) dig($x, 'account.data.parsed.info.state') === 'frozen' || !preg_match('/^[1-9]\d*$/', $amt)) {
                    continue;
                }
                if ($best === null || strlen($amt) > strlen($best['amount']) || (strlen($amt) === strlen($best['amount']) && strcmp($amt, $best['amount']) > 0)) {
                    $best = ['j' => $j, 'amount' => $amt];
                }
            }
            if ($best) {
                $pick = $w + ['ta' => $ta['call'], 'j' => $best['j'], 'balance' => $best['amount']];
                break;
            }
        }
        if (!$pick) {
            $ctx->end($s, 'warn', 'No recent buyer or top holder is an ordinary wallet with SOL for the fee and tokens it can move');
            return ['f' => $f, 'data' => $out];
        }
        $out['wallet'] = $pick['address'];
        $out['wallet_kind'] = $pick['kind'];
        $raw = min(floor(self::SELL_TEST_USD / (float) $L->v($ePrice) * pow(10, $dec)), floor((float) $pick['balance'] / 2));
        if ($raw < 1) {
            $out['code'] = 'tiny';
            $ctx->end($s, 'warn', 'The test wallet holds too little to sell');
            return ['f' => $f, 'data' => $out];
        }
        $f['st_sol_before'] = $L->add($acc['call'], 'SOL in the test wallet before the sale', round($pick['lamports'] / 1e9, 6), 'sol', 'value[' . $pick['i'] . '].lamports');
        $f['st_amount'] = $L->derive('Tokens in the simulated sale', round($raw / pow(10, $dec), 6), 'amount', 'The smaller of 20 USD at the CoinGecko price and half of the test wallet\'s balance', [$ePrice], ['call' => $pick['ta'], 'path' => 'value[' . $pick['j'] . '].account.data.parsed.info.tokenAmount.amount']);
        $q = $ctx->jup->quotes(['st' => ['in' => $mint, 'out' => Solana::WSOL, 'amount' => number_format($raw, 0, '.', ''), 'slippage' => 300, 'label' => 'Jupiter quote: a small sale from a real holder']]);
        $q = $q['st'];
        if (!$q['ok']) {
            $out['code'] = !empty($q['busy']) ? 'busy' : 'no_route';
            $ctx->end($s, 'warn', 'Jupiter found no route for the test sale');
            return ['f' => $f, 'data' => $out];
        }
        $f['st_quote'] = $L->add($q['call'], 'SOL the simulated sale should return', round((float) $q['json']['outAmount'] / 1e9, 9), 'sol', 'outAmount');
        $b = Jupiter::swapTx($q['json'], $pick['address']);
        if (!$b['ok']) {
            $out['code'] = 'no_build';
            $out['note'] = (string) $b['error'];
            $ctx->end($s, 'warn', 'Jupiter could not build the test sale: ' . $b['error']);
            return ['f' => $f, 'data' => $out];
        }
        $sim = $ctx->sol->rpc('simulateTransaction', [$b['tx'], ['encoding' => 'base64', 'sigVerify' => false, 'replaceRecentBlockhash' => true, 'commitment' => 'confirmed', 'accounts' => ['encoding' => 'base64', 'addresses' => [$pick['address']]]]], 'Simulated sale from the test wallet (not signed, not sent)');
        if (!$sim['ok']) {
            $out['code'] = 'rpc';
            $out['note'] = (string) $sim['error'];
            $ctx->end($s, 'warn', 'Solana did not simulate the sale: ' . $sim['error']);
            return ['f' => $f, 'data' => $out];
        }
        $v = (array) dig($sim['result'], 'value', []);
        $err = isset($v['err']) ? $v['err'] : null;
        $verdict = self::sellTestVerdict($err, (array) (isset($v['logs']) ? $v['logs'] : []));
        $out['status'] = $verdict[0];
        $out['code'] = $verdict[1];
        $out['note'] = $verdict[2];
        $f['st_result'] = $L->add($sim['call'], 'Result of the simulated sale', $err === null ? 'ok' : 'error', 'text', 'value.err', ['display' => $err === null ? 'It went through' : 'It failed']);
        $after = dig($v, 'accounts.0.lamports');
        if ($err === null && $after !== null) {
            $f['st_sol_change'] = $L->derive('SOL change of the test wallet in the simulation', round(((int) $after - $pick['lamports']) / 1e9, 6), 'sol', 'Lamports after the simulated sale minus lamports before, divided by one billion', [$f['st_sol_before']], ['call' => $sim['call'], 'path' => 'value.accounts[0].lamports']);
        }
        $ctx->end($s, $err === null ? 'ok' : 'warn', $err === null ? 'The sale from ' . short_addr($pick['address']) . ' went through in the simulation. Nothing was sent.' : 'The simulated sale stopped: ' . $verdict[2]);
        return ['f' => $f, 'data' => $out];
    }

    public static function checks(Ledger $L, array $f, $mi, array $data, $quote): array
    {
        $c = [];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };

        // Mint authority: the chain is the source of truth, CoinGecko is the cross-check.
        if ($mi && $mi['is_mint']) {
            $live = (bool) $mi['mint_authority'];
            $agree = $L->has($g('cg_mint')) ? (($L->v($g('cg_mint')) === 'yes') === $live) : null;
            $c[] = Risk::check('mint_authority', 'Printing new tokens', $live ? 'fail' : 'pass',
                $live ? 'Still on. Whoever controls ' . short_addr($mi['mint_authority']) . ' can create new tokens at any time, which makes everyone else\'s tokens worth less.' : 'Switched off (revoked). Nobody can create new tokens.' . ($agree === false ? ' CoinGecko still shows it as on, but the blockchain itself says off, and the blockchain wins.' : ''),
                [$g('rpc_mint'), $g('cg_mint')]);
            $liveF = (bool) $mi['freeze_authority'];
            $c[] = Risk::check('freeze_authority', 'Freezing your tokens', $liveF ? 'fail' : 'pass',
                $liveF ? 'Still on. Whoever controls ' . short_addr($mi['freeze_authority']) . ' can freeze the tokens in any wallet, so holders could be blocked from selling.' : 'Switched off (revoked). Nobody can freeze your tokens.',
                [$g('rpc_freeze'), $g('cg_freeze')]);
            $worst = 'pass';
            $lines = [];
            $ev = [$g('rpc_program'), $g('rpc_ext')];
            foreach ($mi['risks'] as $rk) {
                $worst = $rk['level'] === 'fail' || $worst === 'fail' ? 'fail' : 'warn';
                $lines[] = $rk['text'] . (isset($rk['e']) ? ' Fee: ' . $L->t($rk['e']) . '.' : '');
                if (isset($rk['e'])) {
                    $ev[] = $rk['e'];
                }
            }
            $c[] = Risk::check('token_program', 'Hidden token rules', $worst,
                $lines ? implode(' ', $lines) : ($mi['program'] === 'Token-2022' ? 'It uses the newer Token-2022 standard, with no risky built-in rules (' . ($mi['extensions'] ? implode(', ', $mi['extensions']) : 'none') . ').' : 'A standard Solana token with no extra built-in rules.'),
                $ev);
        } else {
            foreach ([['mint_authority', 'Printing new tokens', 'cg_mint'], ['freeze_authority', 'Freezing your tokens', 'cg_freeze']] as $x) {
                $v = $L->v($g($x[2]));
                $st = $v === 'no' ? 'pass' : ($v === 'yes' ? 'fail' : 'unknown');
                $c[] = Risk::check($x[0], $x[1], $st, $st === 'unknown' ? 'No data from the blockchain or from CoinGecko.' : ($st === 'pass' ? 'Switched off, according to CoinGecko. The blockchain could not be read to confirm it.' : 'Still on, according to CoinGecko.'), [$g($x[2])]);
            }
            $c[] = Risk::check('token_program', 'Hidden token rules', 'unknown', 'The token could not be read on the blockchain.', []);
        }

        $hp = $L->v($g('honeypot'));
        $c[] = Risk::check('honeypot', 'Honeypot test', $hp === 'yes' ? 'fail' : ($hp === 'no' ? 'pass' : 'unknown'),
            $hp === 'yes' ? 'CoinGecko flags it as a honeypot: people who buy it may not be able to sell.' : ($hp === 'no' ? 'CoinGecko does not flag it as a honeypot (a token you can buy but not sell).' : 'CoinGecko has not checked it yet. The selling-it-back test is the practical check.'),
            [$g('honeypot')]);

        if ($quote && ($quote['buy_busy'] || ($quote['buy_ok'] && !$quote['sell_ok'] && $quote['sell_busy']))) {
            // A busy Jupiter is not a property of the token: no verdict either way.
            $c[] = Risk::check('sell_route', 'Selling it back', 'unknown', 'Jupiter was busy and gave no quote this time, so buying and selling it back was not priced. Check again in a minute.', []);
        } elseif ($quote && $quote['buy_ok']) {
            if (!$quote['sell_ok']) {
                $c[] = Risk::check('sell_route', 'Selling it back', 'fail', 'Jupiter found a way to buy it but no way to sell the same amount back. You might not be able to get out.', [$g('q_out')]);
            } else {
                $rt = (float) $L->v($g('q_round'));
                $st = $rt >= 25 ? 'fail' : ($rt >= 8 ? 'warn' : 'pass');
                $c[] = Risk::check('sell_route', 'Selling it back', $st,
                    'Buying with ' . $L->t($g('q_in')) . ' and selling straight back gives you ' . $L->t($g('q_back')) . ', so a quick in and out costs ' . $L->t($g('q_round')) . ($st === 'pass' ? '.' : ', more than the ⟦' . ($st === 'fail' ? '25%' : '8%') . '⟧ limit. Getting out is expensive.'),
                    [$g('q_in'), $g('q_back'), $g('q_round')]);
            }
        } elseif ($quote) {
            $c[] = Risk::check('sell_route', 'Selling it back', 'warn', 'Jupiter found no way to buy it with ⟦1 SOL⟧, so a trade could not be priced.', []);
        } else {
            $c[] = Risk::check('sell_route', 'Selling it back', 'unknown', 'Not tested for this token.', []);
        }

        // Selling works from a real wallet: a small sale built by Jupiter for a real holder, simulated on Solana.
        if (isset($data['sell_test']) && is_array($data['sell_test'])) {
            $stt = $data['sell_test'];
            $who = !empty($stt['wallet']) ? ' (' . short_addr((string) $stt['wallet']) . ')' : '';
            $buyerWallet = isset($stt['wallet_kind']) && $stt['wallet_kind'] === 'buyer';
            $whose = $buyerWallet ? 'a recent buyer\'s wallet' : 'a top holder\'s wallet';
            $weaker = $buyerWallet ? '' : ' A top holder can be an insider that the token lets sell, so a sale by a recent buyer would be a stronger test.';
            $why = isset($stt['note']) && $stt['note'] !== '' ? ' (⟪' . str_replace(['⟪', '⟫'], '', mb_substr((string) $stt['note'], 0, 90)) . '⟫)' : '';
            $ev = [$g('st_amount'), $g('st_quote'), $g('st_result'), $g('st_sol_change')];
            $code = isset($stt['code']) ? $stt['code'] : 'error';
            if ($code === 'ok') {
                $c[] = Risk::check('sell_sim', 'Selling works from a real wallet', 'pass', 'Jupiter built a sale of ' . $L->t($g('st_amount')) . ' tokens from ' . $whose . $who . ' and Solana ran it as a simulation: it went through, for about ' . $L->t($g('st_quote')) . '. Nothing was signed or sent.' . $weaker, $ev);
            } elseif ($code === 'token') {
                $c[] = Risk::check('sell_sim', 'Selling works from a real wallet', 'fail', 'A sale of ' . $L->t($g('st_amount')) . ' tokens from ' . $whose . $who . ' was stopped by the token itself when Solana simulated it' . $why . '. People holding it may not be able to sell.', $ev);
            } elseif ($code === 'other') {
                $c[] = Risk::check('sell_sim', 'Selling works from a real wallet', 'warn', 'A simulated sale of ' . $L->t($g('st_amount')) . ' tokens from ' . $whose . $who . ' stopped with an error that does not clearly come from the token' . $why . '. Try a small sale first.', $ev);
            } else {
                $msg = [
                    'slippage' => 'The price moved while a sale from a real holder\'s wallet was being simulated, so this test says nothing about the token. Check it again later.',
                    'fee' => 'The real holder\'s wallet could not cover the network fee in the simulation, so this test says nothing about the token.',
                    'no_route' => 'Jupiter found no route for a small sale from a real holder\'s wallet, so no sale could be simulated.',
                    'busy' => 'Jupiter was busy and gave no quote for a small sale from a real holder\'s wallet, so no sale was simulated this time.',
                    'no_build' => 'Jupiter could not build a small sale for a real holder\'s wallet' . $why . ', so no sale could be simulated.',
                    'no_wallet' => 'None of the biggest holders is an ordinary wallet with SOL for the fee and tokens it can move, so no sale from a real wallet was simulated.',
                ];
                $c[] = Risk::check('sell_sim', 'Selling works from a real wallet', 'unknown', isset($msg[$code]) ? $msg[$code] : 'A sale from a real wallet could not be simulated this time.', $ev);
            }
        }

        $liq = $L->v($g('liq'));
        if ($liq !== null) {
            $st = $liq < 10000 ? 'fail' : ($liq < 100000 ? 'warn' : 'pass');
            $c[] = Risk::check('liquidity', 'Money in trading pools', $st, 'There is ' . $L->t($g('liq')) . ' in its trading pools' . ($st === 'fail' ? ', under ⟦$10K⟧. Even a small sale moves the price a lot, and selling may be hard.' : ($st === 'warn' ? ', under ⟦$100K⟧. Bigger sales will move the price.' : '.')), [$g('liq')]);
        } else {
            $c[] = Risk::check('liquidity', 'Money in trading pools', 'unknown', 'No figure for the money in its pools was returned.', []);
        }

        // Money in the pool locked or burned: whoever added unlocked pool money can take it out (a rug pull).
        $ageH = $L->v($g('pool_age'));
        $listed = $L->has($g('rank'));
        $young = !$listed && ($ageH === null || $ageH < self::LOCK_YOUNG_DAYS * 24);
        $onCurve = !empty($data['launchpad']) && empty($data['launchpad']['completed']);
        $lp = isset($data['lock_pool']) ? $data['lock_pool'] : null;
        $where = ($lp && (int) $lp['rank'] > 0 ? 'its second largest pool' : 'its main pool') . ($lp && !empty($lp['dex']) ? ' (' . self::dexName((string) $lp['dex']) . ')' : '');
        $lv = self::lockVerdict($L->v($g('lp_locked')), $young, $onCurve);
        $lockEv = [$g('lp_locked'), $listed ? $g('rank') : $g('pool_age')];
        if ($lv === 'pass') {
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'pass', $L->t($g('lp_locked')) . ' of the money in ' . $where . ' is locked or burned, so it cannot be pulled out.', $lockEv);
        } elseif ($lv === 'info') {
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'pass', 'Only ' . $L->t($g('lp_locked')) . ' of the money in ' . $where . ' is locked. That matters less for a token that is ' . ($listed ? 'listed on CoinGecko' : 'more than ⟦' . self::LOCK_YOUNG_DAYS . ' days⟧ old') . ': big pools are usually filled by many traders, not only by the creator.', $lockEv);
        } elseif ($lv === 'warn') {
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'warn', 'Only ' . $L->t($g('lp_locked')) . ' of the money in ' . $where . ' is locked or burned, under ⟦' . self::LOCK_OK . '%⟧. For a young token, whoever added the rest can take it out.', $lockEv);
        } elseif ($lv === 'fail') {
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'fail', 'Only ' . $L->t($g('lp_locked')) . ' of the money in ' . $where . ' is locked or burned, under ⟦' . self::LOCK_LOW . '%⟧. For a young token this is how rug pulls happen: whoever added the money can take almost all of it out.', $lockEv);
        } elseif ($lv === 'curve') {
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'pass', 'It still trades on its launchpad\'s bonding curve' . ($L->has($g('lp_progress')) ? ', ' . $L->t($g('lp_progress')) . ' full' : '') . '. The launchpad\'s program holds that money, so nobody can pull it out.', [$g('lp_progress')]);
        } elseif (!empty($data['pools'])) {
            $dx = !empty($data['lock_dexes']) ? ' (' . implode(', ', array_map([self::class, 'dexName'], $data['lock_dexes'])) . ')' : '';
            $c[] = Risk::check('lp_lock', 'Money in the pool locked', 'unknown', 'CoinGecko does not report whether the money in its main pools' . $dx . ' is locked. Rug pull watch shows who adds or takes money out.', []);
        }

        $imp = $L->v($g('q_impact'));
        $gap = $L->v($g('q_gap'));
        if ($imp !== null) {
            $st = $imp >= 5 ? 'fail' : ($imp >= 1 ? 'warn' : 'pass');
            $c[] = Risk::check('depth', 'Price impact of a buy', $st, 'A ' . $L->t($g('q_in')) . ' buy moves the price by ' . $L->t($g('q_impact')) . ($st !== 'pass' ? ', more than ⟦' . ($st === 'fail' ? '5%' : '1%') . '⟧. Your own trade makes the price worse for you.' : '.'), [$g('q_in'), $g('q_impact')]);
        }
        if ($gap !== null) {
            $a = abs($gap);
            $st = $a >= 10 ? 'fail' : ($a >= 3 ? 'warn' : 'pass');
            $c[] = Risk::check('price_gap', 'Price versus CoinGecko', $st, 'Jupiter would fill you at ' . $L->t($g('q_price')) . ', ' . $L->t($g('q_gap')) . ' away from the CoinGecko price of ' . $L->t($g('price')) . ($st !== 'pass' ? '. A gap above ⟦' . ($st === 'fail' ? '10%' : '3%') . '⟧ suggests a thin or manipulated market.' : '.'), [$g('q_price'), $g('q_gap'), $g('price')]);
        }

        $t10 = $L->v($g('top10'));
        if ($t10 !== null) {
            $st = $t10 > 60 ? 'fail' : ($t10 > 35 ? 'warn' : 'pass');
            $c[] = Risk::check('concentration', 'Big holders', $st, 'The ⟦10⟧ biggest wallets own ' . $L->t($g('top10')) . ' of all tokens' . ($st !== 'pass' ? ', more than ⟦' . ($st === 'fail' ? '60%' : '35%') . '⟧. If they sell, the price can crash' : '') . '. Some big holders are exchanges or trading pools.', [$g('top10'), $g('top1')]);
        } else {
            $c[] = Risk::check('concentration', 'Big holders', 'unknown', 'No breakdown of the holders was returned.', []);
        }

        $dev = $L->v($g('dev_pct'));
        if ($dev !== null) {
            $st = $dev > 20 ? 'fail' : ($dev > 5 ? 'warn' : 'pass');
            $c[] = Risk::check('dev_holding', 'Creator\'s share', $st, 'The wallet that created it holds ' . $L->t($g('dev_pct')) . ' of all tokens' . ($st !== 'pass' ? ', more than ⟦' . ($st === 'fail' ? '20%' : '5%') . '⟧. The creator could sell a lot at once.' : '.'), [$g('dev_pct')]);
        } else {
            $c[] = Risk::check('dev_holding', 'Creator\'s share', 'unknown', 'No figure for the creator\'s wallet was returned.', []);
        }

        $gt = $L->v($g('gt_score'));
        if ($gt !== null) {
            $st = $gt < 30 ? 'fail' : ($gt < 55 ? 'warn' : 'pass');
            $c[] = Risk::check('gt_score', 'GeckoTerminal trust score', $st, 'Score ' . $L->t($g('gt_score')) . ($st !== 'pass' ? ', under ⟦' . ($st === 'fail' ? '30' : '55') . '⟧.' : '.') . ' GeckoTerminal builds it from the token\'s pools, trading, age, project info and holders.', [$g('gt_score')]);
        } else {
            $c[] = Risk::check('gt_score', 'GeckoTerminal trust score', 'unknown', 'No score was returned.', []);
        }

        $age = $L->v($g('pool_age'));
        if ($age !== null) {
            $st = $age < 6 ? 'fail' : ($age < 72 ? 'warn' : 'pass');
            $c[] = Risk::check('pool_age', 'Token age', $st, 'Its oldest trading pool is ' . $L->t($g('pool_age')) . ' old' . ($st !== 'pass' ? ', under ⟦' . ($st === 'fail' ? '6 hours' : '3 days') . '⟧. A token this new has no track record yet.' : '.'), [$g('pool_age')]);
        } else {
            $c[] = Risk::check('pool_age', 'Token age', 'unknown', 'No start time for its pools was returned.', []);
        }

        $vol = $L->v($g('vol24'));
        $to = $L->v($g('turnover'));
        if ($vol !== null) {
            $st = 'pass';
            $why = 'It traded ' . $L->t($g('vol24')) . ' in 24h.';
            if ($vol < 5000) {
                $st = 'warn';
                $why = 'It traded only ' . $L->t($g('vol24')) . ' in 24h, under ⟦$5K⟧. Almost nobody is trading it.';
            } elseif ($to !== null && $to > 25) {
                $st = 'warn';
                $why = 'A day of trading adds up to ' . $L->t($g('turnover')) . ' the money in its pools, more than ⟦25x⟧. That much churn often means bots or fake trading.';
            } elseif ($to !== null) {
                $why = 'It traded ' . $L->t($g('vol24')) . ' in 24h, ' . $L->t($g('turnover')) . ' the money in its pools.';
            }
            $c[] = Risk::check('activity', 'Trading activity', $st, $why, [$g('vol24'), $g('turnover')]);
        }

        $bs = $L->v($g('buy_share'));
        if ($bs !== null) {
            $st = $bs < 35 ? 'warn' : 'pass';
            $c[] = Risk::check('flow', 'Buyers versus sellers', $st, 'Buys were ' . $L->t($g('buy_share')) . ' of trades in its main pool over 24h (' . $L->t($g('buys24')) . ' buys, ' . $L->t($g('sells24')) . ' sells)' . ($st === 'warn' ? ', under ⟦35%⟧: more people are selling than buying.' : '.'), [$g('buy_share'), $g('buys24'), $g('sells24')]);
        }

        $c[] = Risk::check('listing', 'Listed on CoinGecko', $L->has($g('rank')) ? 'pass' : 'warn',
            $L->has($g('rank')) ? 'Listed on CoinGecko at market cap rank ' . $L->t($g('rank')) . '.' : 'Not in CoinGecko\'s main coin list. The data comes from its trading pools only.',
            [$g('rank')]);

        if (isset($f['copycats']) && $L->has($f['copycats'])) {
            $others = isset($data['copycats']) ? $data['copycats'] : [];
            $listedOther = null;
            foreach ($others as $o) {
                if ($o['coin_id'] && !$L->has($g('rank'))) {
                    $listedOther = $o;
                    break;
                }
            }
            $ourLiq = (float) $L->v($g('liq'));
            $bigOther = ($others && isset($others[0]['e']) && $others[0]['liq'] > 10 * max(1.0, $ourLiq)) ? $others[0] : null;
            $n = (int) $L->v($f['copycats']);
            if ($L->has($g('rank'))) {
                $c[] = Risk::check('authenticity', 'Real token or copycat', 'pass', 'This is the token CoinGecko lists under this ticker.' . ($n ? ' ' . $L->t($f['copycats']) . ($n === 1 ? ' other token copies' : ' other tokens copy') . ' the ticker, so check the address before buying.' : ''), [$g('rank'), $f['copycats']]);
            } elseif ($listedOther && isset($listedOther['e'])) {
                $c[] = Risk::check('authenticity', 'Real token or copycat', 'fail', 'This is not the token CoinGecko lists under this ticker. The listed one is ' . short_addr($listedOther['mint']) . ', with ' . $L->t($listedOther['e']) . ' in its pools. This one may be a fake.', [$f['copycats'], $listedOther['e']]);
            } elseif ($bigOther) {
                $c[] = Risk::check('authenticity', 'Real token or copycat', 'fail', 'Another token with the same ticker (' . short_addr($bigOther['mint']) . ') has ' . $L->t($bigOther['e']) . ' in its pools, more than ⟦10x⟧ this one. This one may be a copy.', [$f['copycats'], $bigOther['e'], $g('liq')]);
            } elseif ($n > 0) {
                $c[] = Risk::check('authenticity', 'Real token or copycat', 'warn', $L->t($f['copycats']) . ' other tokens use the same ticker and none is listed on CoinGecko. Check the address with the project before buying.', [$f['copycats']]);
            } else {
                $c[] = Risk::check('authenticity', 'Real token or copycat', 'pass', 'No other Solana token in CoinGecko\'s pool search uses this ticker.', [$f['copycats']]);
            }
        }

        $h7 = $L->v($g('holders_7d'));
        if ($h7 !== null) {
            $st = $h7 < -3 ? 'warn' : 'pass';
            $c[] = Risk::check('holder_trend', 'Holders joining or leaving', $st, 'The number of holders changed ' . $L->t($g('holders_7d')) . ' in 7d' . ($L->has($g('holders_30d')) ? ' and ' . $L->t($g('holders_30d')) . ' over the whole chart' : '') . ($st === 'warn' ? ', falling faster than ⟦3%⟧ a week: people are leaving.' : '.'), [$g('holders_7d'), $g('holders_30d')]);
        }

        $t3 = $L->v($g('tr_top3'));
        if ($t3 !== null) {
            $rt = (float) $L->v($g('tr_round'));
            $deep = (float) $L->v($g('liq')) >= 1000000;
            $bot = $t3 > 50 || $rt > 60;
            $st = $bot && !$deep ? 'warn' : 'pass';
            $c[] = Risk::check('wash', 'Real or fake trading', $st, 'In the last ' . $L->t($g('tr_hours')) . ', the three most active wallets did ' . $L->t($g('tr_top3')) . ' of the trading, and wallets that both bought and sold did ' . $L->t($g('tr_round')) . ', out of ' . $L->t($g('tr_wallets')) . ' wallets.' . ($bot ? ($deep ? ' Bots do most of the trading, which is normal for a big market.' : ' The trading looks run by bots or faked (wash trading): more than ⟦50%⟧ from three wallets, or more than ⟦60%⟧ from wallets trading back and forth.') : ''), [$g('tr_hours'), $g('tr_top3'), $g('tr_round'), $g('tr_wallets')]);
        }

        if (!empty($data['launch'])) {
            foreach (Launch::checks($L, $f, $data['launch']) as $x) {
                $c[] = $x;
            }
        }

        $soc = $L->v($g('socials'));
        if ($soc !== null) {
            $c[] = Risk::check('socials', 'Website and socials', $soc > 0 ? 'pass' : 'warn', $soc > 0 ? 'The project lists ' . $L->t($g('socials')) . ' public link' . ((int) $soc === 1 ? '' : 's') . ' (website or social media).' : 'No website or social media links are listed.', [$g('socials')]);
        }
        return $c;
    }

    // ---- Writer ----

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $t = function ($k) use ($L, $g) {
            return $L->t($g($k));
        };
        $has = function ($k) use ($L, $g) {
            return $L->has($g($k));
        };
        $t2 = function ($id) use ($L) {
            return $L->t($id);
        };
        $S = $T['subject'];
        $sym = self::stripNums(strtoupper($S['symbol']));
        $risk = $T['risk'];
        $re = $risk['e'];

        $failed = [];
        $warned = [];
        foreach ($T['checks'] as $c) {
            if ($c['status'] === 'fail') {
                $failed[] = label_lc($c['label']);
            } elseif ($c['status'] === 'warn') {
                $warned[] = label_lc($c['label']);
            }
        }

        // Summary paragraph.
        $p = [];
        $p[] = self::stripNums($S['name']) . ' (' . $sym . ') rates **' . $risk['level'] . ' risk** with a score of ' . $L->t($re['score']) . '. ' . $L->t($re['known']) . ' of ' . $L->t($re['total']) . ' checks had data.';
        if ($failed) {
            $p[] = $L->t($re['fails']) . (count($failed) === 1 ? ' check failed: ' : ' checks failed: ') . self::listJoin($failed) . '.';
        } else {
            $p[] = 'No check failed.';
        }
        if ($warned) {
            $p[] = $L->t($re['warns']) . (count($warned) === 1 ? ' needs caution: ' : ' need caution: ') . self::listJoin($warned) . '.';
        }
        if ($has('price')) {
            $line = 'It trades at ' . $t('price');
            if ($has('liq')) {
                $line .= ' with ' . $t('liq') . ' of DEX liquidity';
            }
            if ($has('vol24')) {
                $line .= ' and ' . $t('vol24') . ' of 24h volume';
            }
            $p[] = $line . '.';
        }
        $summary = implode(' ', $p);

        $sections = [];

        // Market.
        $m = [];
        if ($has('price')) {
            $chg = [];
            foreach (['chg24' => '24h', 'chg7d' => '7d', 'chg30d' => '30d', 'chg1y' => '1y'] as $k => $w) {
                if ($has($k)) {
                    $chg[] = $w . ' ' . $t($k);
                }
            }
            $m[] = '- Price ' . $t('price') . ($chg ? '. Change: ' . implode(', ', $chg) . '.' : '.');
        }
        $caps = [];
        if ($has('cg_mcap')) {
            $caps[] = 'market cap ' . $t('cg_mcap');
        } elseif ($has('mcap')) {
            $caps[] = 'market cap ' . $t('mcap');
        }
        if ($has('rank')) {
            $caps[] = 'rank ' . $t('rank') . ' on CoinGecko';
        }
        if ($has('fdv')) {
            $caps[] = 'fully diluted value ' . $t('fdv');
        }
        if ($caps) {
            $m[] = '- ' . ucfirst(implode(', ', $caps)) . '.';
        }
        if ($has('vol24') && $has('liq')) {
            $m[] = '- 24h DEX volume ' . $t('vol24') . ' against ' . $t('liq') . ' of liquidity' . ($has('turnover') ? ', a turnover of ' . $t('turnover') : '') . '.';
        }
        if ($has('ath') && $has('ath_chg')) {
            $m[] = '- ' . $t('ath_chg') . ' from its all-time high of ' . $t('ath') . '.';
        }
        if ($has('max_dd') && $has('days')) {
            $m[] = '- Over the last ' . $t('days') . ' days the deepest fall from a peak was ' . $t('max_dd') . ($has('volatility') ? ' and daily volatility ran at ' . $t('volatility') : '') . '.';
        }
        if ($m) {
            $sections[] = ['title' => 'Market', 'md' => implode("\n", $m)];
        }

        // Solana mint.
        $sm = [];
        if ($has('rpc_program')) {
            $sm[] = '- Token program: ' . $t('rpc_program') . '. Extensions: ' . $t('rpc_ext') . '.';
            $sm[] = '- Mint authority: ' . $t('rpc_mint') . ($has('cg_mint') ? '. CoinGecko reports ' . strtolower($L->d($g('cg_mint'))) . ' [' . $g('cg_mint') . ']' : '') . '.';
            $sm[] = '- Freeze authority: ' . $t('rpc_freeze') . ($has('cg_freeze') ? '. CoinGecko reports ' . strtolower($L->d($g('cg_freeze'))) . ' [' . $g('cg_freeze') . ']' : '') . '.';
            if ($has('rpc_supply')) {
                $sm[] = '- Supply on chain: ' . $t('rpc_supply') . ' ' . $sym . '.';
            }
        } elseif ($has('cg_mint')) {
            $sm[] = '- Mint authority ' . strtolower($t('cg_mint')) . ', freeze authority ' . strtolower($t('cg_freeze')) . ' (CoinGecko; the chain could not be read).';
        }
        if ($has('honeypot')) {
            $sm[] = '- Honeypot screen: ' . $t('honeypot') . '.';
        }
        if ($sm) {
            $sections[] = ['title' => 'On Solana', 'md' => implode("\n", $sm)];
        }

        // Holders.
        $h = [];
        if ($has('holders')) {
            $h[] = '- ' . $t('holders') . ' holders.';
        }
        if ($has('top10')) {
            $h[] = '- The top 10 holders own ' . $t('top10') . ' of supply' . ($has('top1') ? '; the largest single wallet holds ' . $t('top1') : '') . '.';
        }
        if ($has('dev_pct')) {
            $h[] = '- The deployer wallet holds ' . $t('dev_pct') . '.';
        }
        if ($has('holders_7d')) {
            $h[] = '- Holder count changed ' . $t('holders_7d') . ' in 7d' . ($has('holders_30d') ? ' and ' . $t('holders_30d') . ' across the chart window' : '') . '.';
        }
        if ($h) {
            $h[] = '- Large holders include exchange wallets and liquidity pools, which are not single owners. Check the labels in the holder table.';
            $sections[] = ['title' => 'Holders', 'md' => implode("\n", $h)];
        }

        // Liquidity and trading.
        $lt = [];
        if ($has('pool_count')) {
            $tp = isset($T['data']['top_pool']) ? $T['data']['top_pool'] : null;
            $lt[] = '- ' . $t('pool_count') . ' pools carry real liquidity.' . ($tp && $has('top_liq') ? ' The deepest is ' . self::stripNums($tp['name']) . ' on ' . self::dexName((string) $tp['dex']) . ' with ' . $t('top_liq') . '.' : '');
        }
        if ($has('pool_age')) {
            $lt[] = '- The oldest active pool is ' . $t('pool_age') . ' old.';
        }
        if ($has('buy_share')) {
            $lt[] = '- In the deepest pool over 24h: ' . $t('buys24') . ' buys and ' . $t('sells24') . ' sells, so buys were ' . $t('buy_share') . ' of trades.';
        }
        if ($has('q_out')) {
            $line = '- Jupiter quote: ' . $t('q_in') . ' buys ' . $t('q_out') . ' ' . $sym . ' with ' . $t('q_impact') . ' price impact';
            if ($has('q_gap')) {
                $line .= ', a fill ' . $t('q_gap') . ' versus the CoinGecko price';
            }
            $lt[] = $line . '.';
            if ($has('q_back')) {
                $lt[] = '- Selling that amount straight back returns ' . $t('q_back') . ', a round-trip cost of ' . $t('q_round') . '.';
            } else {
                $lt[] = '- Jupiter found no route to sell that amount back.';
            }
        }
        if (!empty($T['data']['exit_curve'])) {
            $bits = [];
            foreach ($T['data']['exit_curve'] as $row) {
                $bits[] = $row['ok'] ? 'selling ' . $t2($row['e_size']) . ' fills at ' . $t2($row['e_loss']) : 'no route to sell ' . $t2($row['e_size']);
            }
            $lt[] = '- Exit test on Jupiter, against the CoinGecko price: ' . self::listJoin($bits) . ($has('exit_max') ? '. The largest tested sale under a ⟦3%⟧ loss is ' . $t('exit_max') : '') . '.';
        }
        if ($has('tr_top3')) {
            $lt[] = '- Trade forensics: ' . $t('tr_n') . ' trades from ' . $t('tr_wallets') . ' wallets in the last ' . $t('tr_hours') . '. The three most active wallets made ' . $t('tr_top3') . ' of volume; wallets that both bought and sold made ' . $t('tr_round') . '.';
        }
        if ($lt) {
            $sections[] = ['title' => 'Liquidity and trading', 'md' => implode("\n", $lt)];
        }
        if ($has('copycats')) {
            $cc = (int) $L->v($g('copycats'));
            $line = '- ' . ($cc ? $t('copycats') . ' other Solana tokens use the ticker ' . $sym . '.' : 'No other Solana token in the pool search uses the ticker ' . $sym . '.');
            foreach (array_slice(isset($T['data']['copycats']) ? $T['data']['copycats'] : [], 0, 3) as $o) {
                if (isset($o['e'])) {
                    $line .= ' ' . short_addr($o['mint']) . ($o['coin_id'] ? ' (CoinGecko-listed)' : '') . ' has ' . $t2($o['e']) . '.';
                }
            }
            $sections[] = ['title' => 'Copycat check', 'md' => $line];
        }
        if (!empty($T['data']['launch'])) {
            $sections[] = ['title' => 'First buyers at launch', 'md' => implode("\n", Launch::lines($L, $f, $T['data']['launch']))];
        }
        if (!empty($T['diff']['lines'])) {
            $sections[] = ['title' => 'Changes since the last report', 'md' => implode("\n", $T['diff']['lines'])];
        }

        // Context.
        $cx = [];
        if (!empty($T['data']['peer_category']) && $has('peer_n')) {
            $line = '- Peer group: the ' . $t('peer_n') . ' largest coins in ' . $T['data']['peer_category'] . ' on CoinGecko.';
            if ($has('peer_pos')) {
                $line .= ' ' . $sym . ' sits at ' . $t('peer_pos') . ' by market cap.';
            }
            if ($has('peer_self_7d') && $has('peer_median7d')) {
                $line .= ' Its 7d change of ' . $t('peer_self_7d') . ' compares with a peer median of ' . $t('peer_median7d') . '.';
            }
            $cx[] = $line;
        }
        if ($has('sol_24h')) {
            $cx[] = '- SOL itself moved ' . $t('sol_24h') . ' in 24h at ' . $t('sol_price') . '.';
        }
        foreach ($T['data']['insights'] as $in) {
            if ($in['posted_at'] && $in['posted_at'] > time() - 21 * 86400) {
                $cx[] = '- CoinGecko insight, ' . gmdate('M j', $in['posted_at']) . ': "' . self::stripNums($in['title']) . '" [' . $in['e'] . ']';
            }
        }
        if ($cx) {
            $sections[] = ['title' => 'Context', 'md' => implode("\n", $cx)];
        }

        // What would change the verdict.
        $w = [];
        foreach ($T['checks'] as $c) {
            if ($c['status'] === 'fail' || $c['status'] === 'warn') {
                $w[] = '- **' . $c['label'] . ':** ' . self::watchText($c['key']);
            }
        }
        if ($w) {
            $sections[] = ['title' => 'What would change this verdict', 'md' => implode("\n", array_slice($w, 0, 6))];
        }
        return ['summary' => $summary, 'sections' => $sections];
    }

    // Compare with the previous report on the same mint. Old values are cited from that report.
    public static function diff(Ctx $ctx, array $T)
    {
        $mint = isset($T['subject']['mint']) ? $T['subject']['mint'] : null;
        if (!$mint) {
            return null;
        }
        $prev = \Proofhound\Db::one("SELECT id, created_at FROM runs WHERE kind = 'token' AND mint = ? AND created_at < ? ORDER BY created_at DESC LIMIT 1", [$mint, time() - 300]);
        if (!$prev) {
            return null;
        }
        $rep = \Proofhound\Store::report($prev['id']);
        if (!$rep) {
            return null;
        }
        $L = $ctx->L;
        $old = [];
        foreach ($rep['evidence'] as $e) {
            $old[$e['label']] = $e;
        }
        $now = [];
        foreach ($L->evidence() as $e) {
            $now[$e['label']] = $e;
        }
        $watch = [
            'Risk score' => 'points',
            'Price' => 'pct',
            'DEX liquidity across all pools' => 'pct',
            'Supply held by the top 10 holders' => 'points',
            'Holder count' => 'pct',
            'GeckoTerminal trust score' => 'points',
            'Mint authority (onchain)' => 'text',
            'Freeze authority (onchain)' => 'text',
        ];
        $keep = [];
        foreach ($watch as $label => $mode) {
            if (isset($old[$label], $now[$label])) {
                $keep[$label] = $old[$label];
            }
        }
        if (!$keep) {
            return null;
        }
        $src = $L->addSource('Previous Proofhound report ' . $prev['id'], '/r/' . $prev['id'], ['id' => $prev['id'], 'created_at' => iso_time($prev['created_at']), 'evidence' => array_values($keep)]);
        $lines = ['- Compared with report ' . $prev['id'] . ' from ' . ago($prev['created_at']) . '.'];
        foreach ($keep as $label => $oe) {
            $ne = $now[$label];
            $mode = $watch[$label];
            $then = $L->add($src, 'Previous: ' . $label, $oe['value'], $oe['unit'], 'evidence.' . $oe['id'], ['display' => $oe['display']]);
            $line = '- ' . $label . ': ' . $L->t($then) . ' then, ' . $L->t($ne['id']) . ' now';
            if ($mode === 'pct' && num($oe['value']) && num($ne['value']) !== null) {
                $d = $L->derive('Change in ' . strtolower($label) . ' since the last report', round((num($ne['value']) / num($oe['value']) - 1) * 100, 2), 'pct', 'Current value divided by the previous report\'s value, minus 1', [$ne['id'], $then]);
                $line .= ' (' . $L->t($d) . ')';
            } elseif ($mode === 'points' && num($oe['value']) !== null && num($ne['value']) !== null) {
                $diff = round(num($ne['value']) - num($oe['value']), 2);
                if (abs($diff) >= 0.01) {
                    $d = $L->derive('Change in ' . strtolower($label) . ' since the last report', $diff, 'count', 'Current value minus the previous report\'s value', [$ne['id'], $then], ['display' => ($diff > 0 ? '+' : \Proofhound\Format::MINUS) . rtrim(rtrim(number_format(abs($diff), 2), '0'), '.') . ' points']);
                    $line .= ' (' . $L->t($d) . ')';
                } else {
                    $line .= ' (unchanged)';
                }
            } elseif ($mode === 'text' && (string) $oe['value'] !== (string) $ne['value']) {
                $line .= ' (changed)';
            }
            $lines[] = $line . '.';
        }
        return ['id' => $prev['id'], 'created_at' => (int) $prev['created_at'], 'lines' => $lines];
    }

    // Sells worth $1K, $10K and $100K quoted on Jupiter: how much would an exit lose versus the CoinGecko price.
    public static function exitCurve(Ctx $ctx, string $mint, int $dec, float $price, $ePrice, $eSol): array
    {
        $L = $ctx->L;
        $sizes = [1000, 10000, 100000];
        $specs = [];
        foreach ($sizes as $usd) {
            $raw = number_format(floor($usd / $price * pow(10, $dec)), 0, '.', '');
            if ($raw === '0') {
                continue;
            }
            $specs['s' . $usd] = ['in' => $mint, 'out' => Solana::WSOL, 'amount' => $raw, 'slippage' => 300, 'label' => 'Jupiter quote: sell ' . Format::usd($usd, true) . ' worth'];
        }
        $f = [];
        $rows = [];
        if (!$specs || !$L->has($eSol)) {
            return ['f' => $f, 'rows' => $rows];
        }
        $s = $ctx->begin('quote', 'Testing exits: quoting sales worth $1K, $10K and $100K on Jupiter');
        $q = $ctx->jup->quotes($specs);
        $best = null;
        foreach ($sizes as $usd) {
            if (!isset($q['s' . $usd])) {
                continue;
            }
            $r = $q['s' . $usd];
            $eSize = $L->derive('Exit test size ' . Format::usd($usd, true), $usd, 'usd_c', 'Tokens worth this much at the CoinGecko price, the amount quoted', [$ePrice]);
            if (!$r['ok']) {
                $rows[] = ['usd' => $usd, 'ok' => false, 'e_size' => $eSize, 'error' => $r['error']];
                continue;
            }
            $solOut = (float) $r['json']['outAmount'] / 1e9;
            $eOut = $L->add($r['call'], 'SOL from selling ' . Format::usd($usd, true) . ' worth', round($solOut, 6), 'sol', 'outAmount');
            $loss = round(($solOut * $L->v($eSol) / $usd - 1) * 100, 2);
            $eLoss = $L->derive('Exit loss selling ' . Format::usd($usd, true) . ' worth', $loss, 'pct', 'SOL received times the SOL price, divided by the sale size at the CoinGecko price, minus 1', [$eOut, $eSol, $eSize]);
            $rows[] = ['usd' => $usd, 'ok' => true, 'e_size' => $eSize, 'e_out' => $eOut, 'e_loss' => $eLoss, 'loss' => $loss, 'route' => implode(' > ', array_slice(array_map(function ($l) {
                return (string) dig($l, 'swapInfo.label');
            }, (array) dig($r['json'], 'routePlan', [])), 0, 3))];
            if ($loss > -3) {
                $best = $usd;
            }
        }
        if ($best !== null) {
            $f['exit_max'] = $L->derive('Largest tested sale under a 3% loss', $best, 'usd_c', 'The biggest of the tested sale sizes whose loss versus the CoinGecko price stayed under 3%', []);
        }
        $ctx->end($s, 'ok', count(array_filter($rows, function ($x) {
            return $x['ok'];
        })) . ' of ' . count($rows) . ' exit sizes have a route');
        return ['f' => $f, 'rows' => $rows];
    }

    public static function watchText(string $key): string
    {
        $m = [
            'bundle' => 'the early wallets selling down or spreading out over time; until then a few parties can move the price.',
            'deployer' => 'nothing about the past changes; only a long clean track record for this token can outweigh it.',
            'mint_authority' => 'revoking the mint authority removes the risk of new supply.',
            'freeze_authority' => 'revoking the freeze authority removes the risk of frozen balances.',
            'token_program' => 'these extensions are set by the issuer; watch for the authority to be removed.',
            'honeypot' => 'a successful sell by an independent wallet would contradict the flag.',
            'sell_route' => 'a deeper pool or a new route on Jupiter would lower the round-trip cost.',
            'sell_sim' => 'a later simulated sale from a real wallet that goes through would clear this.',
            'lp_lock' => 'locking or burning the pool\'s money (its LP tokens) removes the risk of it being pulled out.',
            'liquidity' => 'more liquidity added and locked would make exits safer.',
            'depth' => 'deeper pools would cut price impact for normal trade sizes.',
            'price_gap' => 'the gap should close as arbitrage catches up; a persistent gap is a warning.',
            'concentration' => 'watch the top wallets; a transfer from one of them to an exchange often comes before selling.',
            'dev_holding' => 'a deployer wallet selling down or locking tokens changes this.',
            'gt_score' => 'the score rises with more holders, older pools and verified project info.',
            'pool_age' => 'time: most rugs happen in the first days of a pool.',
            'activity' => 'organic volume from many distinct wallets would clear this.',
            'flow' => 'sell pressure easing back toward balance would clear this.',
            'listing' => 'a CoinGecko listing would add aggregated market data and review.',
            'socials' => 'verifiable project links would make the team reachable.',
            'authenticity' => 'check the mint address on the project\'s own site or CoinGecko page before buying.',
            'holder_trend' => 'a return to holder growth would clear this.',
            'wash' => 'more independent wallets trading would clear this.',
        ];
        return isset($m[$key]) ? $m[$key] : 'new data would update this check.';
    }

    public static function dexName(string $id): string
    {
        $map = ['raydium' => 'Raydium', 'raydium-clmm' => 'Raydium CLMM', 'raydium-cp' => 'Raydium CPMM', 'orca' => 'Orca', 'meteora' => 'Meteora', 'meteora-dlmm' => 'Meteora DLMM', 'pumpswap' => 'PumpSwap', 'pump-fun' => 'Pump.fun', 'lifinity-v2' => 'Lifinity', 'phoenix' => 'Phoenix', 'fluxbeam' => 'FluxBeam'];
        return isset($map[$id]) ? $map[$id] : ucwords(str_replace(['-', '_'], ' ', $id));
    }

    public static function listJoin(array $items): string
    {
        $items = array_values($items);
        $n = count($items);
        if ($n <= 1) {
            return $n ? $items[0] : '';
        }
        if ($n === 2) {
            return $items[0] . ' and ' . $items[1];
        }
        return implode(', ', array_slice($items, 0, -1)) . ' and ' . $items[$n - 1];
    }

    // Headlines quoted in prose may contain figures that are not in the ledger as numbers;
    // they are quoted text with their own citation, so mark them as quotes for the Verifier.
    public static function stripNums(string $s): string
    {
        return preg_replace('/(\d[\d,\.]*%?)/', '⟪$1⟫', $s);
    }
}
