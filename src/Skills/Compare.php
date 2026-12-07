<?php
namespace Proofhound\Skills;

use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Resolver;

// Head-to-head comparison of two or three Solana tokens. Each token gets the
// due-diligence collector in "light" mode; every figure stays in one ledger,
// prefixed with the token's symbol.
class Compare
{
    // [key in Token $f, label, which side wins ('low' or 'high'), unit hint]
    const METRICS = [
        ['risk', 'Risk score', 'low'],
        ['liq', 'DEX liquidity', 'high'],
        ['vol24', '24h DEX volume', 'high'],
        ['mcap', 'Market cap', 'high'],
        ['top10', 'Top 10 holders share', 'low'],
        ['holders', 'Holders', 'high'],
        ['gt_score', 'Trust score', 'high'],
        ['q_round', 'Round-trip cost (1 SOL)', 'low'],
        ['q_impact', 'Price impact (1 SOL)', 'low'],
        ['chg7d', '7d price change', 'high'],
    ];

    public static function terms(string $q): array
    {
        $parts = preg_split('/\s*(?:\bvs\.?\b|\bversus\b|\bagainst\b|\bor\b|,|&|\band\b)\s*/i', preg_replace('/^\s*(compare|which is (safer|better)[:,]?)\s*/i', '', $q));
        $out = [];
        foreach ($parts as $p) {
            $addr = Resolver::extractAddress($p);
            if ($addr) {
                $out[] = $addr;
                continue;
            }
            $t = Resolver::terms($p);
            if ($t) {
                $out[] = $t[0];
            }
        }
        return array_slice(array_values(array_unique($out)), 0, 3);
    }

    public static function collect(Ctx $ctx, array $targets): array
    {
        $L = $ctx->L;
        $tokens = [];
        foreach ($targets as $i => $t) {
            $label = $t['symbol'] ? strtoupper(str_replace('$', '', $t['symbol'])) : short_addr($t['mint']);
            $L->prefix = $label . ': ';
            $ctx->tag = $label;
            $T = Token::collect($ctx, $t['mint'], ['light' => true]);
            $L->prefix = '';
            $ctx->tag = '';
            if (!$T['ok']) {
                return ['ok' => false, 'error' => 'No CoinGecko data for ' . $label . ': ' . $T['error']];
            }
            $T['f']['risk'] = $T['risk']['e']['score'];
            if (empty($T['f']['mcap']) || !$L->has($T['f']['mcap'])) {
                $T['f']['mcap'] = isset($T['f']['cg_mcap']) ? $T['f']['cg_mcap'] : null;
            } elseif (isset($T['f']['cg_mcap']) && $L->has($T['f']['cg_mcap'])) {
                $T['f']['mcap'] = $T['f']['cg_mcap'];
            }
            $T['label'] = $label;
            $tokens[] = $T;
        }

        $s = $ctx->begin('score', 'Comparing ' . count($tokens) . ' tokens metric by metric');
        $rows = [];
        $wins = array_fill(0, count($tokens), 0);
        $decided = 0;
        foreach (self::METRICS as $m) {
            $cells = [];
            $best = null;
            $bestVal = null;
            $all = true;
            foreach ($tokens as $i => $T) {
                $e = isset($T['f'][$m[0]]) ? $T['f'][$m[0]] : null;
                $v = $L->has($e) ? num($L->v($e)) : null;
                $cells[] = ['e' => $L->has($e) ? $e : null, 'v' => $v];
                if ($v === null) {
                    $all = false;
                    continue;
                }
                if ($bestVal === null || ($m[2] === 'low' ? $v < $bestVal : $v > $bestVal)) {
                    $bestVal = $v;
                    $best = $i;
                }
            }
            $tie = false;
            if ($best !== null) {
                foreach ($cells as $i => $c) {
                    if ($i !== $best && $c['v'] !== null && abs($c['v'] - $bestVal) < 1e-12) {
                        $tie = true;
                    }
                }
            }
            $winner = ($all && !$tie) ? $best : null;
            if ($winner !== null) {
                $wins[$winner]++;
                $decided++;
            }
            $rows[] = ['label' => $m[1], 'better' => $m[2], 'cells' => $cells, 'winner' => $winner];
        }
        $f = [];
        foreach ($tokens as $i => $T) {
            $f['wins' . $i] = $L->derive($T['label'] . ': metrics won', $wins[$i], 'count', 'Rows where this token has the safer or stronger value', []);
        }
        $f['decided'] = $L->derive('Metrics with a clear winner', $decided, 'count', 'Rows where every token had data and there was no tie', []);
        // Safer = lowest risk score; ties broken by wins.
        $order = array_keys($tokens);
        usort($order, function ($a, $b) use ($tokens, $wins) {
            $ra = $tokens[$a]['risk']['score'];
            $rb = $tokens[$b]['risk']['score'];
            return $ra === $rb ? $wins[$b] <=> $wins[$a] : $ra <=> $rb;
        });
        $ctx->end($s, 'ok', $tokens[$order[0]]['label'] . ' comes out safer');

        $names = array_map(function ($T) {
            return $T['label'];
        }, $tokens);
        return [
            'ok' => true,
            'subject' => ['name' => implode(' vs ', $names), 'symbol' => implode(' vs ', $names), 'image' => $tokens[0]['subject']['image'], 'mint' => null, 'mints' => array_map(function ($T) {
                return $T['subject']['mint'];
            }, $tokens)],
            'f' => $f,
            'data' => [
                'tokens' => array_map(function ($T) {
                    return ['label' => $T['label'], 'name' => $T['subject']['name'], 'mint' => $T['subject']['mint'], 'image' => $T['subject']['image'], 'level' => $T['risk']['level'], 'score' => $T['risk']['score'], 'fails' => $T['risk']['fails'], 'warns' => $T['risk']['warns'], 'checks' => $T['checks'], 'risk_e' => $T['risk']['e']['score']];
                }, $tokens),
                'rows' => $rows,
                'order' => $order,
                'wins' => $wins,
            ],
            'checks' => [],
            'risk' => null,
        ];
    }

