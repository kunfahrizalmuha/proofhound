<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// SOL treasuries: the public companies that keep SOL on their balance sheet. Reads
// CoinGecko's public treasury list for Solana, compares each company's holdings with the
// snapshot kept from the previous run, then reads the largest holders' own treasury pages
// (mNAV, cost basis) and their latest reported SOL transaction. Bitcoin and ether
// treasury totals give the scale.
class Treasuries
{
    const ROWS = 12;
    // Largest holders read one by one (treasury page and latest transaction).
    const TOP = 6;
    const SNAP_KEY = 'treasury_snapshot';
    // Differences smaller than this many SOL are rounding in the source, not a trade.
    const MIN_DELTA = 1.0;

    public static function meta(): array
    {
        return [
            'kind' => 'treasuries',
            'label' => 'Companies holding SOL',
            'cmd' => 'treasuries',
            'emoji' => "\u{1F3E6}",
            'mcp' => 'sol_treasuries',
            'needs' => 'none',
            'optional' => false,
            'match' => '/\btreasur(y|ies)\b|companies holding sol\b|corporate sol\b/',
            'plan' => 'Plan: read CoinGecko\'s list of public companies holding SOL, compare every holding with the last snapshot, then read the largest holders\' treasury pages and latest reported SOL moves.',
            'blurb' => 'Public companies that own SOL: who holds the most, who bought or sold lately, and what they paid.',
            'every' => 1440,
            'example' => '',
        ];
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', 'Reading CoinGecko\'s list of public companies holding SOL');
        $r = $ctx->cg->batch([
            'list' => ['path' => '/companies/public_treasury/solana', 'ttl' => 900, 'label' => 'Public companies holding SOL', 'docs' => 'companies-public-treasury'],
            'price' => ['path' => '/simple/price', 'params' => ['ids' => 'solana', 'vs_currencies' => 'usd', 'include_24hr_change' => 'true'], 'ttl' => 60, 'label' => 'SOL price', 'docs' => 'simple-price'],
            'btc' => ['path' => '/companies/public_treasury/bitcoin', 'params' => ['per_page' => 1], 'ttl' => 3600, 'label' => 'Public companies holding BTC, totals', 'docs' => 'companies-public-treasury'],
            'eth' => ['path' => '/companies/public_treasury/ethereum', 'params' => ['per_page' => 1], 'ttl' => 3600, 'label' => 'Public companies holding ETH, totals', 'docs' => 'companies-public-treasury'],
            'ents' => ['path' => '/entities/list', 'params' => ['entity_type' => 'company', 'per_page' => 250, 'page' => 1], 'ttl' => 86400, 'label' => 'Treasury entity IDs', 'docs' => 'entities-list', 'record' => false],
        ]);
        if (!$r['list']['ok']) {
            $ctx->end($s, 'error', 'No treasury list');
            return ['ok' => false, 'error' => 'CoinGecko did not return the public companies holding SOL: ' . $r['list']['error']];
        }
        $lc = $r['list']['call'];
        $j = $r['list']['json'];
        $cos = [];
        $zero = [];
        foreach ((array) dig($j, 'companies', []) as $i => $c) {
            if (empty($c['name'])) {
                continue;
            }
            $h = num(isset($c['total_holdings']) ? $c['total_holdings'] : null);
            $sym = isset($c['symbol']) ? (string) $c['symbol'] : '';
            $key = $sym !== '' ? strtoupper($sym) : strtolower((string) $c['name']);
            if ($h !== null && $h <= 0) {
                // Still listed, but the company reports no SOL left.
                $zero[$key] = self::short($c['name']);
                continue;
            }
            if ($h === null || isset($cos[$key])) {
                continue;
            }
            $entry = num(isset($c['total_entry_value_usd']) ? $c['total_entry_value_usd'] : null);
            $cos[$key] = [
                'key' => $key, 'i' => $i, 'name' => self::short($c['name']), 'symbol' => $sym,
                'country' => isset($c['country']) ? (string) $c['country'] : '', 'h' => (float) $h,
                'value' => num(isset($c['total_current_value_usd']) ? $c['total_current_value_usd'] : null),
                'entry' => $entry !== null && $entry > 0 ? (float) $entry : null,
                'share' => num(isset($c['percentage_of_total_supply']) ? $c['percentage_of_total_supply'] : null),
            ];
        }
        uasort($cos, function ($a, $b) {
            return $b['h'] <=> $a['h'];
        });
        if (!$cos) {
            $ctx->end($s, 'error', 'Empty list');
            return ['ok' => false, 'error' => 'CoinGecko\'s list of public companies holding SOL came back empty. Try again later.'];
        }
        $ctx->end($s, 'ok', count($cos) . ' companies hold SOL');

