<?php
namespace Proofhound;

// Grounding check. Finds every figure in a piece of prose and requires it to
// match an evidence value cited in the same sentence (or, failing that, any
// value in the ledger, which is then counted as uncited). Anything else is flagged.
class Verifier
{
    const MONTHS = 'Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec';

    public static function check(string $text, Ledger $L, array $context = []): array
    {
        $ev = $L->evidence();
        $total = 0;
        $grounded = 0;
        $uncited = 0;
        $flagged = [];
        $badIds = [];

        // Policy values and quoted headlines are not data claims.
        $text = preg_replace('/⟦[^⟧]*⟧/u', ' ', $text);
        $text = preg_replace('/⟪[^⟫]*⟫/u', ' ', $text);
        $text = str_replace(['**', '__'], '', $text);
        // Dates, times and "x/100" style scores.
        $text = preg_replace('/\b\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?Z?)?/', ' ', $text);
        $text = preg_replace('/\b\d{1,2}:\d{2}(?::\d{2})?\b/', ' ', $text);
        $text = preg_replace('/\b(?:' . self::MONTHS . ')[a-z]*\.?\s+\d{1,2}(?:,\s*\d{4})?\b/', ' ', $text);
        $text = preg_replace('/(?<=\d)\s*(?:\/|out of)\s*100\b/', '', $text);

        $sentences = preg_split('/(?<=[.!?;:])\s+(?=[^a-z])|\n+/u', $text);
        foreach ($sentences as $sent) {
            $sent = trim($sent);
            if ($sent === '') {
                continue;
            }
            // Citations with their offsets, then blank them out so their digits are not read as figures.
            $cites = [];
            if (preg_match_all('/\[((?:E\d+)(?:\s*,\s*E\d+)*)\]/', $sent, $cm, PREG_OFFSET_CAPTURE)) {
                foreach ($cm[1] as $i => $grp) {
                    foreach (preg_split('/\s*,\s*/', $grp[0]) as $id) {
                        $cites[] = ['id' => $id, 'pos' => $cm[0][$i][1]];
                        if (!isset($ev[$id])) {
                            $badIds[$id] = true;
                        }
                    }
                }
            }
            $scan = preg_replace_callback('/\[(?:E\d+)(?:\s*,\s*E\d+)*\]/', function ($m) {
                return str_repeat(' ', strlen($m[0]));
            }, $sent);

            if (!preg_match_all('/(\$?)(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?\s?(%|[KMBT](?![A-Za-z0-9])|x(?![A-Za-z0-9]))?/u', $scan, $nm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }
            foreach ($nm as $n) {
                $start = $n[0][1];
                $raw = $n[0][0];
                $int = str_replace(',', '', $n[2][0]);
                $dec = isset($n[3]) && $n[3][1] >= 0 ? $n[3][0] : '';
                $suffix = isset($n[4]) && $n[4][1] >= 0 ? $n[4][0] : '';
                $before = substr($scan, max(0, $start - 12), min(12, $start));
                // What directly touches the figure (no space) decides whether it is part of a word or window.
                $after = substr($scan, $start + strlen(rtrim($raw)), 14);
                // Part of a word, hash, address or hyphenated name.
                if (preg_match('/[A-Za-z0-9_\/\.]$|[A-Za-z0-9]-$/', $before)) {
                    continue;
                }
                if ($suffix === '' && preg_match('/^[A-Za-z]/', $after) && !preg_match('/^(?:SOL|bps|holders?|days?|hours?|minutes?|pools?|checks?|buys?|sells?|wallets?|trades?|tokens?|peers?|positions?|of)\b/', $after)) {
                    // 24h, 7d, 2nd, 9WzD... are windows or identifiers, not figures.
                    continue;
                }
                // The head of a shortened address such as "89x8...wYkP".
                if (strpos($after, "\u{2026}") === 0) {
                    continue;
                }
                if (preg_match('/\btop\s*$/i', $before)) {
                    continue;
                }
                if ($n[1][0] === '' && $dec === '' && $suffix === '' && strlen($int) === 4 && (int) $int >= 1990 && (int) $int <= 2100) {
                    continue; // a year
                }
                $value = (float) ($int . $dec);
                $scale = ['K' => 1e3, 'M' => 1e6, 'B' => 1e9, 'T' => 1e12];
                $mult = isset($scale[$suffix]) ? $scale[$suffix] : 1;
                $value *= $mult;
                $places = $dec === '' ? 0 : strlen($dec) - 1;
                $resolution = pow(10, -$places) * $mult;
                $kind = $n[1][0] === '$' ? 'usd' : ($suffix === '%' ? 'pct' : ($suffix === 'x' ? 'ratio' : 'plain'));
                $unitWord = '';
                if (preg_match('/^\s*(days?|hours?|minutes?)\b/', $after, $um)) {
                    $unitWord = rtrim($um[1], 's');
                }
                foreach ($context as $skipNum) {
                    if (abs($value - (float) $skipNum) < 1e-9) {
                        continue 2;
                    }
                }
                $total++;
                // Citations after the figure come first, nearest first; then the rest of the sentence.
                $cands = [];
                foreach ($cites as $c) {
                    if ($c['pos'] >= $start) {
                        $cands[] = $c['id'];
                    }
                }
                foreach (array_reverse($cites) as $c) {
                    if ($c['pos'] < $start) {
                        $cands[] = $c['id'];
                    }
                }
                $ok = false;
                foreach ($cands as $id) {
                    if (isset($ev[$id]) && self::matches($value, $resolution, $unitWord, $kind, $ev[$id])) {
                        $ok = true;
                        break;
                    }
                }
                if ($ok) {
                    $grounded++;
                    continue;
                }
                if ($cites) {
                    // The sentence cites evidence, but not evidence that holds this figure: a miscitation.
                    $flagged[] = ['figure' => trim($raw), 'sentence' => mb_substr($sent, 0, 220), 'reason' => 'miscited'];
                    continue;
                }
                foreach ($ev as $e) {
                    if (self::matches($value, $resolution, $unitWord, $kind, $e)) {
                        $ok = true;
                        break;
                    }
                }
                if ($ok) {
                    $grounded++;
                    $uncited++;
                    continue;
                }
                $flagged[] = ['figure' => trim($raw), 'sentence' => mb_substr($sent, 0, 220)];
            }
        }
        foreach (array_keys($badIds) as $id) {
            $flagged[] = ['figure' => '[' . $id . ']', 'sentence' => 'Cites evidence that does not exist.'];
        }
        return [
            'total' => $total,
            'grounded' => $grounded,
            'uncited' => $uncited,
            'flagged' => $flagged,
            'ok' => !$flagged,
        ];
    }

    // Directional calls a written answer may not make. The agents give readings, not signals: "above its twenty
    // day average" is a reading, "bullish" or "a buy signal" is a call. Returns the phrases found, lower case.
    // Negated uses such as "not a signal to sell" or "no buy signal" are allowed: the agents' own memos say that.
    public static function directional(string $text): array
    {
        $t = mb_strtolower(str_replace(["\u{2019}", '**'], ["'", ''], $text));
        $sig = '(?:(?:strong|clear)\s+)?(?:(?:buy|sell|buying|selling|bullish|bearish|entry|exit)\s+signals?|signals?\s+to\s+(?:buy|sell))';
        $t = preg_replace('/\b(?:not|no|never|nor|without|isn\'t|aren\'t)\s+(?:a\s+|any\s+)?' . $sig . '/', ' ', $t);
        $re = '/\b(?:bullish(?:ly|ness)?|bearish(?:ly|ness)?|(?:bull|bear)\s+(?:case|run|trend|signals?|momentum|flag)'
            . '|' . $sig . '|strong\s+(?:buy|sell)\b|(?:good|great|right|best|ideal)\s+time\s+to\s+(?:buy|sell)|buy\s+the\s+dip)/';
        if (!preg_match_all($re, $t, $m)) {
            return [];
        }
        return array_values(array_unique(array_map(function ($x) {
            return preg_replace('/\s+/', ' ', $x);
        }, $m[0])));
    }

    // A figure only matches evidence of a compatible unit: dollars to USD values,
    // percentages to percentages, multiples to ratios, plain numbers to everything else.
    private static function matches(float $value, float $resolution, string $unitWord, string $kind, array $e): bool
    {
        $v = num($e['value']);
        if ($v === null) {
            return false;
        }
        $u = $e['unit'];
        $isUsd = $u === 'usd' || $u === 'usd_c';
        $isPct = $u === 'pct' || $u === 'pct_abs';
        if (($kind === 'usd') !== $isUsd || ($kind === 'pct') !== $isPct || ($kind === 'ratio' && $u !== 'ratio')) {
            return false;
        }
        $v = abs((float) $v);
        $x = abs($value);
        if ($e['unit'] === 'hours') {
            if ($unitWord === 'day') {
                $x *= 24;
                $resolution *= 24;
            } elseif ($unitWord === 'minute') {
                $x /= 60;
                $resolution /= 60;
            }
        }
        $tol = max($resolution * 0.51, $v * 0.004, 1e-15);
        return abs($x - $v) <= $tol;
    }
}
