<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// Network check: is Solana busy right now, and what does a swap cost in dollars? Reads the
// network's own performance samples (transactions and blocks per minute) from Solana mainnet RPC,
// a priority fee estimate for transactions that touch Jupiter and the busiest SOL to USDC pool
// on CoinGecko, the current epoch, and the SOL price from CoinGecko to turn fees into dollars.
// The latest ten minutes are compared with the last two hours, so "busy" means busy for today.
class Network
{
    const SAMPLES = 120;     // one-minute performance samples read (two hours)
    const RECENT = 10;       // samples that count as "now"
    const ROWS = 15;         // samples shown in the table
    const SWAP_CU = 200000;  // compute units of a typical Jupiter swap
    const BASE_LAMPORTS = 5000; // base fee per signature
    const JUPITER = 'JUP6LkbZbjS1jKKwapdHNy74zcZ3tLUZoi5QNyVTaV4';
    const SLOWER = 25.0;     // percent: blocks this much slower than the two-hour average is a warning
    const QUIETER = 40.0;    // percent: transactions this much below the two-hour average is a warning
    const COSTLY = 0.05;     // dollars: a medium priority swap above this means fees are high

    public static function meta(): array
    {
        return [
            'kind' => 'network',
            'label' => 'Network check',
            'cmd' => 'network',
            'emoji' => "\u{1F310}",
            'mcp' => 'solana_network',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(?:network check|(?:is )?solana (?:network )?(?:busy|congested|down|slow|status|health)|network (?:status|health|congestion|fees?)|priority fees?|gas fees?|tx fees?|transaction fees?|tps)\b/',
            'plan' => 'Plan: read Solana\'s recent performance samples, a priority fee estimate for a Jupiter swap and the current epoch from Solana mainnet, and the SOL price from CoinGecko to show what a swap costs in dollars.',
            'blurb' => 'Is Solana busy right now? Transactions per second, block speed against the last two hours, and what a swap costs in dollars at each priority level.',
            'every' => null,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        return 'Network check, ' . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        // CoinGecko first: the SOL price, and the busiest SOL to USDC pool to estimate fees on.
        $s = $ctx->begin('fetch', 'Reading the SOL price and the busiest SOL pools from CoinGecko');
        $cg = $ctx->cg->batch([
            'price' => ['label' => 'SOL price'] + CoinGecko::sSimplePrice(['solana']),
            'pools' => ['path' => '/onchain/networks/solana/pools', 'params' => ['page' => 1, 'include' => 'dex', 'sort' => 'h24_volume_usd_desc'], 'ttl' => 300, 'label' => 'Solana pools with the most 24h volume', 'docs' => 'top-pools-network'],
        ]);
        $solUsd = $cg['price']['ok'] ? num(dig($cg['price']['json'], 'solana.usd')) : null;
        $f['sol_usd'] = $L->add($cg['price']['ok'] ? $cg['price']['call'] : null, 'SOL price', $solUsd, 'usd', 'solana.usd');
        $pool = null;
        if ($cg['pools']['ok']) {
            foreach ((array) dig($cg['pools']['json'], 'data', []) as $i => $p) {
                $nm = strtoupper((string) dig($p, 'attributes.name', ''));
                if (in_array($nm, ['SOL / USDC', 'USDC / SOL', 'WSOL / USDC'], true) && is_sol_address((string) dig($p, 'attributes.address', ''))) {
                    $pool = ['i' => $i, 'address' => (string) dig($p, 'attributes.address'), 'name' => (string) dig($p, 'attributes.name'), 'dex' => (string) dig($p, 'relationships.dex.data.id', '')];
                    break;
                }
            }
        }
        $ctx->end($s, $solUsd !== null ? 'ok' : 'warn', ($solUsd !== null ? 'SOL ' . Format::usd($solUsd) : 'No SOL price') . ($pool ? '; busiest SOL to USDC pool on ' . $pool['dex'] : ''));

        // Solana mainnet: performance, fees and the epoch.
        $s = $ctx->begin('fetch', 'Reading block speed, transactions and priority fees from Solana mainnet');
        $keys = $pool ? [$pool['address'], self::JUPITER] : [self::JUPITER];
        $helius = (bool) env('HELIUS_API_KEY');
        $specs = [
            'perf' => ['method' => 'getRecentPerformanceSamples', 'params' => [self::SAMPLES], 'label' => 'Recent performance samples (one per minute)'],
            'epoch' => ['method' => 'getEpochInfo', 'params' => [], 'label' => 'Current epoch'],
        ];
        if ($helius) {
            $specs['est'] = ['method' => 'getPriorityFeeEstimate', 'params' => [['accountKeys' => $keys, 'options' => ['includeAllPriorityFeeLevels' => true]]], 'label' => 'Priority fee estimate for a Jupiter swap (Helius)', 'docs' => 'https://www.helius.dev/docs/api-reference/priority-fee/getpriorityfeeestimate'];
        } else {
            $specs['recent'] = ['method' => 'getRecentPrioritizationFees', 'params' => [$keys], 'label' => 'Lowest priority fee per recent block, Jupiter swaps'];
        }
        $r = $ctx->sol->batch($specs);
        if (!$r['perf']['ok']) {
            $ctx->end($s, 'error', 'No performance samples: ' . $r['perf']['error']);
            return ['ok' => false, 'error' => 'Solana mainnet did not return its performance samples: ' . $r['perf']['error']];
        }
        $pc = $r['perf']['call'];
        $samples = [];
        foreach ((array) $r['perf']['result'] as $i => $x) {
            if (is_array($x) && !empty($x['numSlots']) && !empty($x['samplePeriodSecs'])) {
                $samples[] = ['i' => $i, 'slot' => (int) $x['slot'], 'tx' => (int) $x['numTransactions'], 'slots' => (int) $x['numSlots'], 'secs' => (int) $x['samplePeriodSecs']];
            }
        }
        $ns = count($samples);
        $answered = 0;
        foreach ($r as $x) {
            $answered += $x['ok'] ? 1 : 0;
        }
        $ctx->end($s, $ns ? 'ok' : 'error', $ns . ' one-minute samples; ' . $answered . ' of ' . count($r) . ' RPC calls answered');
        if ($ns < 2) {
            return ['ok' => false, 'error' => 'Solana mainnet returned too few performance samples to read the network.'];
        }

        // Speed and activity: the latest minutes against the whole window (samples come newest first).
        $agg = function (array $list) {
            $tx = 0;
            $secs = 0;
            $slots = 0;
            foreach ($list as $x) {
                $tx += $x['tx'];
                $secs += $x['secs'];
                $slots += $x['slots'];
            }
            return ['tps' => $secs ? $tx / $secs : null, 'ms' => $slots ? $secs / $slots * 1000 : null, 'secs' => $secs];
        };
        $nr = min(self::RECENT, $ns);
        $a = $agg(array_slice($samples, 0, $nr));
        $b = $agg($samples);
        $winH = round($b['secs'] / 3600, 2);
        $recentPath = ['call' => $pc, 'path' => '[0..' . ($nr - 1) . ']'];
        $allPath = ['call' => $pc, 'path' => '[*]'];
        $f['minutes'] = $L->derive('Minutes in the latest window', round($a['secs'] / 60), 'count', 'Sum of samplePeriodSecs over the newest ' . $nr . ' samples, in minutes', [], $recentPath);
        $f['window'] = $L->derive('Time covered by the samples', $winH, 'hours', 'Sum of samplePeriodSecs over all samples, in hours', [], $allPath);
        $f['tps_now'] = $L->derive('Transactions per second, latest minutes', round($a['tps']), 'count', 'Sum of numTransactions divided by the sum of samplePeriodSecs, newest ' . $nr . ' samples', [], $recentPath);
        $f['tps_base'] = $L->derive('Transactions per second, whole window', round($b['tps']), 'count', 'Sum of numTransactions divided by the sum of samplePeriodSecs, all samples', [], $allPath);
        $f['ms_now'] = $L->derive('Time per block, latest minutes', round($a['ms']), 'count', 'Sum of samplePeriodSecs divided by the sum of numSlots, newest ' . $nr . ' samples, in milliseconds', [], $recentPath + ['display' => number_format(round($a['ms'])) . ' ms']);
        $f['ms_base'] = $L->derive('Time per block, whole window', round($b['ms']), 'count', 'Sum of samplePeriodSecs divided by the sum of numSlots, all samples, in milliseconds', [], $allPath + ['display' => number_format(round($b['ms'])) . ' ms']);
        $f['tps_chg'] = $L->derive('Transactions per second against the window', round(($a['tps'] / $b['tps'] - 1) * 100, 1), 'pct', 'Latest rate divided by the whole-window rate, minus 1', [$f['tps_now'], $f['tps_base']]);
        $f['ms_chg'] = $L->derive('Time per block against the window', round(($a['ms'] / $b['ms'] - 1) * 100, 1), 'pct', 'Latest time per block divided by the whole-window time per block, minus 1', [$f['ms_now'], $f['ms_base']]);

        // Fees: a priority fee estimate in micro-lamports per compute unit, turned into SOL and dollars.
        $levels = [];
        $feeSource = null;
        if (isset($r['est']) && $r['est']['ok'] && is_array(dig($r['est']['result'], 'priorityFeeLevels'))) {
            $fc = $r['est']['call'];
            $feeSource = 'estimate';
            foreach (['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'veryHigh' => 'Very high'] as $k => $lab) {
                $v = num(dig($r['est']['result'], 'priorityFeeLevels.' . $k));
                if ($v !== null) {
                    $levels[$k] = ['label' => $lab, 'e' => $L->add($fc, 'Priority fee, ' . strtolower($lab) . ' level (micro-lamports per compute unit)', $v, 'count', 'priorityFeeLevels.' . $k)];
                }
            }
        } elseif (isset($r['recent']) && $r['recent']['ok']) {
            $fc = $r['recent']['call'];
            $feeSource = 'recent';
            $fees = [];
            foreach ((array) $r['recent']['result'] as $x) {
                if (isset($x['prioritizationFee']) && is_numeric($x['prioritizationFee'])) {
                    $fees[] = (float) $x['prioritizationFee'];
                }
            }
            sort($fees);
            $nf = count($fees);
            if ($nf) {
                foreach (['medium' => [0.5, 'Medium', 'Median'], 'high' => [0.75, 'High', '75th percentile'], 'veryHigh' => [0.9, 'Very high', '90th percentile']] as $k => $q) {
                    $levels[$k] = ['label' => $q[1], 'e' => $L->derive('Priority fee, ' . strtolower($q[1]) . ' level (micro-lamports per compute unit)', $fees[min($nf - 1, (int) floor($nf * $q[0]))], 'count', $q[2] . ' of the lowest fee paid in each of the last ' . $nf . ' blocks', [], ['call' => $fc, 'path' => '[*].prioritizationFee'])];
                }
            }
        }
        $f['base_sol'] = $L->derive('Base fee per transaction', self::BASE_LAMPORTS / 1e9, 'sol', 'The fixed fee of ' . self::BASE_LAMPORTS . ' lamports for one signature, in SOL (one SOL is a billion lamports)', []);
        if ($L->has($f['sol_usd'])) {
            $f['base_usd'] = $L->derive('Base fee per transaction in dollars', self::BASE_LAMPORTS / 1e9 * $solUsd, 'usd', 'Base fee in SOL times the SOL price', [$f['base_sol'], $f['sol_usd']]);
        }
        foreach ($levels as $k => $lv) {
            $mu = (float) $L->v($lv['e']);
            $sol = (self::BASE_LAMPORTS + $mu * self::SWAP_CU / 1e6) / 1e9;
            $levels[$k]['sol'] = $L->derive('Swap fee at the ' . strtolower($lv['label']) . ' level', $sol, 'sol', 'Base fee of ' . self::BASE_LAMPORTS . ' lamports plus the priority fee times ' . self::SWAP_CU . ' compute units divided by a million, in SOL', [$lv['e']]);
            $levels[$k]['usd'] = $L->has($f['sol_usd']) ? $L->derive('Swap fee at the ' . strtolower($lv['label']) . ' level in dollars', $sol * $solUsd, 'usd', 'Swap fee in SOL times the SOL price', [$levels[$k]['sol'], $f['sol_usd']]) : null;
        }

        // The epoch: Solana's staking period, about two days.
        if ($r['epoch']['ok']) {
            $ec = $r['epoch']['call'];
            $ei = (array) $r['epoch']['result'];
            $f['epoch'] = $L->add($ec, 'Current epoch', isset($ei['epoch']) ? (int) $ei['epoch'] : null, 'count', 'epoch');
            if (!empty($ei['slotsInEpoch']) && isset($ei['slotIndex'])) {
                $f['epoch_pct'] = $L->derive('Share of the epoch done', round($ei['slotIndex'] / $ei['slotsInEpoch'] * 100, 1), 'pct_abs', 'slotIndex divided by slotsInEpoch', [], ['call' => $ec, 'path' => 'slotIndex']);
                $f['epoch_left'] = $L->derive('Time left in the epoch', round(($ei['slotsInEpoch'] - $ei['slotIndex']) * $b['ms'] / 1000 / 3600, 1), 'hours', 'Slots left in the epoch times the whole-window time per block', [$f['ms_base']], ['call' => $ec, 'path' => 'slotsInEpoch']);
            }
            if (isset($ei['transactionCount'])) {
                $f['tx_total'] = $L->add($ec, 'Transactions since Solana launched', (float) $ei['transactionCount'], 'count', 'transactionCount', ['display' => Format::compactNum((float) $ei['transactionCount'])]);
            }
        }

        // Readings.
        $checks = [];
        $slow = $L->v($f['ms_chg']) > self::SLOWER;
        $checks[] = Risk::check('net_speed', 'Block speed', $slow ? 'warn' : 'pass', 'Over the last ' . $L->t($f['minutes']) . ' minutes a block took ' . $L->t($f['ms_now']) . ', against ' . $L->t($f['ms_base']) . ' over the last ' . $L->t($f['window']) . ' (' . $L->t($f['ms_chg']) . '). ' . ($slow ? 'Blocks are more than ⟦' . self::SLOWER . '%⟧ slower than usual today, which happens when the network is under strain.' : 'Blocks are coming at their usual pace.'), [$f['minutes'], $f['ms_now'], $f['ms_base'], $f['window'], $f['ms_chg']]);
        $quiet = $L->v($f['tps_chg']) < -self::QUIETER;
        $checks[] = Risk::check('net_activity', 'Transactions per second', $quiet ? 'warn' : 'pass', 'Solana handled ' . $L->t($f['tps_now']) . ' transactions per second over the last ' . $L->t($f['minutes']) . ' minutes, against ' . $L->t($f['tps_base']) . ' over the whole window (' . $L->t($f['tps_chg']) . '). ' . ($quiet ? 'A drop of more than ⟦' . self::QUIETER . '%⟧ can mean transactions are not getting through.' : 'Activity is in its normal range for today.'), [$f['tps_now'], $f['tps_base'], $f['tps_chg'], $f['minutes']]);
        $busy = false;
        if (isset($levels['medium']) && $levels['medium']['usd']) {
            $busy = $L->v($levels['medium']['usd']) > self::COSTLY;
            $checks[] = Risk::check('net_fees', 'Cost of a swap', $busy ? 'warn' : 'pass', 'A swap at the medium priority level costs about ' . $L->t($levels['medium']['usd']) . ' (' . $L->t($levels['medium']['sol']) . '). ' . ($busy ? 'That is above ⟦$' . self::COSTLY . '⟧, so fees are high right now.' : 'Fees are low.'), [$levels['medium']['usd'], $levels['medium']['sol']]);
        } else {
            $checks[] = Risk::check('net_fees', 'Cost of a swap', 'unknown', 'No priority fee estimate was available, so the cost of a swap could not be worked out.', []);
        }

        // Table and charts.
        $rows = [];
        foreach (array_slice($samples, 0, self::ROWS) as $k => $x) {
            $eT = $L->derive('Transactions per second, sample ' . ($k + 1), round($x['tx'] / $x['secs']), 'count', 'numTransactions divided by samplePeriodSecs', [], ['call' => $pc, 'path' => '[' . $x['i'] . ']']);
            $eM = $L->derive('Time per block, sample ' . ($k + 1), round($x['secs'] / $x['slots'] * 1000), 'count', 'samplePeriodSecs divided by numSlots, in milliseconds', [], ['call' => $pc, 'path' => '[' . $x['i'] . ']', 'display' => number_format(round($x['secs'] / $x['slots'] * 1000)) . ' ms']);
            $rows[] = [
                ['t' => $k === 0 ? 'Latest minute' : ($k === 1 ? 'One minute earlier' : $k . ' minutes earlier'), 'sub' => 'Slot ' . number_format($x['slot'])],
                ['e' => $eT],
                ['e' => $eM],
                ['t' => number_format($x['slots'])],
            ];
        }
        $tables = [[
            'title' => 'The last minutes on Solana',
            'sub' => 'One row per minute, newest first, from the network\'s own performance samples.',
            'call' => $pc,
            'cols' => ['Minute', ['t' => 'Transactions per second', 'num' => true], ['t' => 'Time per block', 'num' => true], ['t' => 'Blocks', 'num' => true, 'hide' => true]],
            'rows' => $rows,
            'no_credit' => true,
        ]];
        $fr = [];
        foreach (['low', 'medium', 'high', 'veryHigh'] as $k) {
            if (!isset($levels[$k])) {
                continue;
            }
            $lv = $levels[$k];
            $fr[] = [['t' => $lv['label']], ['e' => $lv['e']], ['e' => $lv['sol']], $lv['usd'] ? ['e' => $lv['usd']] : 'n/a'];
        }
        if ($fr) {
            $tables[] = [
                'title' => 'What a swap costs',
                'sub' => 'A typical Jupiter swap uses about ' . number_format(self::SWAP_CU) . ' compute units. The cost is the base fee plus the priority fee, at the SOL price from CoinGecko.',
                'cols' => ['Priority', ['t' => 'Fee per compute unit', 'num' => true], ['t' => 'In SOL', 'num' => true], ['t' => 'In dollars', 'num' => true]],
                'rows' => $fr,
                'no_credit' => true,
            ];
        }
        $tpsPts = [];
        $msPts = [];
        $t = $now;
        foreach ($samples as $x) {
            $tpsPts[] = [$t, round($x['tx'] / $x['secs'])];
            $msPts[] = [$t, round($x['secs'] / $x['slots'] * 1000)];
            $t -= $x['secs'];
        }
        $charts = [
            ['title' => 'Transactions per second', 'sub' => 'One point per minute over the window, newest on the right. Times are approximate.', 'call' => $pc, 'points' => array_reverse($tpsPts), 'label' => 'Transactions per second', 'kind' => 'count', 'date' => 'H:i', 'no_credit' => true],
            ['title' => 'Time per block (milliseconds)', 'sub' => 'Lower is faster. A rising line means blocks are slowing down.', 'call' => $pc, 'points' => array_reverse($msPts), 'label' => 'Milliseconds per block', 'kind' => 'count', 'date' => 'H:i', 'no_credit' => true],
        ];

        $data = [
            'at' => $now,
            'slow' => $slow,
            'quiet' => $quiet,
            'busy' => $busy,
            'fee_source' => $feeSource,
            'pool' => $pool,
            'levels' => array_map(function ($lv) {
                return ['label' => $lv['label'], 'e' => $lv['e'], 'sol' => $lv['sol'], 'usd' => $lv['usd']];
            }, $levels),
            'tables' => $tables,
            'charts' => $charts,
        ];
        return ['ok' => true, 'subject' => ['name' => 'Solana network', 'symbol' => 'SOL', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        $lv = $d['levels'];
        $strained = $d['slow'] || $d['quiet'];
        $p = [];
        if ($strained || $d['busy']) {
            $p[] = '**Solana is busy right now.**';
        } else {
            $p[] = '**Solana is running normally.**';
        }
        $p[] = 'Over the last ' . $t('minutes') . ' minutes it handled ' . $t('tps_now') . ' transactions per second, with a block every ' . $t('ms_now') . ' (' . $t('ms_chg') . ' against the last ' . $t('window') . ').';
        if (isset($lv['medium']) && $lv['medium']['usd']) {
            $p[] = 'A typical swap costs about ' . $L->t($lv['medium']['usd']) . ' at the medium priority level' . (isset($lv['high']) && $lv['high']['usd'] ? ' and ' . $L->t($lv['high']['usd']) . ' at the high level' : '') . ', with SOL at ' . $t('sol_usd') . '.';
        }

        $sections = [];
        if ($lv) {
            $lines = [];
            foreach ($lv as $k => $x) {
                $lines[] = '- **' . $x['label'] . '**: ' . $L->t($x['e']) . ' micro-lamports per compute unit, so a swap costs ' . $L->t($x['sol']) . ($x['usd'] ? ', about ' . $L->t($x['usd']) : '') . '.';
            }
            $intro = $d['fee_source'] === 'estimate'
                ? 'The priority fee is an extra tip that puts your transaction ahead in the queue. These levels are a live estimate for transactions that touch Jupiter' . (!empty($d['pool']) ? ' and the busiest SOL to USDC pool on CoinGecko' : '') . '.'
                : 'The priority fee is an extra tip that puts your transaction ahead in the queue. These levels come from the lowest fee that got into each recent block for Jupiter transactions.';
            $lines[] = '- Every transaction also pays the base fee of ' . $t('base_sol') . ($has('base_usd') ? ' (' . $t('base_usd') . ')' : '') . '.';
            $sections[] = ['title' => 'Priority fees', 'md' => $intro . "\n\n" . implode("\n", $lines)];
        }
        $tips = [
            '- If a swap keeps failing or expiring, raise the priority to the high level in your wallet or on Jupiter. The very high level is for moments when the network is jammed.',
            '- Most wallets and Jupiter set the priority fee for you. Paying more than the very high level rarely helps.',
            '- A failed transaction still pays its fees, so a small priority fee is cheaper than retrying many times.',
        ];
        $sections[] = ['title' => 'If a trade keeps failing', 'md' => implode("\n", $tips)];
        if ($has('epoch')) {
            $md = 'Solana is in epoch ' . $t('epoch');
            if ($has('epoch_pct')) {
                $md .= ', ' . $t('epoch_pct') . ' done, with about ' . $t('epoch_left') . ' left';
            }
            $md .= '. An epoch is the period after which staking rewards are paid.';
            if ($has('tx_total')) {
                $md .= ' The network has processed ' . $t('tx_total') . ' transactions since it launched.';
            }
            $sections[] = ['title' => 'Epoch', 'md' => $md];
        }
        $sections[] = ['title' => 'How to read a network check', 'md' => implode("\n", [
            '- The latest minutes are compared with the last two hours, so busy means busy compared with earlier today.',
            '- Transactions per second count every transaction the network processed, including failed ones.',
            '- Fees in dollars use CoinGecko\'s SOL price. A swap that needs more compute units than usual costs more.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $d = isset($rep['data']) ? $rep['data'] : [];
        if (empty($d['slow']) && empty($d['quiet']) && empty($d['busy'])) {
            return null;
        }
        $why = [];
        if (!empty($d['slow'])) {
            $why[] = 'blocks are slower than usual';
        }
        if (!empty($d['quiet'])) {
            $why[] = 'fewer transactions are getting through';
        }
        if (!empty($d['busy'])) {
            $why[] = 'swap fees are high';
        }
        return 'Network check: Solana is busy right now: ' . Token::listJoin($why) . '. A trade may need a higher priority fee.';
    }
}