        $totalH = num(dig($j, 'total_holdings'));
        if ($totalH === null) {
            $totalH = array_sum(array_column($cos, 'h'));
        }
        $f['total'] = $L->add($lc, 'SOL held by listed companies', $totalH, 'sol', 'total_holdings');
        $f['value'] = $L->add($lc, 'Value of SOL held by listed companies', num(dig($j, 'total_value_usd')), 'usd_c', 'total_value_usd');
        $f['dom'] = $L->add($lc, 'Share of SOL supply held by listed companies', num(dig($j, 'market_cap_dominance')), 'pct_abs', 'market_cap_dominance');
        $f['n'] = $L->derive('Listed companies holding SOL', count($cos), 'count', 'Companies with SOL holdings in CoinGecko\'s Solana public treasury list', [], ['call' => $lc, 'path' => 'companies']);
        if ($r['price']['ok']) {
            $f['price'] = $L->add($r['price']['call'], 'SOL price', num(dig($r['price']['json'], 'solana.usd')), 'usd', 'solana.usd');
            $f['chg'] = $L->add($r['price']['call'], 'SOL 24h change', num(dig($r['price']['json'], 'solana.usd_24h_change')), 'pct', 'solana.usd_24h_change');
        }
        $k = 0;
        foreach ($cos as $key => $c) {
            $p = 'companies.' . $c['i'];
            $cos[$key]['e_h'] = $L->add($lc, $c['name'] . ' SOL holdings', $c['h'], 'sol', $p . '.total_holdings');
            if ($k < self::ROWS) {
                $cos[$key]['e_value'] = $L->add($lc, $c['name'] . ' SOL value', $c['value'], 'usd_c', $p . '.total_current_value_usd');
                $cos[$key]['e_share'] = $L->add($lc, $c['name'] . ' share of SOL supply', $c['share'], 'pct_abs', $p . '.percentage_of_total_supply', ['display' => self::shareDisplay($c['share'])]);
            }
            $k++;
        }

        // Concentration: the largest company's share of all listed SOL.
        $top = reset($cos);
        $topKey = $top['key'];
        $f['top_share'] = $L->derive($top['name'] . ' share of listed company SOL', $totalH > 0 ? round($top['h'] / $totalH * 100, 2) : null, 'pct_abs', 'Largest company\'s holdings divided by all SOL held by listed companies', [$top['e_h'], $f['total']]);
        $top3 = array_slice($cos, 0, 3, true);
        $f['top3_share'] = $L->derive('Three largest companies\' share of listed company SOL', $totalH > 0 ? round(array_sum(array_column($top3, 'h')) / $totalH * 100, 2) : null, 'pct_abs', 'Holdings of the three largest companies divided by all SOL held by listed companies', array_merge(array_column($top3, 'e_h'), [$f['total']]));

        // Unrealized result for the companies that report what they paid.
        $entry = 0.0;
        $cur = 0.0;
        $nEntry = 0;
        foreach ($cos as $c) {
            if ($c['entry'] !== null && $c['value'] !== null) {
                $entry += $c['entry'];
                $cur += $c['value'];
                $nEntry++;
            }
        }
        if ($nEntry) {
            $o = ['call' => $lc, 'path' => 'companies[*].total_entry_value_usd'];
            $f['cb_n'] = $L->derive('Companies reporting a cost basis', $nEntry, 'count', 'Companies with a total entry value above zero', [], $o);
            $f['cb_entry'] = $L->derive('Cost of SOL for companies reporting a cost basis', round($entry, 2), 'usd_c', 'Sum of total entry values of those companies', [], $o);
            $f['cb_now'] = $L->derive('Current value of SOL for companies reporting a cost basis', round($cur, 2), 'usd_c', 'Sum of current values of those companies', [], ['call' => $lc, 'path' => 'companies[*].total_current_value_usd']);
            $f['cb_pnl'] = $L->derive('Unrealized result of companies reporting a cost basis', round($cur - $entry, 2), 'usd_c', 'Current value minus cost', [$f['cb_now'], $f['cb_entry']]);
            $f['cb_pct'] = $L->derive('Unrealized result in percent', $entry > 0 ? round(($cur / $entry - 1) * 100, 2) : null, 'pct', 'Current value divided by cost, minus 1', [$f['cb_now'], $f['cb_entry']]);
        }

