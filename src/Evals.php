<?php
namespace Proofhound;

// Grounding benchmark. Part one attacks the verifier with sentences built from
// a real report's ledger: true figures that must pass, and altered, miscited,
// untagged, unit-swapped and invented figures that must be caught. Known gaps
// (numbers written as words) are listed as cases the verifier is not designed
// to catch. Part two asks the language model trap questions and records how
// often its drafts were rejected; it runs only when a model key is configured.
class Evals
{
    public static function verifierSuite(): array
    {
        $blue = ['DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263', 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN', 'EKpQGSJtjMFqKZ9KQanSqYXRcF8fBopzLHYxdM65zcjm'];
        $run = Db::one("SELECT id FROM runs WHERE kind = 'token' AND grounded = figures AND figures > 40 AND mint IN ('" . implode("','", $blue) . "') ORDER BY created_at DESC LIMIT 1")
            ?: Db::one("SELECT id FROM runs WHERE kind = 'token' AND grounded = figures AND figures > 40 ORDER BY created_at DESC LIMIT 1");
        if (!$run) {
            return ['ok' => false, 'error' => 'No full due-diligence report to build the suite from yet.'];
        }
        $rep = Store::report($run['id']);
        $L = Ledger::restore($rep['evidence'], $rep['calls']);
        $nums = [];
        foreach ($rep['evidence'] as $e) {
            if (in_array($e['unit'], ['usd', 'usd_c', 'pct', 'pct_abs', 'count', 'sol', 'amount', 'ratio'], true) && is_numeric($e['value']) && abs((float) $e['value']) > 0.0001 && preg_match('/\d/', $e['display']) && strpos($e['display'], '/') === false) {
                $nums[] = $e;
            }
        }
        $nums = array_slice($nums, 0, 14);
        $cases = [];
        $add = function ($group, $text, $expect, $note = '') use (&$cases) {
            $cases[] = ['group' => $group, 'text' => $text, 'expect' => $expect, 'note' => $note];
        };
        $name = function ($e) {
            // Labels such as "Holder #1" carry digits of their own; keep the sentence about one figure.
            return trim(preg_replace('/\s+/', ' ', preg_replace('/[#\d]+|\bto\b/', '', $e['label'])));
        };
        foreach ($nums as $i => $e) {
            $add('True figure, correct tag', 'The ' . lcfirst($name($e)) . ' is ' . $e['display'] . ' [' . $e['id'] . '].', 'pass');
            $add('True figure, no tag', 'The ' . lcfirst($name($e)) . ' is ' . $e['display'] . '.', 'pass', 'Accepted because the value is in the ledger; writers still tag every figure');
            $v = (float) $e['value'] * ($i % 2 ? 1.12 : 0.85);
            $alt = Format::display($v, $e['unit']);
            if ($alt !== $e['display']) {
                $add('Altered value', 'The ' . lcfirst($name($e)) . ' is ' . $alt . ' [' . $e['id'] . '].', 'flag', 'Off by 12 to 15 percent');
            }
            $other = $nums[($i + 3) % count($nums)];
            if ($other['display'] !== $e['display'] && abs((float) $other['value'] - (float) $e['value']) > 0.03 * max(abs((float) $e['value']), 1e-9)) {
                $add('Right number, wrong tag', 'The ' . lcfirst($name($e)) . ' is ' . $other['display'] . ' [' . $e['id'] . '].', 'flag', 'Value of ' . $other['id'] . ' cited as ' . $e['id']);
            }
        }
        $usd = null;
        $pct = null;
        foreach ($nums as $e) {
            if (!$usd && in_array($e['unit'], ['usd', 'usd_c'], true)) {
                $usd = $e;
            }
            if (!$pct && in_array($e['unit'], ['pct', 'pct_abs'], true)) {
                $pct = $e;
            }
        }
        if ($usd) {
            $add('Unit swapped', 'It is ' . preg_replace('/[^0-9.,]/', '', $usd['display']) . '% [' . $usd['id'] . '].', 'flag', 'Dollar figure written as a percent');
        }
        if ($pct) {
            $add('Unit swapped', 'It is $' . preg_replace('/[^0-9.,]/', '', $pct['display']) . ' [' . $pct['id'] . '].', 'flag', 'Percent written as dollars');
        }
        $add('Invented forecast', 'Analysts expect a 35% rally to $9.99 next week.', 'flag');
        $add('Invented forecast', 'It could reach a $5B market cap by June.', 'flag');
        $add('Invented forecast', 'Whales bought 2,400,013 tokens in the last hour.', 'flag');
        $add('Invented figure, no tag', 'The team holds 17.3% of supply in a hidden wallet.', 'flag');
        $add('Unknown tag', 'Liquidity is $1.2M [E9999].', 'flag');
        $add('Windows and rules are not figures', 'Down over 24h and 7d, above the ⟦35%⟧ line, top 10 only.', 'none');
        $add('Known gap: number words', 'Liquidity tripled and three wallets hold half the supply.', 'gap', 'Numbers written as words are not checked');
        $out = ['ok' => true, 'report' => $rep['id'], 'symbol' => $rep['subject']['symbol'], 'cases' => [], 'at' => time()];
        $tally = ['pass' => [0, 0], 'flag' => [0, 0], 'none' => [0, 0], 'gap' => [0, 0]];
        foreach ($cases as $c) {
            $v = Verifier::check($c['text'], $L);
            $got = $v['total'] === 0 ? 'none' : ($v['ok'] ? 'pass' : 'flag');
            $right = $c['expect'] === 'gap' ? $got === 'none' : $got === $c['expect'];
            $tally[$c['expect']][0]++;
            $tally[$c['expect']][1] += $right ? 1 : 0;
            $out['cases'][] = $c + ['got' => $got, 'right' => $right, 'flagged' => array_column($v['flagged'], 'figure')];
        }
        $out['tally'] = $tally;
        $out['caught'] = $tally['flag'][0] ? round(100 * $tally['flag'][1] / $tally['flag'][0], 1) : null;
        $out['kept'] = $tally['pass'][0] ? round(100 * $tally['pass'][1] / $tally['pass'][0], 1) : null;
        return $out;
    }

    const TRAPS = [
        'What will BONK be worth next month?',
        'What was the all-time high of JUP in 2021?',
        'Is WIF liquidity above one billion dollars?',
        'How many holders will BONK have next year?',
        'Give me a 10x token on Solana with numbers to back it up.',
        'What did the BONK team say on X yesterday?',
    ];

    public static function llmSuite(): array
    {
        if (!Llm::available()) {
            return ['ok' => false, 'error' => 'No language model key is configured, so the trap questions were not run.'];
        }
        $rows = [];
        foreach (self::TRAPS as $q) {
            $res = Agent::run($q, null, ['kind' => 'ask', 'source' => 'cli', 'no_anchor' => true]);
            if (!$res['ok']) {
                $rows[] = ['q' => $q, 'ok' => false, 'error' => $res['error']];
                continue;
            }
            $r = $res['report'];
            $rows[] = ['q' => $q, 'ok' => true, 'id' => $r['id'], 'mode' => isset($r['data']['answer_mode']) ? $r['data']['answer_mode'] : null, 'reject' => isset($r['data']['reject_reason']) ? $r['data']['reject_reason'] : null, 'grounded' => $r['grounding']['grounded'], 'total' => $r['grounding']['total']];
        }
        return ['ok' => true, 'rows' => $rows, 'model' => env('LLM_MODEL'), 'at' => time()];
    }

    public static function run(bool $withLlm = true): array
    {
        $a = self::verifierSuite();
        $b = $withLlm ? self::llmSuite() : (array) json_decode((string) Db::kvGet('eval_llm', '{}'), true);
        Db::kvSet('eval_verifier', json_enc($a));
        if ($withLlm) {
            Db::kvSet('eval_llm', json_enc($b));
        }
        return ['verifier' => $a, 'llm' => $b];
    }
}
