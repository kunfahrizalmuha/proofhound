<?php
namespace Proofhound\Skills;

use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Busiest DEXes on Solana. A DEX is a trading app where people swap tokens straight from their
// wallets (Raydium, Orca, Meteora, PumpSwap). CoinGecko lists the DEXes it tracks on Solana and
// ranks Solana pools by 24h volume. This agent reads the busiest pools, groups them by the DEX they
// trade on and measures each DEX's share of the volume in those pools, the money in them and buys
// against sells. It covers the busiest pools, not every pool on Solana. Each run keeps the shares
// in the kv store, so the next run reports which DEX gained or lost ground and whether the lead changed.
class Dexes
{
    const PAGES = 10;     // CoinGecko serves at most ten pages of twenty pools
    const ROWS = 12;      // DEXes in the table
    const POOLS = 15;     // rows in the busiest pools table
    const LIST = 8;       // DEXes described in the memo
    const LEAD = 50.0;    // one DEX above this share (percent) is flagged as concentration
    const TOP3 = 80.0;    // the three busiest above this share (percent) are flagged
    const BUY_LO = 40.0;  // buys below this share of trades (percent) read as selling pressure
    const BUY_HI = 60.0;  // buys above this share of trades (percent) read as buying pressure
    const MOVE = 2.0;     // percentage points of share that count as a real change since the last run
    // A pool with a token CoinGecko does not list is set aside when the money in it is outside these
    // bounds (USD): huge volume on an almost empty pool, or a fortune priced from an unlisted token,
    // is not believable trading. Pools of two listed tokens are always kept, since order books and
    // market-maker pools can report little or no money in the pool and still trade for real.
    const MIN_RES = 10000;
    const MAX_RES = 100000000;
    const ASIDE_WARN = 25.0;  // set-aside volume above this share (percent) of all volume read is flagged
    const KV = 'dexes_seen';