        // Compare with the snapshot kept from the previous run, then store the new one.
        $prev = json_decode((string) Db::kvGet(self::SNAP_KEY, ''), true);
        if (!is_array($prev) || empty($prev['c']) || !is_array($prev['c'])) {
            $prev = null;
        }
        $changes = [];
        $new = [];
        $gone = [];
        if ($prev) {
            $sc = $L->addSource('Previous SOL treasury snapshot', 'kv:' . self::SNAP_KEY, $prev);
            $f['snap_t'] = $L->add($sc, 'Time of the previous snapshot', (int) $prev['t'], 'time', 't');
            $f['snap_age'] = $L->derive('Time since the previous snapshot', round(max(0, time() - (int) $prev['t']) / 3600, 2), 'hours', 'Now minus the time of the previous snapshot', [$f['snap_t']]);
            $f['snap_total'] = $L->add($sc, 'SOL held by listed companies at the previous snapshot', num(isset($prev['total']) ? $prev['total'] : null), 'sol', 'total');
            foreach ($cos as $key => $c) {
                if (!isset($prev['c'][$key])) {
                    $new[] = $key;
                    continue;
                }
                $was = (float) $prev['c'][$key]['h'];
                $d = $c['h'] - $was;
                $cos[$key]['delta'] = 0.0;
                if (abs($d) < self::MIN_DELTA) {
                    continue;
                }
                $cos[$key]['delta'] = $d;
                $cos[$key]['e_prev'] = $L->add($sc, $c['name'] . ' SOL holdings at the previous snapshot', $was, 'sol', 'c[' . $key . '].h');
                $cos[$key]['e_delta'] = $L->derive($c['name'] . ' SOL ' . ($d > 0 ? 'added' : 'reduced') . ' since the previous snapshot', round(abs($d), 2), 'sol', 'Holdings now minus holdings at the previous snapshot, without the sign', [$cos[$key]['e_h'], $cos[$key]['e_prev']]);
                $cos[$key]['e_dpct'] = $L->derive($c['name'] . ' holdings change since the previous snapshot', $was > 0 ? round(($c['h'] / $was - 1) * 100, 2) : null, 'pct', 'Holdings now divided by holdings at the previous snapshot, minus 1', [$cos[$key]['e_h'], $cos[$key]['e_prev']]);
                $changes[] = $key;
            }
            foreach ($prev['c'] as $key => $p) {
                if (!isset($cos[$key]) && isset($p['h'])) {
                    $gone[] = ['name' => (string) $p['n'], 'zero' => isset($zero[$key]), 'h' => (float) $p['h'], 'e' => $L->add($sc, $p['n'] . ' SOL holdings at the previous snapshot', (float) $p['h'], 'sol', 'c[' . $key . '].h')];
                }
            }
            if (isset($prev['total'])) {
                $net = $totalH - (float) $prev['total'];
                $f['net_sign'] = abs($net) < self::MIN_DELTA ? 0 : ($net > 0 ? 1 : -1);
                $f['net'] = $L->derive('Net change in SOL held by listed companies since the previous snapshot', round(abs($net), 2), 'sol', 'SOL held now minus SOL held at the previous snapshot, without the sign', [$f['total'], $f['snap_total']]);
                $f['net_pct'] = $L->derive('Net change in listed company SOL, percent', (float) $prev['total'] > 0 ? round(($totalH / (float) $prev['total'] - 1) * 100, 3) : null, 'pct', 'SOL held now divided by SOL held at the previous snapshot, minus 1', [$f['total'], $f['snap_total']]);
            }
        }
        foreach ($new as $key) {
            $f['new_' . $key] = $cos[$key]['e_h'];
        }
        $snap = ['t' => time(), 'total' => $totalH, 'c' => []];
        foreach ($cos as $key => $c) {
            $snap['c'][$key] = ['n' => $c['name'], 'h' => $c['h']];
        }
        Db::kvSet(self::SNAP_KEY, json_enc($snap));
        usort($changes, function ($a, $b) use ($cos) {
            return abs($cos[$b]['delta']) <=> abs($cos[$a]['delta']);
        });