    public static function memo(array $C, Ledger $L): array
    {
        $d = $C['data'];
        $tk = $d['tokens'];
        $safe = $tk[$d['order'][0]];
        $other = $tk[$d['order'][1]];
        $f = $C['f'];
        $p = [];
        if ((int) $safe['score'] === (int) $other['score']) {
            $p[] = '**' . Token::stripNums($safe['label']) . ' edges ahead.** It shares a risk score of ' . $L->t($safe['risk_e']) . ' with ' . Token::stripNums($other['label']) . ' (' . $L->t($other['risk_e']) . ') and wins more of the metrics below.';
        } else {
            $p[] = '**' . Token::stripNums($safe['label']) . ' comes out safer.** Its risk score is ' . $L->t($safe['risk_e']) . ' (' . $safe['level'] . ') against ' . $L->t($other['risk_e']) . ' for ' . Token::stripNums($other['label']) . ' (' . $other['level'] . ').';
        }
        $wins = [];
        foreach ($tk as $i => $t) {
            $wins[] = Token::stripNums($t['label']) . ' wins ' . $L->t($f['wins' . $i]);
        }
        $p[] = 'Of ' . $L->t($f['decided']) . ' metrics with a clear winner, ' . Token::listJoin($wins) . '.';
        $sections = [];
        $lines = [];
        foreach ($d['rows'] as $row) {
            $vals = [];
            foreach ($row['cells'] as $i => $c) {
                $vals[] = Token::stripNums($tk[$i]['label']) . ' ' . ($c['e'] ? $L->t($c['e']) : 'n/a');
            }
            $lines[] = '- **' . $row['label'] . '** (' . ($row['better'] === 'low' ? 'lower is better' : 'higher is better') . '): ' . implode(', ', $vals) . ($row['winner'] !== null ? '. Edge: ' . Token::stripNums($tk[$row['winner']]['label']) . '.' : '. No clear edge.');
        }
        $sections[] = ['title' => 'Metric by metric', 'md' => implode("\n", $lines)];
        $flags = [];
        foreach ($tk as $t) {
            foreach ($t['checks'] as $c) {
                if ($c['status'] === 'fail') {
                    $flags[] = '- **' . Token::stripNums($t['label']) . ', ' . label_lc($c['label']) . ':** ' . $c['detail'];
                }
            }
        }
        if ($flags) {
            $sections[] = ['title' => 'Failed checks', 'md' => implode("\n", $flags)];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }
}