    public static function meta(): array
    {
        return [
            'kind' => 'dexes',
            'label' => 'Busiest DEXes',
            'cmd' => 'dexes',
            'emoji' => "\u{1F3DF}\u{FE0F}",
            'mcp' => 'dex_leaderboard',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(?:busiest dex(?:es|s)?|dex (?:leaderboard|ranking|market share|volume|share)|top dex(?:es|s)?|which dex(?:es)?|biggest dex(?:es|s)?|dex wars)\b/',
            'plan' => 'Plan: read the busiest Solana trading pools on CoinGecko, group them by the DEX they trade on, and measure each DEX\'s share of the trading, the money in its pools and buys against sells.',
            'blurb' => 'Which DEXes (trading apps on Solana such as Raydium, Orca and Meteora) handle the most trading right now, and who gained or lost ground since the last check.',
            'every' => 360,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        return 'Busiest DEXes, ' . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        $s = $ctx->begin('fetch', 'Reading the DEXes CoinGecko tracks on Solana and the busiest Solana pools');
        $specs = ['dexes' => ['path' => '/onchain/networks/solana/dexes', 'ttl' => 86400, 'label' => 'DEXes CoinGecko tracks on Solana', 'docs' => 'dexes-list']];
        for ($p = 1; $p <= self::PAGES; $p++) {
            $specs['p' . $p] = ['path' => '/onchain/networks/solana/pools', 'params' => ['include' => 'base_token,quote_token,dex', 'sort' => 'h24_volume_usd_desc', 'page' => $p], 'ttl' => 300, 'label' => 'Busiest Solana pools by 24h volume, page ' . $p, 'docs' => 'top-pools-network'];
        }
        $r = $ctx->cg->batch($specs);

        $names = [];
        if ($r['dexes']['ok']) {
            foreach ((array) dig($r['dexes']['json'], 'data', []) as $d) {
                if (is_array($d) && !empty($d['id'])) {
                    $names[(string) $d['id']] = (string) dig($d, 'attributes.name', $d['id']);
                }
            }
            if ($names) {
                $f['tracked'] = $L->add($r['dexes']['call'], 'DEXes CoinGecko tracks on Solana', count($names), 'count', 'data[*].id');
            }
        }
        $pools = [];
        $seen = [];
        $tokens = [];
        $pageEv = [];
        $firstCall = null;
        $pagesOk = 0;
        for ($p = 1; $p <= self::PAGES; $p++) {
            $x = $r['p' . $p];
            if (!$x['ok']) {
                continue;
            }
            $list = (array) dig($x['json'], 'data', []);
            foreach ((array) dig($x['json'], 'included', []) as $inc) {
                if (!is_array($inc) || empty($inc['id'])) {
                    continue;
                }
                $type = isset($inc['type']) ? $inc['type'] : '';
                if ($type === 'dex' && !isset($names[$inc['id']])) {
                    $names[(string) $inc['id']] = (string) dig($inc, 'attributes.name', $inc['id']);
                } elseif ($type === 'token') {
                    $img = (string) dig($inc, 'attributes.image_url', '');
                    $tokens[(string) $inc['id']] = [
                        'symbol' => trim((string) dig($inc, 'attributes.symbol', '')),
                        'name' => trim((string) dig($inc, 'attributes.name', '')),
                        'image' => $img !== '' && strpos($img, 'missing') === false ? $img : null,
                        'address' => (string) dig($inc, 'attributes.address', ''),
                        'cg' => (string) dig($inc, 'attributes.coingecko_coin_id', ''),
                    ];
                }
            }
            if (!$list) {
                continue;
            }
            $pagesOk++;
            $firstCall = $firstCall ?: $x['call'];
            $pageEv[] = $L->add($x['call'], 'Pools on page ' . $p . ' of the busiest Solana pools', count($list), 'count', 'data[*]');
            foreach ($list as $i => $pl) {
                if (!is_array($pl)) {
                    continue;
                }
                $a = (array) dig($pl, 'attributes', []);
                $addr = (string) (isset($a['address']) ? $a['address'] : '');
                $vol = num(dig($a, 'volume_usd.h24'));
                // Pages can shift while they are read; a pool counts once.
                if ($vol === null || $addr === '' || isset($seen[$addr])) {
                    continue;
                }
                $seen[$addr] = true;
                $pools[] = [
                    'call' => $x['call'], 'i' => $i, 'address' => $addr,
                    'name' => trim((string) (isset($a['name']) ? $a['name'] : '')),
                    'dex' => (string) dig($pl, 'relationships.dex.data.id', 'unknown'),
                    'base' => (string) dig($pl, 'relationships.base_token.data.id', ''),
                    'quote' => (string) dig($pl, 'relationships.quote_token.data.id', ''),
                    'vol' => (float) $vol, 'res' => num(isset($a['reserve_in_usd']) ? $a['reserve_in_usd'] : null),
                    'buys' => (int) dig($a, 'transactions.h24.buys', 0), 'sells' => (int) dig($a, 'transactions.h24.sells', 0),
                    'chg' => num(dig($a, 'price_change_percentage.h24')),
                ];
            }
        }
        if (!$pools) {
            $ctx->end($s, 'error', 'No pools returned');
            return ['ok' => false, 'error' => 'CoinGecko did not return the busiest Solana pools: ' . ($r['p1']['error'] ?: 'the list was empty') . '.'];
        }
        $ctx->end($s, 'ok', count($pools) . ' pools from ' . $pagesOk . ' of ' . self::PAGES . ' pages' . ($names ? ', ' . count($names) . ' DEX names' : ''));

        // Set aside pools whose numbers are not believable (see MIN_RES and MAX_RES).
        $s = $ctx->begin('analyze', 'Setting aside pools whose volume or money in the pool is not believable');
        $all = $pools;
        $pools = [];
        $aside = [];
        $allVol = 0.0;
        $asideVol = 0.0;
        foreach ($all as $pl) {
            $allVol += $pl['vol'];
            $listed = !empty($tokens[$pl['base']]['cg']) && !empty($tokens[$pl['quote']]['cg']);
            $res = (float) $pl['res'];
            if (!$listed && ($res < self::MIN_RES || $res > self::MAX_RES)) {
                $pl['why'] = $res < self::MIN_RES ? 'Almost no money in the pool' : 'Money in the pool priced from an unlisted token';
                $aside[] = $pl;
                $asideVol += $pl['vol'];
                continue;
            }
            $pools[] = $pl;
        }
        $f['read'] = $L->derive('Pools read', count($all), 'count', 'Pools on the pages of CoinGecko\'s busiest Solana pools that answered, each counted once', $pageEv);
        $f['all_vol'] = $L->derive('24h volume in all pools read', round($allVol, 2), 'usd_c', 'Sum of volume_usd.h24 over every pool read', $pageEv);
        if ($aside) {
            $f['aside_n'] = $L->derive('Pools set aside', count($aside), 'count', 'Pools read with a token CoinGecko does not list and reserve_in_usd under 10,000 or over 100,000,000 USD', $pageEv);
            $f['aside_vol'] = $L->derive('24h volume in the pools set aside', round($asideVol, 2), 'usd_c', 'Sum of volume_usd.h24 over the pools set aside', $pageEv);
            $f['aside_share'] = $L->derive('Share of the 24h volume read that was set aside', round($asideVol / max($allVol, 1e-9) * 100, 2), 'pct_abs', 'Volume set aside divided by the volume of all pools read', [$f['aside_vol'], $f['all_vol']]);
        }
        $ctx->end($s, $pools ? 'ok' : 'error', count($aside) . ' set aside, ' . count($pools) . ' counted');
        if (!$pools) {
            return ['ok' => false, 'error' => 'Every one of the busiest Solana pools had numbers that are not believable, so no board was made.'];
        }

        // Group by DEX.
        $s = $ctx->begin('analyze', 'Grouping the pools by DEX and measuring each share');
        $by = [];
        $total = 0.0;
        $buys = 0;
        $sells = 0;
        foreach ($pools as $k => $pl) {
            $d = $pl['dex'];
            if (!isset($by[$d])) {
                $by[$d] = ['id' => $d, 'name' => isset($names[$d]) ? $names[$d] : ucwords(str_replace('-', ' ', $d)), 'vol' => 0.0, 'res' => 0.0, 'n' => 0, 'buys' => 0, 'sells' => 0, 'top' => null];
            }
            $by[$d]['vol'] += $pl['vol'];
            $by[$d]['res'] += (float) $pl['res'];
            $by[$d]['n']++;
            $by[$d]['buys'] += $pl['buys'];
            $by[$d]['sells'] += $pl['sells'];
            if ($by[$d]['top'] === null || $pl['vol'] > $pools[$by[$d]['top']]['vol']) {
                $by[$d]['top'] = $k;
            }
            $total += $pl['vol'];
            $buys += $pl['buys'];
            $sells += $pl['sells'];
        }
        uasort($by, function ($a, $b) {
            return $b['vol'] <=> $a['vol'];
        });
        if ($total <= 0) {
            $ctx->end($s, 'error', 'No volume in the pools counted');
            return ['ok' => false, 'error' => 'The busiest Solana pools showed no 24h volume, so there is nothing to compare.'];
        }

        $f['pools'] = $L->derive('Pools counted', count($pools), 'count', 'Pools read minus the pools set aside', [$f['read'], isset($f['aside_n']) ? $f['aside_n'] : null]);
        $f['total'] = $L->derive('24h volume in the pools counted', round($total, 2), 'usd_c', 'Sum of volume_usd.h24 over the pools counted', $pageEv);
        $f['present'] = $L->derive('DEXes among the pools counted', count($by), 'count', 'Distinct DEX ids in relationships.dex of the pools counted', $pageEv);
        if ($buys + $sells > 0) {
            $f['buy_share'] = $L->derive('Buys as a share of trades in the pools counted', round($buys / ($buys + $sells) * 100, 2), 'pct_abs', 'Buys divided by buys plus sells over 24h, summed over the pools counted', $pageEv);
        }

        foreach ($by as $d => $x) {
            $L->prefix = $x['name'] . ': ';
            $by[$d]['share'] = round($x['vol'] / $total * 100, 2);
            $by[$d]['e_vol'] = $L->derive('24h volume in the pools counted', round($x['vol'], 2), 'usd_c', 'Sum of volume_usd.h24 over this DEX\'s pools among the pools counted', $pageEv);
            $by[$d]['e_share'] = $L->derive('share of the 24h volume in the pools counted', $by[$d]['share'], 'pct_abs', 'This DEX\'s 24h volume divided by the 24h volume of all pools counted', [$by[$d]['e_vol'], $f['total']]);
            $by[$d]['e_res'] = $x['res'] > 0 ? $L->derive('money in its pools counted', round($x['res'], 2), 'usd_c', 'Sum of reserve_in_usd over this DEX\'s pools among the pools counted', $pageEv) : null;
            $by[$d]['e_n'] = $L->derive('pools among the pools counted', $x['n'], 'count', 'Pools counted whose DEX is this one', $pageEv);
            $by[$d]['e_buy'] = $x['buys'] + $x['sells'] > 0 ? $L->derive('buys as a share of trades', round($x['buys'] / ($x['buys'] + $x['sells']) * 100, 2), 'pct_abs', 'Buys divided by buys plus sells over 24h in this DEX\'s pools read', $pageEv) : null;
            $tp = $pools[$x['top']];
            $by[$d]['top_name'] = $tp['name'] !== '' ? $tp['name'] : short_addr($tp['address']);
            $by[$d]['e_top'] = $L->add($tp['call'], 'busiest pool, ' . $by[$d]['top_name'] . ', 24h volume', $tp['vol'], 'usd_c', 'data[' . $tp['i'] . '].attributes.volume_usd.h24');
            $by[$d]['e_prev'] = null;
            $by[$d]['e_delta'] = null;
            $by[$d]['delta'] = null;
            $L->prefix = '';
        }
        $ids = array_keys($by);
        $lead = $by[$ids[0]];
        $top3 = array_slice($by, 0, 3, true);
        $f['top3'] = count($top3) === 3 ? $L->derive('Share of the three busiest DEXes', round(array_sum(array_column($top3, 'share')), 2), 'pct_abs', 'Sum of the three largest DEX shares of the 24h volume in the pools counted', array_column($top3, 'e_share')) : null;

        // What the last run saw.
        $prev = json_decode((string) Db::kvGet(self::KV, ''), true);
        $first = !is_array($prev) || empty($prev['shares']) || !is_array($prev['shares']);
        $prevLeader = null;
        $prevLeaderName = null;
        $entered = [];
        $left = [];
        if (!$first) {
            $runId = isset($prev['run']) && is_string($prev['run']) && Db::one('SELECT id FROM runs WHERE id = ?', [$prev['run']]) ? $prev['run'] : null;
            $src = $L->addSource('DEX shares from the previous busiest DEXes run', $runId ? '/r/' . $runId : '', ['at' => (int) $prev['at'], 'run' => $runId, 'leader' => isset($prev['leader']) ? $prev['leader'] : null, 'names' => isset($prev['names']) ? $prev['names'] : [], 'shares' => $prev['shares']]);
            $f['prev_at'] = $L->add($src, 'Previous busiest DEXes run', (int) $prev['at'], 'time', 'at');
            $prevLeader = isset($prev['leader']) && is_string($prev['leader']) ? $prev['leader'] : null;
            $prevNames = isset($prev['names']) && is_array($prev['names']) ? $prev['names'] : [];
            $prevLeaderName = $prevLeader !== null ? (isset($prevNames[$prevLeader]) ? (string) $prevNames[$prevLeader] : (isset($names[$prevLeader]) ? $names[$prevLeader] : $prevLeader)) : null;
            foreach ($by as $d => $x) {
                if (!isset($prev['shares'][$d]) || num($prev['shares'][$d]) === null) {
                    $entered[] = $x['name'];
                    continue;
                }
                $L->prefix = $x['name'] . ': ';
                $was = (float) $prev['shares'][$d];
                $delta = round($x['share'] - $was, 2);
                $by[$d]['e_prev'] = $L->add($src, 'share at the previous run', $was, 'pct_abs', 'shares.' . $d);
                $by[$d]['delta'] = $delta;
                $by[$d]['e_delta'] = $L->derive('change in share since the previous run', $delta, 'amount', 'Share now minus share at the previous run, in percentage points', [$x['e_share'], $by[$d]['e_prev']], ['display' => ($delta < 0 ? Format::MINUS : '+') . Format::amount(abs($delta)) . ' points']);
                $L->prefix = '';
            }
            foreach ($prev['shares'] as $d => $v) {
                if (!isset($by[$d])) {
                    $left[] = isset($prevNames[$d]) ? (string) $prevNames[$d] : (isset($names[$d]) ? $names[$d] : (string) $d);
                }
            }
        }
        $keepNames = [];
        $keepShares = [];
        foreach ($by as $d => $x) {
            $keepNames[$d] = $x['name'];
            $keepShares[$d] = $x['share'];
        }
        Db::kvSet(self::KV, json_enc(['at' => $now, 'run' => $ctx->runId, 'leader' => $lead['id'], 'names' => $keepNames, 'shares' => $keepShares]));
        $ctx->end($s, 'ok', count($by) . ' DEXes; ' . $lead['name'] . ' leads' . ($first ? '' : ($prevLeader !== null && $prevLeader !== $lead['id'] ? ', new leader since the last run' : ', same leader as the last run')));

        // Checks.
        $checks = [];
        $nm = Token::stripNums($lead['name']);
        if ($lead['share'] > self::LEAD) {
            $checks[] = Risk::check('dex_lead', 'Volume spread across DEXes', 'warn', $nm . ' handles ' . $L->t($lead['e_share']) . ' of the volume in the pools counted, above the ⟦' . self::LEAD . '%⟧ line. A problem at that one DEX would touch most of the trading in these pools.', [$lead['e_share']]);
        } else {
            $checks[] = Risk::check('dex_lead', 'Volume spread across DEXes', 'pass', 'The busiest DEX, ' . $nm . ', handles ' . $L->t($lead['e_share']) . ' of the volume in the pools counted, under the ⟦' . self::LEAD . '%⟧ line. No single DEX carries most of the trading.', [$lead['e_share']]);
        }
        if ($f['top3']) {
            $hi = $L->v($f['top3']) > self::TOP3;
            $checks[] = Risk::check('dex_top3', 'Share of the three busiest DEXes', $hi ? 'warn' : 'pass', 'The three busiest DEXes handle ' . $L->t($f['top3']) . ' of the volume in the pools counted, ' . ($hi ? 'above' : 'under') . ' the ⟦' . self::TOP3 . '%⟧ line.' . ($hi ? ' Trading on Solana leans on very few apps right now.' : ''), [$f['top3']]);
        }
        if (!empty($f['aside_share'])) {
            $hi = $L->v($f['aside_share']) > self::ASIDE_WARN;
            $checks[] = Risk::check('dex_aside', 'Volume that does not look real', $hi ? 'warn' : 'pass', $L->t($f['aside_n']) . ' of the ' . $L->t($f['read']) . ' busiest pools were set aside, with ' . $L->t($f['aside_vol']) . ' of reported 24h volume: ' . $L->t($f['aside_share']) . ' of all the volume read, ' . ($hi ? 'above' : 'under') . ' the ⟦' . self::ASIDE_WARN . '%⟧ line. Each has a token CoinGecko does not list and almost no money in the pool, or a fortune priced from that unlisted token. ' . ($hi ? 'A large part of the volume reported on Solana right now is likely bots trading back and forth, not real demand.' : 'Most of the volume read looks like real trading.'), [$f['aside_n'], $f['read'], $f['aside_vol'], $f['aside_share']]);
        } else {
            $checks[] = Risk::check('dex_aside', 'Volume that does not look real', 'pass', 'None of the ' . $L->t($f['read']) . ' busiest pools had to be set aside: every pool held a believable amount of money or traded two tokens CoinGecko lists.', [$f['read']]);
        }
        if (!empty($f['buy_share'])) {
            $b = $L->v($f['buy_share']);
            $st = $b < self::BUY_LO || $b > self::BUY_HI ? 'warn' : 'pass';
            $checks[] = Risk::check('dex_flow', 'Buyers versus sellers', $st, 'Buys were ' . $L->t($f['buy_share']) . ' of the trades in the pools counted over 24h. ' . ($b < self::BUY_LO ? 'That is under the ⟦' . self::BUY_LO . '%⟧ line: more selling than buying.' : ($b > self::BUY_HI ? 'That is over the ⟦' . self::BUY_HI . '%⟧ line: more buying than selling.' : 'That is between ⟦' . self::BUY_LO . '%⟧ and ⟦' . self::BUY_HI . '%⟧: buying and selling are roughly even.')), [$f['buy_share']]);
        }

        // Tables.
        $cols = ['DEX', ['t' => '24h volume', 'num' => true], ['t' => 'Share', 'num' => true]];
        if (!$first) {
            $cols[] = ['t' => 'Change', 'num' => true];
        }
        $cols = array_merge($cols, [['t' => 'Money in pools', 'num' => true, 'hide' => true], ['t' => 'Pools', 'num' => true], ['t' => 'Buys', 'num' => true, 'hide' => true], ['t' => 'Busiest pool', 'hide' => true]]);
        $rows = [];
        $rank = 0;
        foreach (array_slice($by, 0, self::ROWS, true) as $d => $x) {
            $rank++;
            $row = [['t' => $x['name'], 'sub' => $rank === 1 ? 'Leads' : ''], ['e' => $x['e_vol']], ['e' => $x['e_share']]];
            if (!$first) {
                $row[] = $x['e_delta'] ? ['e' => $x['e_delta']] : ['t' => 'New here'];
            }
            $row[] = $x['e_res'] ? ['e' => $x['e_res']] : 'n/a';
            $row[] = ['e' => $x['e_n']];
            $row[] = $x['e_buy'] ? ['e' => $x['e_buy']] : 'n/a';
            $row[] = ['t' => $x['top_name'], 'e' => $x['e_top']];
            $rows[] = $row;
        }
        $tables = [[
            'title' => 'DEXes by 24h volume',
            'sub' => 'The busiest Solana pools on CoinGecko, grouped by the DEX they trade on. Share is of the volume in these pools only.',
            'call' => $firstCall,
            'cols' => $cols,
            'rows' => $rows,
        ]];
        $skip = ['solana_' . Solana::WSOL => true, 'solana_' . Solana::USDC => true, 'solana_' . Solana::USDT => true];
        $prow = [];
        foreach (array_slice($pools, 0, self::POOLS) as $pl) {
            $dn = isset($by[$pl['dex']]) ? $by[$pl['dex']]['name'] : $pl['dex'];
            $pn = $pl['name'] !== '' ? $pl['name'] : short_addr($pl['address']);
            $L->prefix = $pn . ' (' . $dn . '): ';
            $eV = $L->add($pl['call'], '24h volume', $pl['vol'], 'usd_c', 'data[' . $pl['i'] . '].attributes.volume_usd.h24');
            $eR = $L->add($pl['call'], 'money in the pool', $pl['res'], 'usd_c', 'data[' . $pl['i'] . '].attributes.reserve_in_usd');
            $L->prefix = '';
            $tk = isset($tokens[$pl['base']]) ? $tokens[$pl['base']] : null;
            $mint = $tk && is_sol_address($tk['address']) ? $tk['address'] : preg_replace('/^solana_/', '', $pl['base']);
            $prow[] = [
                ['tok' => ['symbol' => $pn, 'name' => $dn, 'image' => $tk ? $tk['image'] : null]],
                $eV ? ['e' => $eV] : 'n/a',
                $eR ? ['e' => $eR] : 'n/a',
                $pl['chg'] !== null ? ['chg' => $pl['chg']] : 'n/a',
                !isset($skip[$pl['base']]) && is_sol_address($mint) ? ['run' => $mint, 't' => 'Check'] : '',
            ];
        }
        $tables[] = [
            'title' => 'Busiest pools',
            'sub' => 'The Solana pools with the most trading over 24h. Check runs a token check on the pool\'s main token.',
            'call' => $firstCall,
            'cols' => ['Pool', ['t' => '24h volume', 'num' => true], ['t' => 'Money in pool', 'num' => true, 'hide' => true], ['t' => '24h', 'num' => true], ['t' => 'Action']],
            'rows' => $prow,
        ];
        if ($aside) {
            usort($aside, function ($a, $b) {
                return $b['vol'] <=> $a['vol'];
            });
            $arow = [];
            foreach (array_slice($aside, 0, self::LIST) as $pl) {
                $dn = isset($names[$pl['dex']]) ? $names[$pl['dex']] : $pl['dex'];
                $pn = $pl['name'] !== '' ? $pl['name'] : short_addr($pl['address']);
                $L->prefix = $pn . ' (' . $dn . ', set aside): ';
                $eV = $L->add($pl['call'], '24h volume', $pl['vol'], 'usd_c', 'data[' . $pl['i'] . '].attributes.volume_usd.h24');
                $eR = $L->add($pl['call'], 'money in the pool', $pl['res'], 'usd_c', 'data[' . $pl['i'] . '].attributes.reserve_in_usd');
                $L->prefix = '';
                $tk = isset($tokens[$pl['base']]) ? $tokens[$pl['base']] : null;
                $arow[] = [
                    ['tok' => ['symbol' => $pn, 'name' => $dn, 'image' => $tk ? $tk['image'] : null]],
                    $eV ? ['e' => $eV] : 'n/a',
                    $eR ? ['e' => $eR] : 'n/a',
                    ['t' => $pl['why']],
                ];
            }
            $tables[] = [
                'title' => 'Set aside: volume that does not look real',
                'sub' => 'Pools among the busiest that were left out of the shares above. Each has a token CoinGecko does not list.',
                'call' => $firstCall,
                'cols' => ['Pool', ['t' => 'Reported 24h volume', 'num' => true], ['t' => 'Money in pool', 'num' => true], ['t' => 'Why', 'hide' => true]],
                'rows' => $arow,
            ];
        }

        $list = [];
        foreach ($by as $d => $x) {
            $list[] = ['id' => $d, 'name' => $x['name'], 'share' => $x['share'], 'delta' => $x['delta'], 'top_name' => $x['top_name'], 'e_vol' => $x['e_vol'], 'e_share' => $x['e_share'], 'e_res' => $x['e_res'], 'e_n' => $x['e_n'], 'e_buy' => $x['e_buy'], 'e_top' => $x['e_top'], 'e_delta' => $x['e_delta'], 'e_prev' => $x['e_prev']];
        }
        $data = [
            'at' => $now,
            'first_run' => $first,
            'leader' => ['id' => $lead['id'], 'name' => $lead['name'], 'share' => $lead['share']],
            'prev_leader' => $prevLeader,
            'prev_leader_name' => $prevLeaderName,
            'leader_changed' => !$first && $prevLeader !== null && $prevLeader !== $lead['id'],
            'dexes' => $list,
            'entered' => $entered,
            'left' => $left,
            'tables' => $tables,
            'charts' => [],
        ];
        return ['ok' => true, 'subject' => ['name' => 'Busiest DEXes on Solana', 'symbol' => 'DEXES', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $nm = function ($s) {
            return Token::stripNums((string) $s);
        };
        $list = $d['dexes'];
        $lead = $list[0];
        $p = [];
        $p[] = '**' . $nm($lead['name']) . '** handled the most trading in the busiest Solana pools on CoinGecko: ' . $L->t($lead['e_vol']) . ' of the ' . $t('total') . ' traded over 24h in the ' . $t('pools') . ' pools counted, a share of ' . $L->t($lead['e_share']) . '.';
        $next = [];
        foreach (array_slice($list, 1, 2) as $x) {
            $next[] = $nm($x['name']) . ' with ' . $L->t($x['e_share']);
        }
        if ($next) {
            $p[] = 'Next came ' . Token::listJoin($next) . ($L->has(isset($f['top3']) ? $f['top3'] : null) ? '; the three busiest together handled ' . $t('top3') . '.' : '.');
        }
        if (!$d['first_run']) {
            if ($d['leader_changed']) {
                $p[] = '**' . $nm($lead['name']) . ' took the lead from ' . $nm($d['prev_leader_name']) . '** since the last run at ' . $t('prev_at') . '.';
            } else {
                $p[] = $nm($lead['name']) . ' also led at the last run at ' . $t('prev_at') . '.';
            }
            $mover = null;
            foreach ($list as $x) {
                if ($x['delta'] !== null && abs($x['delta']) >= self::MOVE && ($mover === null || abs($x['delta']) > abs($mover['delta']))) {
                    $mover = $x;
                }
            }
            if ($mover) {
                $p[] = 'The biggest shift: ' . $nm($mover['name']) . ', ' . $L->t($mover['e_delta']) . ' of share.';
            }
        } else {
            $p[] = 'This is the first DEX board. The next run will show who gained or lost ground.';
        }
        if ($L->has(isset($f['aside_n']) ? $f['aside_n'] : null)) {
            $p[] = $t('aside_n') . ' of the ' . $t('read') . ' busiest pools were set aside first: their ' . $t('aside_vol') . ' of reported volume, ' . $t('aside_share') . ' of all the volume read, does not look like real trading.';
        }

        $sections = [];
        $lines = [];
        foreach (array_slice($list, 0, self::LIST) as $x) {
            $s = '- **' . $nm($x['name']) . '**: ' . $L->t($x['e_share']) . ' of the volume, ' . $L->t($x['e_vol']) . ' over 24h across ' . $L->t($x['e_n']) . ' pools';
            $s .= $L->has($x['e_res']) ? ' holding ' . $L->t($x['e_res']) . '.' : '.';
            $s .= ' Busiest pool: ' . $nm($x['top_name']) . ' with ' . $L->t($x['e_top']) . '.';
            if ($L->has($x['e_buy'])) {
                $s .= ' Buys were ' . $L->t($x['e_buy']) . ' of its trades.';
            }
            $lines[] = $s;
        }
        $sections[] = ['title' => 'The busiest DEXes', 'md' => implode("\n", $lines)];

        if (!$d['first_run']) {
            $movers = array_values(array_filter($list, function ($x) {
                return $x['delta'] !== null && abs($x['delta']) >= self::MOVE;
            }));
            usort($movers, function ($a, $b) {
                return abs($b['delta']) <=> abs($a['delta']);
            });
            $lines = [];
            foreach (array_slice($movers, 0, 6) as $x) {
                $lines[] = '- **' . $nm($x['name']) . '**: ' . ($x['delta'] > 0 ? 'gained' : 'lost') . ' share, from ' . $L->t($x['e_prev']) . ' to ' . $L->t($x['e_share']) . ' (' . $L->t($x['e_delta']) . ').';
            }
            $md = $lines ? 'Since the last run at ' . $t('prev_at') . ':' . "\n\n" . implode("\n", $lines) : 'No DEX\'s share moved by ⟦' . self::MOVE . '⟧ points or more since the last run at ' . $t('prev_at') . '.';
            if ($d['entered']) {
                $md .= "\n\n" . 'New among the busiest pools: ' . Token::listJoin(array_map($nm, array_slice($d['entered'], 0, 8))) . '.';
            }
            if ($d['left']) {
                $md .= "\n\n" . 'No longer among the busiest pools: ' . Token::listJoin(array_map($nm, array_slice($d['left'], 0, 8))) . '.';
            }
            $sections[] = ['title' => 'Changes since the last run', 'md' => $md];
        }

        $sections[] = ['title' => 'How to read the DEX board', 'md' => implode("\n", [
            '- A DEX is a trading app on Solana where people swap tokens straight from their wallets. Each DEX runs its own trading pools.',
            '- The board starts from the ' . $t('read') . ' busiest pools by 24h volume on CoinGecko, not every pool on Solana. A DEX with many small pools ranks lower here than in a full count.',
            '- A pool is set aside when it trades a token CoinGecko does not list and holds under ⟦$10K⟧ or over ⟦$100M⟧. Huge volume on an almost empty pool usually means bots trading back and forth, and a fortune in an unlisted token usually means its price is made up.',
            '- Share is a DEX\'s part of the volume in these pools. Money in pools is what the pools hold to trade against.',
            '- Some DEXes are run by professional market makers and trade many times the money shown in their pools. High volume alone does not make a pool safe for a small token.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $d = isset($rep['data']) ? $rep['data'] : [];
        if (empty($d['leader_changed']) || empty($d['leader']['name']) || empty($d['prev_leader_name'])) {
            return null;
        }
        return 'Busiest DEXes: ' . $d['leader']['name'] . ' took the lead from ' . $d['prev_leader_name'] . ' in Solana trading, with ' . Format::pct($d['leader']['share'], false) . ' of the volume in the busiest pools.';
    }
}