        // The largest holders up close: treasury page (mNAV, cost) and latest SOL transaction.
        $s = $ctx->begin('fetch', 'Reading the largest holders\' treasury pages and latest SOL filings');
        $ids = [];
        if ($r['ents']['ok']) {
            foreach ((array) $r['ents']['json'] as $e) {
                if (!empty($e['symbol']) && !empty($e['id'])) {
                    $ids[strtoupper((string) $e['symbol'])] = (string) $e['id'];
                }
            }
        }
        $specs = [];
        foreach (array_slice($cos, 0, self::TOP, true) as $key => $c) {
            if (!isset($ids[$key])) {
                continue;
            }
            $id = rawurlencode($ids[$key]);
            $specs['p' . $key] = ['path' => '/public_treasury/' . $id, 'ttl' => 3600, 'label' => 'Treasury of ' . $c['name'], 'docs' => 'public-treasury-entity'];
            $specs['t' . $key] = ['path' => '/public_treasury/' . $id . '/transaction_history', 'params' => ['coin_ids' => 'solana', 'per_page' => 1], 'ttl' => 3600, 'label' => 'Latest SOL transaction of ' . $c['name'], 'docs' => 'public-treasury-transaction-history'];
        }
        $er = $specs ? $ctx->cg->batch($specs) : [];
        $closeUp = [];
        foreach (array_slice($cos, 0, self::TOP, true) as $key => $c) {
            $x = [];
            $pg = isset($er['p' . $key]) ? $er['p' . $key] : null;
            if ($pg && $pg['ok']) {
                $x['e_mnav'] = $L->add($pg['call'], $c['name'] . ' mNAV', num(dig($pg['json'], 'm_nav')), 'ratio', 'm_nav');
                foreach ((array) dig($pg['json'], 'holdings', []) as $hi => $hd) {
                    if (isset($hd['coin_id']) && $hd['coin_id'] === 'solana') {
                        $avg = num(isset($hd['average_entry_value_usd']) ? $hd['average_entry_value_usd'] : null);
                        $x['e_avg'] = $avg !== null && $avg > 0 ? $L->add($pg['call'], $c['name'] . ' average SOL cost', $avg, 'usd', 'holdings.' . $hi . '.average_entry_value_usd') : null;
                        $x['e_part'] = $L->add($pg['call'], $c['name'] . ' SOL share of its crypto treasury', num(isset($hd['entity_value_usd_percentage']) ? $hd['entity_value_usd_percentage'] : null), 'pct_abs', 'holdings.' . $hi . '.entity_value_usd_percentage');
                    }
                }
            }
            $tx = isset($er['t' . $key]) ? $er['t' . $key] : null;
            $last = $tx && $tx['ok'] ? dig($tx['json'], 'transactions.0') : null;
            if (is_array($last) && isset($last['date'])) {
                $ts = (int) floor((float) $last['date'] / 1000);
                $chg = num(isset($last['holding_net_change']) ? $last['holding_net_change'] : null);
                $x['tx_type'] = isset($last['type']) && $last['type'] === 'sell' ? 'sell' : ($chg !== null && $chg < 0 ? 'sell' : 'buy');
                $x['tx_ts'] = $ts;
                $x['tx_url'] = isset($last['source_url']) ? (string) $last['source_url'] : '';
                $x['e_tx_date'] = $L->add($tx['call'], $c['name'] . ' latest SOL transaction date', $ts, 'time', 'transactions.0.date', ['display' => gmdate('M j, Y', $ts)]);
                $x['e_tx_chg'] = $chg !== null ? $L->add($tx['call'], $c['name'] . ' latest SOL transaction size', round(abs($chg), 2), 'sol', 'transactions.0.holding_net_change') : null;
                $x['e_tx_bal'] = $L->add($tx['call'], $c['name'] . ' SOL balance after the latest transaction', num(isset($last['holding_balance']) ? $last['holding_balance'] : null), 'sol', 'transactions.0.holding_balance');
            }
            if ($x) {
                $closeUp[$key] = $x;
            }
        }
        $ctx->end($s, $closeUp ? 'ok' : 'warn', count($closeUp) . ' of the largest holders read up close');

        // mNAV below 1: the shares are worth less than the SOL behind them.
        $below = [];
        $belowH = 0.0;
        $mnavRead = 0;
        foreach ($closeUp as $key => $x) {
            if (empty($x['e_mnav'])) {
                continue;
            }
            $mnavRead++;
            if ($L->v($x['e_mnav']) < 1) {
                $below[] = $key;
                $belowH += $cos[$key]['h'];
            }
        }
        if ($mnavRead) {
            $f['mnav_read'] = $L->derive('Largest holders with an mNAV reading', $mnavRead, 'count', 'Largest holders whose treasury page reports mNAV', []);
            $f['below_share'] = $L->derive('Listed company SOL held by companies trading below their holdings', $totalH > 0 ? round($belowH / $totalH * 100, 2) : null, 'pct_abs', 'Holdings of the largest holders with mNAV under 1, divided by all SOL held by listed companies', array_merge(array_map(function ($k) use ($cos) {
                return $cos[$k]['e_h'];
            }, $below), [$f['total']]));
        }

