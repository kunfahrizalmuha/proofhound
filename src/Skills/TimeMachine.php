<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// Time machine: what a past purchase of one coin would be worth today, bought once (lump sum)
// or bought every week or month (DCA), against the same money in Bitcoin and in Solana.
// Daily prices come from CoinGecko's market chart; the start price is cross-checked with the
// coin's history endpoint. The user's amount and dates are not data, so they are recorded as a
// source of their own ("Your scenario") and cited like any other figure.
class TimeMachine
{
    const DEFAULT_USD = 100.0;
    const MIN_DAYS = 30;
    const TIMING_GAP = 10.0;
    const BTC_GAP = 25.0;
    const DD_WARN = 30.0;
    const DD_FAIL = 60.0;
    const CROSS_GAP = 2.0;
    const MAX_POINTS = 400;
    const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    const NUMS = ['a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'eighteen' => 18];
    const FILLER = ['what', 'if', 'i', 'id', "i'd", 'had', 'have', 'has', 'bought', 'buy', 'buying', 'invest', 'invested', 'investing', 'put', 'putting', 'spent', 'spend', 'of', 'in', 'into', 'since', 'from', 'starting', 'start', 'started', 'on', 'at', 'the', 'a', 'an', 'worth', 'and', 'with', 'my', 'me', 'show', 'would', 'be', 'been', 'it', 'today', 'now', 'then', 'lump', 'sum', 'time', 'machine', 'every', 'each', 'per', 'week', 'weeks', 'month', 'months', 'year', 'years', 'day', 'days', 'ago', 'back', 'how', 'much', 'did', 'do', 'does', 'was', 'were', 'is', 'are', 'usd', 'usdc', 'dollar', 'dollars', 'bucks', 'versus', 'vs', 'compare', 'compared', 'against', 'when', 'that', 'this', 'return', 'returns', 'made', 'make', 'profit', 'you', 'your', 'to', 'for', 'about', 'tell', 'please', 'dca', 'weekly', 'monthly', 'instead', 'or', 'once', 'only', 'just', 'some', 'coin', 'token', 'coins', 'tokens', 'there', 'by'];

    public static function meta(): array
    {
        return [
            'kind' => 'timemachine',
            'label' => 'What if I had bought',
            'cmd' => 'timemachine',
            'emoji' => "\u{23F3}",
            'mcp' => 'time_machine',
            'needs' => 'query',
            'optional' => false,
            'match' => '/\bwhat if i (?:had )?bought\b|\btime machine\b|\bdca\b/',
            'plan' => 'Plan: replay CoinGecko daily prices from your start date for one purchase and for a regular purchase, then set them against the same money in Bitcoin and Solana.',
            'blurb' => 'What a past purchase would be worth today, bought once or every week or month, compared with Bitcoin and SOL.',
            'every' => null,
            'example' => '$100 of JUP since 2025-01-01',
        ];
    }

    public static function title(array $T): string
    {
        $d = $T['data'];
        return 'What if I had bought: ' . Format::usd($d['amount']) . ' of ' . $T['subject']['symbol'] . ' since ' . gmdate('M j, Y', $d['start']);
    }

    // The scenario in the user's words: token, amount in USD, start date and cadence.
    public static function parse(string $arg): array
    {
        $raw = trim(preg_replace('/\s+/', ' ', $arg));
        $s = ' ' . $raw . ' ';
        $today = gmmktime(0, 0, 0, (int) gmdate('n'), (int) gmdate('j'), (int) gmdate('Y'));
        $start = null;
        $mon = '(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?';
        $num = '(\d+|' . implode('|', array_keys(self::NUMS)) . ')';
        if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $start = gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        } elseif (preg_match('/\b' . $num . '\s+(day|week|month|year)s?\s+ago\b/i', $s, $m)) {
            $n = ctype_digit($m[1]) ? (int) $m[1] : self::NUMS[strtolower($m[1])];
            $u = strtolower($m[2]);
            if ($u === 'day' || $u === 'week') {
                $start = $today - $n * ($u === 'day' ? 1 : 7) * 86400;
            } else {
                $start = self::addMonths($today, -$n * ($u === 'year' ? 12 : 1));
            }
        } elseif (preg_match('/\b(\d{1,2})(?:st|nd|rd|th)?\s+' . $mon . ',?\s+(\d{4})\b/i', $s, $m)) {
            $mo = self::MONTHS[strtolower(substr($m[2], 0, 3))];
            $start = checkdate($mo, (int) $m[1], (int) $m[3]) ? gmmktime(0, 0, 0, $mo, (int) $m[1], (int) $m[3]) : gmmktime(0, 0, 0, $mo, 1, (int) $m[3]);
        } elseif (preg_match('/\b' . $mon . '\s+(?:(\d{1,2})(?:st|nd|rd|th)?,?\s+)?(\d{4})\b/i', $s, $m)) {
            $mo = self::MONTHS[strtolower(substr($m[1], 0, 3))];
            $dd = $m[2] !== '' ? (int) $m[2] : 1;
            $start = checkdate($mo, $dd, (int) $m[3]) ? gmmktime(0, 0, 0, $mo, $dd, (int) $m[3]) : gmmktime(0, 0, 0, $mo, 1, (int) $m[3]);
        } elseif (preg_match('/\b(?:since|in|from|start of|beginning of)\s+(20\d{2})\b/i', $s, $m)) {
            $start = gmmktime(0, 0, 0, 1, 1, (int) $m[1]);
        } elseif (preg_match('/\b(?:since|in|from)\s+' . $mon . '(?=\s|$)/i', $s, $m)) {
            $mo = self::MONTHS[strtolower(substr($m[1], 0, 3))];
            $y = (int) gmdate('Y', $today);
            $start = gmmktime(0, 0, 0, $mo, 1, $y);
            if ($start >= $today) {
                $start = gmmktime(0, 0, 0, $mo, 1, $y - 1);
            }
        } elseif (preg_match('/\b(?:ytd|year to date|this year)\b/i', $s, $m)) {
            $start = gmmktime(0, 0, 0, 1, 1, (int) gmdate('Y', $today));
        } elseif (preg_match('/\blast year\b/i', $s, $m)) {
            $start = self::addMonths($today, -12);
        } elseif (preg_match('/(?<![\d$.,])\b(20\d{2})\b(?![\d.,])/', $s, $m)) {
            $start = gmmktime(0, 0, 0, 1, 1, (int) $m[1]);
        }
        if ($start !== null) {
            $s = str_replace($m[0], ' ', $s);
        }
        $amount = null;
        if (preg_match('/\$\s?(\d[\d,]*(?:\.\d+)?)\s?([km])?\b/i', $s, $m) || preg_match('/\b(\d[\d,]*(?:\.\d+)?)\s?([km])?\s?(?:usd|usdc|dollars?|bucks)\b/i', $s, $m)) {
            $mult = isset($m[2]) && strtolower($m[2]) === 'k' ? 1e3 : (isset($m[2]) && strtolower($m[2]) === 'm' ? 1e6 : 1);
            $amount = (float) str_replace(',', '', $m[1]) * $mult;
            $s = str_replace($m[0], ' ', $s);
        }
        $cadence = preg_match('/\b(?:monthly|every month|each month|per month|a month)\b/i', $s) && !preg_match('/\ba month ago\b/i', $s) ? 'monthly' : 'weekly';
        // The token: a Solana mint anywhere in the text first, then the first word that is not filler.
        $token = null;
        if (preg_match_all('/[1-9A-HJ-NP-Za-km-z]{32,44}/', $raw, $am)) {
            foreach ($am[0] as $c) {
                if (is_sol_address($c)) {
                    $token = $c;
                    break;
                }
            }
        }
        if ($token === null) {
            foreach (preg_split('/\s+/', trim($s)) as $w) {
                $w = trim($w, " \t?!.,;:'\"()");
                $w = ltrim($w, '$');
                if ($w === '' || preg_match('/^[\d.,%]+$/', $w) || in_array(strtolower($w), self::FILLER, true)
                    || preg_match('/^(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?|ytd)$/i', $w)) {
                    continue;
                }
                if (preg_match('/^[a-z0-9][a-z0-9\-]{0,59}$/i', $w)) {
                    $token = $w;
                    break;
                }
            }
        }
        return ['token' => $token, 'amount' => $amount, 'start' => $start, 'cadence' => $cadence, 'raw' => $raw];
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $arg = trim(isset($opt['arg']) ? (string) $opt['arg'] : '');
        $q = self::parse($arg);
        if (!$q['token']) {
            return ['ok' => false, 'error' => 'Name the coin to replay, for example: $100 of JUP since 2025-01-01.'];
        }
        $today = gmmktime(0, 0, 0, (int) gmdate('n'), (int) gmdate('j'), (int) gmdate('Y'));
        $notes = [];
        $amount = $q['amount'] !== null ? (float) clamp($q['amount'], 1, 10000000) : self::DEFAULT_USD;
        $start = $q['start'] !== null ? $q['start'] : self::addMonths($today, -12);
        $latest = $today - self::MIN_DAYS * 86400;
        if ($start > $latest) {
            $start = $latest;
            $notes[] = 'moved';
        }
        $start = max($start, gmmktime(0, 0, 0, 4, 28, 2013));

        $s = $ctx->begin('fetch', 'Finding ' . (is_sol_address($q['token']) ? short_addr($q['token']) : strtoupper($q['token'])) . ' on CoinGecko');
        $coin = self::resolve($ctx, $q['token']);
        if (isset($coin['error'])) {
            $ctx->end($s, 'error', 'Not found');
            return ['ok' => false, 'error' => $coin['error']];
        }
        $ctx->end($s, 'ok', 'CoinGecko coin ' . $coin['id']);
        $id = $coin['id'];

        $s = $ctx->begin('fetch', 'Reading daily prices since ' . gmdate('M j, Y', $start) . ' for the coin, Bitcoin and Solana');
        $to = time() - time() % 3600;
        $range = function ($cid, $label) use ($start, $to) {
            return ['path' => '/coins/' . rawurlencode($cid) . '/market_chart/range', 'params' => ['vs_currency' => 'usd', 'from' => $start - 43200, 'to' => $to], 'ttl' => 1800, 'label' => $label, 'docs' => 'coins-id-market-chart-range'];
        };
        $specs = ['tok' => $range($id, 'Daily prices of the coin since the start date'), 'hist' => self::histSpec($id, $start)];
        if ($id !== 'bitcoin') {
            $specs['btc'] = $range('bitcoin', 'Daily prices of Bitcoin since the start date');
        }
        if ($id !== 'solana') {
            $specs['sol'] = $range('solana', 'Daily prices of Solana since the start date');
        }
        $r = $ctx->cg->batch($specs);
        if (!$r['tok']['ok']) {
            $ctx->end($s, 'error', 'No price history');
            return ['ok' => false, 'error' => 'CoinGecko did not return a price history for ' . $id . ': ' . $r['tok']['error']];
        }
        $series = self::daily((array) dig($r['tok']['json'], 'prices', []), $start);
        if (count($series) < self::MIN_DAYS) {
            $ctx->end($s, 'error', 'Too little history');
            return ['ok' => false, 'error' => 'CoinGecko has fewer than ' . self::MIN_DAYS . ' days of prices for ' . $id . ' since ' . gmdate('M j, Y', $start) . ', too short to replay.'];
        }
        // A coin listed after the start date starts at its first price.
        $hist = $r['hist'];
        if ($series[0]['t'] > $start + 2 * 86400) {
            $start = $series[0]['t'];
            $notes[] = 'listed';
            $hist = $ctx->cg->get(self::histSpec($id, $start));
        }
        $hj = $hist['ok'] ? $hist['json'] : [];
        $sym = strtoupper((string) ($coin['symbol'] ?: (isset($hj['symbol']) ? $hj['symbol'] : $id)));
        $q2 = Token::stripNums($sym);
        $name = $coin['name'] ?: (isset($hj['name']) ? (string) $hj['name'] : $id);
        $image = $coin['image'] ?: dig($hj, 'image.small');
        $ctx->end($s, 'ok', count($series) . ' daily prices for ' . $sym);

        // The user's scenario as a source, so the amount and the dates can be cited.
        $src = $L->addSource('Your scenario', '/', ['request' => $q['raw'], 'coin_id' => $id, 'amount_usd' => $amount, 'start' => gmdate('Y-m-d', $start), 'start_ts' => $start, 'cadence' => $q['cadence'], 'amount_given' => $q['amount'] !== null, 'start_given' => $q['start'] !== null]);
        $f = [];
        $f['amount'] = $L->add($src, 'Amount per purchase', $amount, 'usd', 'amount_usd');
        $f['start'] = $L->add($src, 'Start date', $start, 'time', 'start_ts', ['display' => gmdate('M j, Y', $start)]);

        $s = $ctx->begin('score', 'Replaying the lump sum and the ' . $q['cadence'] . ' purchases');
        $tc = $r['tok']['call'];
        $n = count($series);
        $p0 = $series[0];
        $pN = $series[$n - 1];
        $f['p0'] = $L->add($tc, $sym . ' price on the start date', $p0['p'], 'usd', 'prices.' . $p0['i'] . '.1');
        $f['pN'] = $L->add($tc, $sym . ' latest daily price', $pN['p'], 'usd', 'prices.' . $pN['i'] . '.1');
        $f['tN'] = $L->add($tc, 'Date of the latest daily price', $pN['t'], 'time', 'prices.' . $pN['i'] . '.0', ['display' => gmdate('M j, Y', $pN['t'])]);
        if (in_array('listed', $notes, true)) {
            $f['t0'] = $L->add($tc, $sym . ' first daily price', $p0['t'], 'time', 'prices.' . $p0['i'] . '.0', ['display' => gmdate('M j, Y', $p0['t'])]);
        }
        $units = $amount / $p0['p'];
        $lumpNow = $units * $pN['p'];
        $f['lump_units'] = $L->derive($sym . ' bought with the lump sum', self::r($units), 'amount', 'Amount divided by the start price', [$f['amount'], $f['p0']]);
        $f['lump_now'] = $L->derive('Lump sum value now', round($lumpNow, 2), 'usd', 'Units bought times the latest daily price', [$f['lump_units'], $f['pN']]);
        $f['lump_ret'] = $L->derive('Lump sum return', round(($lumpNow / $amount - 1) * 100, 2), 'pct', 'Value now divided by the amount, minus 1', [$f['lump_now'], $f['amount']]);
        $f['lump_pnl'] = $L->derive('Lump sum gain or loss', round($lumpNow - $amount, 2), 'usd', 'Value now minus the amount', [$f['lump_now'], $f['amount']]);

        // DCA: the full amount on every scheduled date, filled at the first daily price on or after it.
        $buys = [];
        $j = 0;
        for ($k = 0; $k < 2000; $k++) {
            $ts = $q['cadence'] === 'monthly' ? self::addMonths($start, $k) : $start + $k * 7 * 86400;
            if ($ts > $pN['t']) {
                break;
            }
            while ($j < $n && $series[$j]['t'] < $ts - 3600) {
                $j++;
            }
            if ($j >= $n) {
                break;
            }
            if (!$buys || end($buys) !== $j) {
                $buys[] = $j;
            }
        }
        $dcaUnits = 0.0;
        $cum = [];
        foreach ($buys as $b) {
            $dcaUnits += $amount / $series[$b]['p'];
            $cum[$b] = $dcaUnits;
        }
        $nb = count($buys);
        $invested = $nb * $amount;
        $dcaNow = $dcaUnits * $pN['p'];
        $per = $q['cadence'] === 'monthly' ? 'monthly' : 'weekly';
        $f['dca_n'] = $L->derive('Number of ' . $per . ' purchases', $nb, 'count', 'Scheduled dates from the start date to the latest daily price', [$f['start'], $f['tN']], ['call' => $tc, 'path' => 'prices']);
        $f['dca_in'] = $L->derive('DCA total invested', round($invested, 2), 'usd', 'Amount per purchase times the number of purchases', [$f['amount'], $f['dca_n']]);
        $f['dca_units'] = $L->derive($sym . ' accumulated by DCA', self::r($dcaUnits), 'amount', 'Sum of the amount divided by the daily price on each purchase date', [$f['amount']], ['call' => $tc, 'path' => 'prices']);
        $f['dca_avg'] = $L->derive('DCA average cost', $dcaUnits > 0 ? self::r($invested / $dcaUnits) : null, 'usd', 'Total invested divided by units accumulated', [$f['dca_in'], $f['dca_units']]);
        $f['dca_now'] = $L->derive('DCA value now', round($dcaNow, 2), 'usd', 'Units accumulated times the latest daily price', [$f['dca_units'], $f['pN']]);
        $f['dca_ret'] = $L->derive('DCA return', $invested > 0 ? round(($dcaNow / $invested - 1) * 100, 2) : null, 'pct', 'Value now divided by total invested, minus 1', [$f['dca_now'], $f['dca_in']]);
        $f['dca_pnl'] = $L->derive('DCA gain or loss', round($dcaNow - $invested, 2), 'usd', 'Value now minus total invested', [$f['dca_now'], $f['dca_in']]);

        // Benchmarks: the same amount, once, on the same start date.
        $bench = [];
        foreach (['btc' => ['bitcoin', 'Bitcoin', 'BTC'], 'sol' => ['solana', 'Solana', 'SOL']] as $k => $b) {
            if (!isset($r[$k]) || !$r[$k]['ok']) {
                continue;
            }
            $bs = self::daily((array) dig($r[$k]['json'], 'prices', []), $start);
            if (count($bs) < 2) {
                continue;
            }
            $b0 = $bs[0];
            $bN = $bs[count($bs) - 1];
            $bc = $r[$k]['call'];
            $e0 = $L->add($bc, $b[1] . ' price on the start date', $b0['p'], 'usd', 'prices.' . $b0['i'] . '.1');
            $eN = $L->add($bc, $b[1] . ' latest daily price', $bN['p'], 'usd', 'prices.' . $bN['i'] . '.1');
            $now = $amount * $bN['p'] / $b0['p'];
            $eNow = $L->derive('Same amount in ' . $b[1] . ', value now', round($now, 2), 'usd', 'Amount times the latest daily price divided by the start price', [$f['amount'], $e0, $eN]);
            $ret = round(($now / $amount - 1) * 100, 2);
            $bench[$k] = ['name' => $b[1], 'sym' => $b[2], 'e0' => $e0, 'eN' => $eN, 'e_now' => $eNow, 'ret' => $ret, 'e_ret' => $L->derive('Same amount in ' . $b[1] . ', return', $ret, 'pct', 'Value now divided by the amount, minus 1', [$eNow, $f['amount']])];
        }

        // What holding felt like: the deepest fall, the best and worst value of the lump sum, the best and worst week to buy.
        $peak = $series[0];
        $dd = 0.0;
        $ddPeak = $series[0];
        $ddLow = $series[0];
        $hi = $series[0];
        $lo = $series[0];
        foreach ($series as $pt) {
            if ($pt['p'] > $peak['p']) {
                $peak = $pt;
            }
            $x = $pt['p'] / $peak['p'] - 1;
            if ($x < $dd) {
                $dd = $x;
                $ddPeak = $peak;
                $ddLow = $pt;
            }
            $hi = $pt['p'] > $hi['p'] ? $pt : $hi;
            $lo = $pt['p'] < $lo['p'] ? $pt : $lo;
        }
        $f['dd'] = $L->derive($sym . ' maximum drawdown', round($dd * 100, 2), 'pct', 'Largest fall from a running peak in the daily prices over the period', [], ['call' => $tc, 'path' => 'prices']);
        if ($dd < 0) {
            $f['dd_peak_t'] = $L->add($tc, $sym . ' peak before the deepest fall', $ddPeak['t'], 'time', 'prices.' . $ddPeak['i'] . '.0', ['display' => gmdate('M j, Y', $ddPeak['t'])]);
            $f['dd_peak_p'] = $L->add($tc, $sym . ' price at that peak', $ddPeak['p'], 'usd', 'prices.' . $ddPeak['i'] . '.1');
            $f['dd_low_t'] = $L->add($tc, $sym . ' low of the deepest fall', $ddLow['t'], 'time', 'prices.' . $ddLow['i'] . '.0', ['display' => gmdate('M j, Y', $ddLow['t'])]);
            $f['dd_low_p'] = $L->add($tc, $sym . ' price at that low', $ddLow['p'], 'usd', 'prices.' . $ddLow['i'] . '.1');
        }
        $f['hi_t'] = $L->add($tc, $sym . ' highest daily price date', $hi['t'], 'time', 'prices.' . $hi['i'] . '.0', ['display' => gmdate('M j, Y', $hi['t'])]);
        $f['hi_v'] = $L->derive('Lump sum value at its best', round($amount * $hi['p'] / $p0['p'], 2), 'usd', 'Amount times the highest daily price divided by the start price', [$f['amount'], $f['p0']], ['call' => $tc, 'path' => 'prices.' . $hi['i'] . '.1']);
        $f['lo_t'] = $L->add($tc, $sym . ' lowest daily price date', $lo['t'], 'time', 'prices.' . $lo['i'] . '.0', ['display' => gmdate('M j, Y', $lo['t'])]);
        $f['lo_v'] = $L->derive('Lump sum value at its worst', round($amount * $lo['p'] / $p0['p'], 2), 'usd', 'Amount times the lowest daily price divided by the start price', [$f['amount'], $f['p0']], ['call' => $tc, 'path' => 'prices.' . $lo['i'] . '.1']);
        $weeks = [];
        for ($k = 0; $k < $n; $k += 7) {
            $weeks[] = $k;
        }
        $bw = $weeks[0];
        $ww = $weeks[0];
        foreach ($weeks as $k) {
            $bw = $series[$k]['p'] < $series[$bw]['p'] ? $k : $bw;
            $ww = $series[$k]['p'] > $series[$ww]['p'] ? $k : $ww;
        }
        foreach (['best' => $bw, 'worst' => $ww] as $lab => $k) {
            $pt = $series[$k];
            $f[$lab . '_t'] = $L->add($tc, ucfirst($lab) . ' week to have bought', $pt['t'], 'time', 'prices.' . $pt['i'] . '.0', ['display' => gmdate('M j, Y', $pt['t'])]);
            $f[$lab . '_p'] = $L->add($tc, $sym . ' price in the ' . $lab . ' week to have bought', $pt['p'], 'usd', 'prices.' . $pt['i'] . '.1');
            $f[$lab . '_r'] = $L->derive('Return from the ' . $lab . ' week to have bought', round(($pN['p'] / $pt['p'] - 1) * 100, 2), 'pct', 'Latest daily price divided by the price that week, minus 1', [$f[$lab . '_p'], $f['pN']]);
        }

        // Cross-check the start price with the coin's history endpoint.
        $hp = num(dig($hj, 'market_data.current_price.usd'));
        if ($hp !== null && $hp > 0) {
            $f['hist_p'] = $L->add($hist['call'], $sym . ' price on the start date, history endpoint', $hp, 'usd', 'market_data.current_price.usd');
            $f['hist_gap'] = $L->derive('Gap between the two start prices', round(abs($p0['p'] / $hp - 1) * 100, 2), 'pct_abs', 'Chart start price divided by the history price, minus 1, as an absolute value', [$f['p0'], $f['hist_p']]);
        }
        $ctx->end($s, 'ok', $nb . ' ' . $per . ' purchases replayed');

        // Checks.
        $checks = [];
        $lr = (float) $L->v($f['lump_ret']);
        $dr = (float) $L->v($f['dca_ret']);
        $every = $q['cadence'] === 'monthly' ? 'every month' : 'every week';
        $gap = $lr - $dr;
        $checks[] = Risk::check('tm_timing', 'Buying once versus buying regularly', abs($gap) <= self::TIMING_GAP ? 'pass' : 'warn',
            'Buying once returned ' . $L->t($f['lump_ret']) . '. Buying ' . $every . ' returned ' . $L->t($f['dca_ret']) . '. '
            . (abs($gap) <= self::TIMING_GAP
                ? 'The two results are within ⟦' . self::pf(self::TIMING_GAP) . ' percentage points⟧ of each other, so the day you started buying mattered little.'
                : 'They differ by more than ⟦' . self::pf(self::TIMING_GAP) . ' percentage points⟧, so the day you started buying made a big difference. ' . ($gap > 0 ? 'Buying once' : 'Spreading the purchases over time') . ' came out ahead.'),
            [$f['lump_ret'], $f['dca_ret']]);
        if (isset($bench['btc'])) {
            $br = $bench['btc']['ret'];
            $st = $lr >= $br ? 'pass' : ($lr < $br - self::BTC_GAP ? 'fail' : 'warn');
            $checks[] = Risk::check('tm_btc', 'Compared with Bitcoin', $st,
                $q2 . ' bought once returned ' . $L->t($f['lump_ret']) . '. The same money in Bitcoin returned ' . $L->t($bench['btc']['e_ret']) . '. '
                . ($st === 'pass' ? 'It did better than Bitcoin over this time.' : ($st === 'fail' ? 'It did worse than Bitcoin by more than ⟦' . self::pf(self::BTC_GAP) . ' percentage points⟧.' : 'It did worse than Bitcoin, but by less than ⟦' . self::pf(self::BTC_GAP) . ' percentage points⟧.')),
                [$f['lump_ret'], $bench['btc']['e_ret']]);
        } else {
            $checks[] = Risk::check('tm_btc', 'Compared with Bitcoin', 'unknown', $id === 'bitcoin' ? 'This coin is Bitcoin, so there is nothing to compare it with.' : 'CoinGecko gave no Bitcoin prices for this time.', []);
        }
        $ddAbs = abs($dd * 100);
        $st = $ddAbs >= self::DD_FAIL ? 'fail' : ($ddAbs >= self::DD_WARN ? 'warn' : 'pass');
        $checks[] = Risk::check('tm_drawdown', 'Biggest drop while holding', $st, ($dd < 0
            ? 'Holding from the start meant living through a fall (' . $L->t($f['dd']) . ') from a high point, from ' . $L->t($f['dd_peak_p']) . ' on ' . $L->t($f['dd_peak_t']) . ' down to ' . $L->t($f['dd_low_p']) . ' on ' . $L->t($f['dd_low_t']) . '. '
            : 'The price never ended a day below an earlier high. ')
            . ($st === 'fail' ? 'That is a drop of more than ⟦' . self::pf(self::DD_FAIL) . '%⟧, which most people do not hold through.' : ($st === 'warn' ? 'That is a drop of more than ⟦' . self::pf(self::DD_WARN) . '%⟧.' : 'That stays within ⟦' . self::pf(self::DD_WARN) . '%⟧.')),
            [$f['dd']]);

        // Charts and the comparison table.
        $step = max(1, (int) ceil($n / self::MAX_POINTS));
        $lumpPts = [];
        $dcaPts = [];
        $held = 0.0;
        foreach ($series as $k => $pt) {
            if (isset($cum[$k])) {
                $held = $cum[$k];
            }
            if ($k % $step === 0 || $k === $n - 1) {
                $lumpPts[] = [$pt['t'], round($units * $pt['p'], 2)];
                $dcaPts[] = [$pt['t'], round($held * $pt['p'], 2)];
            }
        }
        $tag = ['symbol' => $sym, 'name' => $name, 'image' => $image];
        $rows = [
            [['tok' => ['symbol' => $sym, 'name' => 'Bought once', 'image' => $image]], ['e' => $f['amount']], ['e' => $f['lump_now']], ['chg' => $lr, 'e' => $f['lump_ret']]],
            [['tok' => ['symbol' => $sym, 'name' => 'Bought ' . $every, 'image' => $image]], ['e' => $f['dca_in']], ['e' => $f['dca_now']], ['chg' => $dr, 'e' => $f['dca_ret']]],
        ];
        foreach ($bench as $b) {
            $rows[] = [['tok' => ['symbol' => $b['sym'], 'name' => $b['name'] . ', bought once', 'image' => null]], ['e' => $f['amount']], ['e' => $b['e_now']], ['chg' => $b['ret'], 'e' => $b['e_ret']]];
        }
        $data = [
            'id' => $id, 'symbol' => $sym, 'q' => $q2, 'name' => $name, 'amount' => $amount, 'start' => $start, 'cadence' => $q['cadence'], 'every' => $every,
            'bench' => $bench, 'notes' => $notes, 'dd' => $dd, 'parsed' => ['amount' => $q['amount'] !== null, 'start' => $q['start'] !== null],
            'tables' => [['title' => 'Scenario comparison', 'sub' => 'The same amount per purchase, from the same start date, valued at the latest CoinGecko daily price.', 'cols' => ['Strategy', ['t' => 'Invested', 'num' => true], ['t' => 'Value now', 'num' => true], ['t' => 'Return', 'num' => true]], 'rows' => $rows]],
            'charts' => [
                ['title' => 'Value of the lump sum over time', 'sub' => Format::usd($amount) . ' of ' . $sym . ' bought once, valued at each daily price.', 'points' => $lumpPts, 'label' => 'Value', 'date' => 'M j'],
                ['title' => 'Value of the ' . $per . ' purchases over time', 'sub' => Format::usd($amount) . ' of ' . $sym . ' bought ' . $every . ', valued at each daily price.', 'points' => $dcaPts, 'label' => 'Value', 'date' => 'M j'],
            ],
        ];
        return ['ok' => true, 'subject' => $tag + ['mint' => $coin['mint']], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $q = $d['q'];
        $every = $d['every'];
        $p = [];
        $p[] = '**' . $L->t($f['amount']) . ' of ' . $q . ' bought on ' . $L->t($f['start']) . ' would be worth ' . $L->t($f['lump_now']) . ' today, a return of ' . $L->t($f['lump_ret']) . '.**';
        $p[] = 'Buying ' . $L->t($f['amount']) . ' ' . $every . ' instead would have put in ' . $L->t($f['dca_in']) . ', now worth ' . $L->t($f['dca_now']) . ' (' . $L->t($f['dca_ret']) . '), at an average cost of ' . $L->t($f['dca_avg']) . ' against ' . $L->t($f['p0']) . ' for the single purchase.';
        $bs = [];
        foreach (array_values($d['bench']) as $i => $b) {
            $bs[] = ($i === 0 ? 'Put into ' . $b['name'] . ' once instead, the same money would be worth ' : 'in ' . $b['name'] . ', ') . $L->t($b['e_now']) . ' (' . $L->t($b['e_ret']) . ')';
        }
        if ($bs) {
            $p[] = implode('; ', $bs) . '.';
        }
        if ($d['dd'] < 0) {
            $p[] = 'Along the way the deepest fall of ' . $q . ' from a peak was ' . $L->t($f['dd']) . '.';
        }

        $sections = [];
        $once = [];
        $once[] = '- **Bought once:** ' . $L->t($f['amount']) . ' at ' . $L->t($f['p0']) . ' buys ' . $L->t($f['lump_units']) . ' ' . $q . ', worth ' . $L->t($f['lump_now']) . ' at the latest daily price of ' . $L->t($f['pN']) . ' (' . $L->t($f['tN']) . '); the result is ' . $L->t($f['lump_pnl']) . '.';
        $once[] = '- **Bought ' . $every . ':** ' . $L->t($f['dca_n']) . ' purchases of ' . $L->t($f['amount']) . ' put in ' . $L->t($f['dca_in']) . ' and collect ' . $L->t($f['dca_units']) . ' ' . $q . ' at an average cost of ' . $L->t($f['dca_avg']) . '; worth ' . $L->t($f['dca_now']) . ' now, a result of ' . $L->t($f['dca_pnl']) . '.';
        $sections[] = ['title' => 'Bought once versus bought ' . $every, 'md' => implode("\n", $once)];
        if ($d['bench']) {
            $bl = [];
            foreach ($d['bench'] as $b) {
                $bl[] = '- **' . $b['name'] . ':** ' . $L->t($f['amount']) . ' at ' . $L->t($b['e0']) . ' would be worth ' . $L->t($b['e_now']) . ' at ' . $L->t($b['eN']) . ', a return of ' . $L->t($b['e_ret']) . '.';
            }
            $bl[] = '- **' . $q . ':** ' . $L->t($f['lump_ret']) . ' over the same period.';
            $sections[] = ['title' => 'Against ' . Token::listJoin(array_column($d['bench'], 'name')), 'md' => implode("\n", $bl)];
        }
        $hl = [];
        if ($d['dd'] < 0) {
            $hl[] = '- Deepest drawdown: ' . $L->t($f['dd']) . ', from ' . $L->t($f['dd_peak_p']) . ' on ' . $L->t($f['dd_peak_t']) . ' to ' . $L->t($f['dd_low_p']) . ' on ' . $L->t($f['dd_low_t']) . '.';
        }
        $hl[] = '- The single purchase was worth ' . $L->t($f['hi_v']) . ' at its best, on ' . $L->t($f['hi_t']) . ', and ' . $L->t($f['lo_v']) . ' at its worst, on ' . $L->t($f['lo_t']) . '.';
        $hl[] = '- Best week to have bought: ' . $L->t($f['best_t']) . ' at ' . $L->t($f['best_p']) . ', ' . $L->t($f['best_r']) . ' to now.';
        $hl[] = '- Worst week to have bought: ' . $L->t($f['worst_t']) . ' at ' . $L->t($f['worst_p']) . ', ' . $L->t($f['worst_r']) . ' to now.';
        $sections[] = ['title' => 'What holding felt like', 'md' => implode("\n", $hl)];

        $as = [];
        $as[] = '- No fees, slippage, spreads or taxes. Real fills cost a little more.';
        $as[] = '- One CoinGecko price per day from the coin\'s market chart (the 00:00 UTC price, close to the previous day\'s close). Each purchase fills at the first daily price on or after its date.';
        $as[] = '- The regular plan buys the full amount ' . $every . ' from the start date' . ($d['cadence'] === 'monthly' ? ', on the same day of the month' : '') . '. Bitcoin and Solana are bought once, on the same start date, with the same amount.';
        if (!$d['parsed']['amount'] || !$d['parsed']['start']) {
            $as[] = '- Defaults used: ' . implode(' and ', array_filter([!$d['parsed']['amount'] ? 'an amount of ' . $L->t($f['amount']) : null, !$d['parsed']['start'] ? 'a start one year back' : null])) . '.';
        }
        if (in_array('moved', $d['notes'], true)) {
            $as[] = '- The start date was moved back to ⟦' . self::MIN_DAYS . ' days⟧ ago, the shortest window the time machine replays.';
        }
        if (in_array('listed', $d['notes'], true)) {
            $as[] = '- CoinGecko\'s price history for ' . $q . ' begins on ' . $L->t($f['t0']) . ', so the scenario starts there.';
        }
        if (isset($f['hist_p'])) {
            $gap = (float) $L->v($f['hist_gap']);
            $as[] = '- Cross-check: CoinGecko\'s history endpoint gives ' . $L->t($f['hist_p']) . ' for the start date against ' . $L->t($f['p0']) . ' in the chart' . ($gap > self::CROSS_GAP ? ', a gap of ' . $L->t($f['hist_gap']) . ', wider than ⟦' . self::pf(self::CROSS_GAP) . '%⟧, so treat the start price with care.' : '; they agree.');
        }
        $as[] = '- A replay of the past says nothing certain about the future.';
        $sections[] = ['title' => 'Assumptions', 'md' => implode("\n", $as)];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    // CoinGecko coin for a ticker, coin id or Solana mint.
    private static function resolve(Ctx $ctx, string $t): array
    {
        if (is_sol_address($t)) {
            $id = CoinIndex::coin($t, $ctx);
            if (!$id) {
                return ['error' => 'No CoinGecko coin page is linked to the mint ' . short_addr($t) . ', so there is no daily price history to replay.'];
            }
            return ['id' => $id === 'wrapped-solana' ? 'solana' : $id, 'mint' => $t, 'symbol' => null, 'name' => null, 'image' => null];
        }
        $ql = strtolower($t);
        $r = $ctx->cg->get(CoinGecko::sSearch($t));
        $coins = $r['ok'] ? (array) dig($r['json'], 'coins', []) : [];
        $pick = null;
        // Search results come best ranked first, so the first coin that is either the exact ticker with a
        // Solana mint or the exact coin id wins ("bitcoin" is Bitcoin, not a Solana meme with that ticker).
        $tests = [
            function ($c) use ($ql, $ctx) {
                return strtolower((string) $c['id']) === $ql || (strtolower((string) $c['symbol']) === $ql && ($c['id'] === 'solana' || CoinIndex::mint((string) $c['id'], $ctx)));
            },
            function ($c) use ($ql) {
                return strtolower((string) $c['symbol']) === $ql;
            },
            function ($c) use ($ql) {
                return strtolower((string) $c['name']) === $ql;
            },
        ];
        foreach ($tests as $test) {
            foreach ($coins as $c) {
                if (is_array($c) && isset($c['id'], $c['symbol'], $c['name']) && $test($c)) {
                    $pick = $c;
                    break 2;
                }
            }
        }
        if (!$pick) {
            $shown = mb_substr(preg_replace('/[^A-Za-z0-9 \-]/', '', $t), 0, 40);
            return ['error' => 'CoinGecko has no coin called ' . $shown . '. Try its ticker, its CoinGecko id or its Solana mint.'];
        }
        return [
            'id' => (string) $pick['id'],
            'mint' => CoinIndex::mint((string) $pick['id'], $ctx),
            'symbol' => strtoupper((string) $pick['symbol']),
            'name' => (string) $pick['name'],
            'image' => !empty($pick['large']) ? $pick['large'] : (!empty($pick['thumb']) ? $pick['thumb'] : null),
        ];
    }

    private static function histSpec(string $id, int $ts): array
    {
        return ['path' => '/coins/' . rawurlencode($id) . '/history', 'params' => ['date' => gmdate('d-m-Y', $ts), 'localization' => 'false'], 'ttl' => 86400, 'label' => 'Coin price on the start date (history)', 'docs' => 'coins-id-history'];
    }

    // One point per UTC day from the start date: the first price of each day, with its index in the response.
    private static function daily(array $prices, int $start): array
    {
        $out = [];
        $seen = [];
        foreach ($prices as $i => $pt) {
            if (!is_array($pt) || !isset($pt[0], $pt[1])) {
                continue;
            }
            $t = (int) floor($pt[0] / 1000);
            $p = num($pt[1]);
            if ($t < $start || $p === null || $p <= 0) {
                continue;
            }
            $day = gmdate('Y-m-d', $t);
            if (isset($seen[$day])) {
                continue;
            }
            $seen[$day] = true;
            $out[] = ['t' => $t, 'p' => (float) $p, 'i' => $i];
        }
        return $out;
    }

    private static function addMonths(int $ts, int $k): int
    {
        $y = (int) gmdate('Y', $ts);
        $m = (int) gmdate('n', $ts) + $k;
        $d = (int) gmdate('j', $ts);
        $y += (int) floor(($m - 1) / 12);
        $m = (($m - 1) % 12 + 12) % 12 + 1;
        $last = (int) gmdate('t', gmmktime(0, 0, 0, $m, 1, $y));
        return gmmktime(0, 0, 0, $m, min($d, $last), $y);
    }

    // Enough significant digits for tiny prices and large unit counts.
    private static function r(float $v): float
    {
        if ($v == 0.0) {
            return 0.0;
        }
        $dec = 6 - (int) floor(log10(abs($v)));
        return round($v, max(0, min(14, $dec)));
    }

    private static function pf(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1), '0'), '.');
    }
}