        // Scale: bitcoin and ether treasuries.
        foreach (['btc' => 'BTC', 'eth' => 'ETH'] as $kk => $sym) {
            if ($r[$kk]['ok']) {
                $f[$kk . '_value'] = $L->add($r[$kk]['call'], 'Value of ' . $sym . ' held by listed companies', num(dig($r[$kk]['json'], 'total_value_usd')), 'usd_c', 'total_value_usd');
                $f[$kk . '_dom'] = $L->add($r[$kk]['call'], 'Share of ' . $sym . ' supply held by listed companies', num(dig($r[$kk]['json'], 'market_cap_dominance')), 'pct_abs', 'market_cap_dominance');
            }
        }

        // Tables.
        $rows = [];
        foreach (array_slice($cos, 0, self::ROWS, true) as $key => $c) {
            if (!$prev) {
                $chgCell = 'First snapshot';
            } elseif (in_array($key, $new, true)) {
                $chgCell = ['badge' => 'warn', 't' => 'New on the list'];
            } elseif (!empty($c['e_delta'])) {
                $chgCell = ['t' => ($c['delta'] > 0 ? '+' : Format::MINUS) . $L->d($c['e_delta']), 'e' => $c['e_delta']];
            } else {
                $chgCell = 'No change';
            }
            $rows[] = [['t' => $c['name'], 'sub' => $c['symbol']], $c['country'], ['e' => $c['e_h']], ['e' => $c['e_value']], ['e' => $c['e_share']], $chgCell];
        }
        $tables = [['title' => 'Public companies holding SOL', 'sub' => 'Largest first, from CoinGecko\'s public treasury list. The last column compares with the snapshot from the previous run.', 'call' => $lc, 'cols' => ['Company', 'Country', ['t' => 'SOL held', 'num' => true], ['t' => 'Value', 'num' => true], ['t' => 'Share of supply', 'num' => true], ['t' => 'Since last run', 'num' => true]], 'rows' => $rows]];
        $rows = [];
        foreach ($closeUp as $key => $x) {
            $rows[] = [
                ['t' => $cos[$key]['name'], 'sub' => $cos[$key]['symbol']],
                !empty($x['e_mnav']) ? ['e' => $x['e_mnav']] : 'n/a',
                !empty($x['e_avg']) ? ['e' => $x['e_avg']] : 'Not reported',
                isset($x['tx_type']) ? ['badge' => $x['tx_type'] === 'sell' ? 'warn' : 'pass', 't' => ($x['tx_type'] === 'sell' ? 'Sold ' : 'Bought ') . ($x['e_tx_chg'] ? $L->d($x['e_tx_chg']) : '')] : 'None reported',
                isset($x['e_tx_date']) ? ['e' => $x['e_tx_date']] : '',
                !empty($x['tx_url']) && preg_match('#^https?://#', $x['tx_url']) ? ['href' => $x['tx_url'], 't' => 'Filing'] : '',
            ];
        }
        if ($rows) {
            $tables[] = ['title' => 'The largest holders up close', 'sub' => 'mNAV is the company\'s market value divided by its crypto holdings; under 1 the shares trade below the coins behind them.', 'cols' => ['Company', ['t' => 'mNAV', 'num' => true], ['t' => 'Avg SOL cost', 'num' => true], 'Latest SOL move', 'Reported', 'Source'], 'rows' => $rows];
        }

        // Checks.
        $checks = [];
        $ts = $L->v($f['top_share']);
        $checks[] = Risk::check('concentration', 'Biggest company\'s share', $ts === null ? 'unknown' : ($ts > 66 ? 'fail' : ($ts > 40 ? 'warn' : 'pass')), '**' . Token::stripNums($top['name']) . '** holds ' . $L->t($top['e_h']) . '. That is ' . $L->t($f['top_share']) . ' of all the SOL held by companies on the stock market, and ' . $L->t($top['e_share']) . ' of the total SOL supply. The three biggest companies hold ' . $L->t($f['top3_share']) . ' together. One company above ⟦40%⟧ gets a caution, and above ⟦66%⟧ a fail: if a holder that big sold, it would move the price.', [$top['e_h'], $f['top_share'], $f['top3_share']]);
        if (!$prev) {
            $checks[] = Risk::check('net_change', 'Change in company SOL since the last check', 'unknown', 'There is no earlier record to compare with yet. This run saved one, so the next run can show which companies added SOL and which cut back.', []);
        } else {
            $ns = isset($f['net_sign']) ? $f['net_sign'] : 0;
            $np = isset($f['net_pct']) ? (float) $L->v($f['net_pct']) : 0.0;
            $detail = $ns === 0
                ? 'Companies on the stock market hold the same amount of SOL as at the last check ' . $L->t($f['snap_age']) . ' ago.'
                : 'In total, companies on the stock market ' . ($ns > 0 ? 'added' : 'cut') . ' ' . $L->t($f['net']) . ' (' . $L->t($f['net_pct']) . ') since the last check ' . $L->t($f['snap_age']) . ' ago.';
            $checks[] = Risk::check('net_change', 'Change in company SOL since the last check', $ns >= 0 ? 'pass' : ($np < -1 ? 'fail' : 'warn'), $detail . ' Any overall drop gets a caution, and a drop of more than ⟦1%⟧ of what they hold is a fail.', [isset($f['net']) ? $f['net'] : null]);
        }
        if (isset($f['cb_pct'])) {
            $p = (float) $L->v($f['cb_pct']);
            $checks[] = Risk::check('unrealized', 'Companies\' gain or loss so far', $p >= 0 ? 'pass' : ($p < -30 ? 'fail' : 'warn'), 'The ' . $L->t($f['cb_n']) . ' companies that say what they paid spent ' . $L->t($f['cb_entry']) . ' on SOL that is now worth ' . $L->t($f['cb_now']) . ', a change of ' . $L->t($f['cb_pct']) . '. Any loss gets a caution, and a loss of more than ⟦30%⟧ is a fail: companies sitting on big losses are less likely to buy more and more likely to sell.', [$f['cb_pct']]);
        } else {
            $checks[] = Risk::check('unrealized', 'Companies\' gain or loss so far', 'unknown', 'No company in the list says what it paid for its SOL.', []);
        }
        if ($mnavRead) {
            $names = [];
            foreach ($below as $key) {
                $names[] = '**' . Token::stripNums($cos[$key]['name']) . '** (' . $L->t($closeUp[$key]['e_mnav']) . ')';
            }
            $bs = (float) $L->v($f['below_share']);
            $checks[] = Risk::check('mnav', 'Stock price against the crypto it holds', !$below ? 'pass' : ($bs >= 50 ? 'fail' : 'warn'), $below
                ? Token::listJoin($names) . ' ' . (count($below) === 1 ? 'trades' : 'trade') . ' on the stock market for less than the crypto ' . (count($below) === 1 ? 'it holds' : 'they hold') . '. That covers ' . $L->t($f['below_share']) . ' of all SOL held by companies on the stock market. A company valued below its crypto (an mNAV under ⟦1x⟧) cannot raise money by selling new shares to buy more, and may sell coins to buy back its own stock. It is a fail when such companies hold ⟦50%⟧ or more.'
                : 'All ' . $L->t($f['mnav_read']) . ' of the biggest holders checked trade at or above the value of the crypto they hold (an mNAV of ⟦1x⟧ or more), so none is pushed to sell SOL to prop up its stock.', [$f['below_share']]);
        }
        $sellers = [];
        $buyers = 0;
        foreach ($closeUp as $key => $x) {
            if (!isset($x['tx_type'])) {
                continue;
            }
            if ($x['tx_type'] === 'sell') {
                $sellers[] = '**' . Token::stripNums($cos[$key]['name']) . '** (' . ($x['e_tx_chg'] ? $L->t($x['e_tx_chg']) : 'size not reported') . ' on ' . $L->t($x['e_tx_date']) . ')';
            } else {
                $buyers++;
            }
        }
        if ($sellers || $buyers) {
            $checks[] = Risk::check('filings', 'Latest reported buys and sells', $sellers ? 'warn' : 'pass', $sellers
                ? 'The last SOL move reported by ' . Token::listJoin($sellers) . ' was a sale. ' . ($buyers ? 'The other biggest companies last reported buying.' : 'None of the biggest companies last reported buying.')
                : 'Every one of the biggest companies with a reported trade last bought SOL, not sold it.', []);
        }

        $alert = null;
        if ($prev && ($changes || $new || $gone)) {
            $parts = [];
            foreach (array_slice($changes, 0, 3) as $key) {
                $c = $cos[$key];
                $parts[] = $c['name'] . ' ' . ($c['delta'] > 0 ? 'added ' : 'shed ') . Format::amount(abs($c['delta'])) . ' SOL';
            }
            foreach (array_slice($new, 0, 2) as $key) {
                $parts[] = $cos[$key]['name'] . ' is new with ' . Format::amount($cos[$key]['h']) . ' SOL';
            }
            foreach (array_slice($gone, 0, 2) as $g) {
                $parts[] = $g['name'] . ($g['zero'] ? ' sold out' : ' left the list');
            }
            $more = count($changes) + count($new) + count($gone) - count($parts);
            $alert = 'SOL treasuries: ' . Token::listJoin($parts) . ($more > 0 ? ' and ' . $more . ' more' : '') . ' since the last check. Listed companies now hold ' . Format::amount($totalH) . ' SOL' . ($L->has($f['value']) ? ' (' . $L->d($f['value']) . ')' : '') . '.';
        }

        $data = [
            'first' => !$prev, 'top' => $topKey, 'cos' => array_slice($cos, 0, self::ROWS, true), 'all' => $cos,
            'changes' => $changes, 'new' => $new, 'gone' => $gone, 'zero' => array_values($zero), 'close' => $closeUp, 'below' => $below,
            'alert' => $alert, 'tables' => $tables, 'charts' => [],
        ];
        return ['ok' => true, 'subject' => ['name' => 'SOL treasuries', 'symbol' => 'SOL', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $cos = $d['all'];
        $top = $cos[$d['top']];
        $nm = function ($c) {
            return '**' . Token::stripNums($c['name']) . '**';
        };

        // Verdict: what changed, then the shape of the holder base.
        if ($d['first']) {
            $sum = 'Listed companies hold ' . $t('total') . ' worth ' . $t('value') . ', ' . $t('dom') . ' of the SOL supply, across ' . $t('n') . ' companies. This is the first snapshot, so buys and sales since the last check show from the next run.';
        } elseif (!$d['changes'] && !$d['new'] && !$d['gone']) {
            $sum = 'No listed company changed its SOL holdings since the previous snapshot ' . $t('snap_age') . ' ago. Listed companies hold ' . $t('total') . ' worth ' . $t('value') . ', ' . $t('dom') . ' of the supply.';
        } else {
            $lead = [];
            foreach (array_slice($d['changes'], 0, 2) as $key) {
                $lead[] = $nm($cos[$key]) . ' ' . ($cos[$key]['delta'] > 0 ? 'added ' : 'shed ') . $L->t($cos[$key]['e_delta']);
            }
            foreach (array_slice($d['new'], 0, 1) as $key) {
                $lead[] = $nm($cos[$key]) . ' joined the list with ' . $L->t($cos[$key]['e_h']);
            }
            $ns = isset($f['net_sign']) ? $f['net_sign'] : 0;
            $sum = 'SOL treasuries ' . ($ns > 0 ? 'grew' : ($ns < 0 ? 'shrank' : 'were reshuffled')) . ' since the previous snapshot ' . $t('snap_age') . ' ago' . ($ns !== 0 ? ', a net ' . $t('net') : '') . ': ' . Token::listJoin($lead) . '. Listed companies now hold ' . $t('total') . ' worth ' . $t('value') . ', ' . $t('dom') . ' of the supply.';
        }
        $sum .= ' ' . $nm($top) . ' alone holds ' . $t('top_share') . ' of that.';
        if (isset($f['cb_pct'])) {
            $p = (float) $L->v($f['cb_pct']);
            $sum .= ' Companies that report a cost basis are ' . ($p < 0 ? 'under water' : 'in profit') . ' at ' . $t('cb_pct') . (isset($f['price']) ? ', with SOL at ' . $t('price') . ' (' . $t('chg') . ' in 24h)' : '') . '.';
        }

        $sections = [];
        // Changes since the previous snapshot.
        $lines = [];
        if ($d['first']) {
            $lines[] = '- No earlier snapshot exists. This run stored the holdings of every company, and the next run compares against it.';
        } else {
            foreach ($d['changes'] as $key) {
                $c = $cos[$key];
                $lines[] = '- ' . $nm($c) . ($c['delta'] > 0 ? ' added ' : ' shed ') . $L->t($c['e_delta']) . ', from ' . $L->t($c['e_prev']) . ' to ' . $L->t($c['e_h']) . ' (' . $L->t($c['e_dpct']) . ').';
            }
            foreach ($d['new'] as $key) {
                $lines[] = '- ' . $nm($cos[$key]) . ' is new on the list with ' . $L->t($cos[$key]['e_h']) . '.';
            }
            foreach ($d['gone'] as $g) {
                $lines[] = '- **' . Token::stripNums($g['name']) . '** ' . ($g['zero'] ? 'now reports no SOL' : 'left the list') . '; it held ' . $L->t($g['e']) . ' at the previous snapshot.';
            }
            if (!$lines) {
                $lines[] = '- No company changed its holdings since the previous snapshot, taken ' . $t('snap_t') . '.';
            } else {
                $lines[] = '- The previous snapshot was taken ' . $t('snap_t') . '.';
            }
        }
        $sections[] = ['title' => 'Since the last snapshot', 'md' => implode("\n", $lines)];

        // The largest holders.
        $lines = [];
        foreach (array_slice($d['cos'], 0, 5, true) as $key => $c) {
            $x = isset($d['close'][$key]) ? $d['close'][$key] : [];
            $line = '- ' . $nm($c) . ($c['country'] !== '' ? ' (' . $c['country'] . ')' : '') . ': ' . $L->t($c['e_h']) . ' worth ' . $L->t($c['e_value']) . ', ' . $L->t($c['e_share']) . ' of the supply';
            if (!empty($x['e_mnav'])) {
                $line .= '; mNAV ' . $L->t($x['e_mnav']);
            }
            if (!empty($x['e_avg'])) {
                $line .= '; average cost ' . $L->t($x['e_avg']) . ' per SOL';
            }
            if (isset($x['tx_type'])) {
                $line .= '; latest filing: ' . ($x['tx_type'] === 'sell' ? 'sold ' : 'bought ') . ($x['e_tx_chg'] ? $L->t($x['e_tx_chg']) : 'SOL') . ' on ' . $L->t($x['e_tx_date']);
            }
            $lines[] = $line . '.';
        }
        $sections[] = ['title' => 'Largest holders', 'md' => implode("\n", $lines)];

        if (isset($f['btc_dom']) || isset($f['eth_dom'])) {
            $cmp = [];
            if (isset($f['btc_dom'])) {
                $cmp[] = $t('btc_dom') . ' of bitcoin (' . $t('btc_value') . ')';
            }
            if (isset($f['eth_dom'])) {
                $cmp[] = $t('eth_dom') . ' of ether (' . $t('eth_value') . ')';
            }
            $sections[] = ['title' => 'Against bitcoin and ether treasuries', 'md' => 'Listed companies hold ' . $t('dom') . ' of the SOL supply (' . $t('value') . '), against ' . Token::listJoin($cmp) . '. Companies own a smaller slice of SOL than of bitcoin or ether, so corporate buying is a smaller part of SOL\'s demand.'];
        }

        // What it means.
        $lines = [];
        $lines[] = '- Corporate demand is concentrated: ' . $nm($top) . ' holds ' . $t('top_share') . ' of listed company SOL and the three largest hold ' . $t('top3_share') . ', so their filings matter more than the company count.';
        if ($d['below']) {
            $lines[] = '- Holders whose shares trade below their coins cannot fund new buying by issuing stock; watch their filings for sales or buybacks.';
        }
        if (isset($f['cb_pct']) && $L->v($f['cb_pct']) < 0) {
            $lines[] = '- Reported buyers are under water at ' . $t('cb_pct') . ', so a rally toward their cost may meet selling from treasuries that want out.';
        }
        if ($d['zero']) {
            $lines[] = '- ' . Token::listJoin(array_map(function ($n) {
                return '**' . Token::stripNums($n) . '**';
            }, $d['zero'])) . ' ' . (count($d['zero']) === 1 ? 'is' : 'are') . ' still on the list but ' . (count($d['zero']) === 1 ? 'reports' : 'report') . ' no SOL left: treasuries can and do exit.';
        }
        $lines[] = '- Holdings change here only when a company files or announces, so read this as slow-moving supply and demand, not a trading signal.';
        $sections[] = ['title' => 'What it means for SOL', 'md' => implode("\n", $lines)];
        return ['summary' => $sum, 'sections' => $sections];
    }

    public static function title(array $T): string
    {
        return 'Companies holding SOL, ' . gmdate('M j, H:i') . ' UTC';
    }

    public static function alert(array $rep)
    {
        return isset($rep['data']['alert']) && $rep['data']['alert'] ? (string) $rep['data']['alert'] : null;
    }

    // "KIDZ AI Inc (formerly Classover Holdings)" reads as "KIDZ AI Inc".
    private static function short($name): string
    {
        $n = trim(preg_replace('/\s*\((?:formerly|previously)[^)]*\)/i', '', (string) $name));
        $n = rtrim($n, '.');
        return $n !== '' ? $n : (string) $name;
    }

    // Small shares of supply keep three decimals instead of rounding to zero.
    private static function shareDisplay($v): string
    {
        $v = num($v);
        if ($v === null) {
            return 'n/a';
        }
        return abs($v) < 0.1 ? number_format($v, 3) . '%' : Format::pct($v, false);
    }
}
