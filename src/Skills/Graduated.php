<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// Just graduated: tokens that finished their launchpad bonding curve in the last day and moved to a
// normal trading pool. It reads the same launchpad pools and launchpad progress as About to graduate,
// keeps the graduations it has not checked yet (kv store), and gives the newest one or two a full token
// check and a rug pull watch on their pools, so the first hours after graduating are not a blind spot.
class Graduated
{
    const RECENT = 24;   // hours: a graduation this recent is listed and can be checked
    const CHECK = 2;     // newest unchecked graduations that get a full token check and a rug pull watch
    const ROWS = 12;
    const KEEP = 7;      // days a checked mint stays remembered
    const KV = 'graduated_seen';
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];

    public static function meta(): array
    {
        return [
            'kind' => 'graduated',
            'label' => 'Just graduated',
            'cmd' => 'graduated',
            'emoji' => "\u{1F680}",
            'mcp' => 'graduation_report',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(?:just graduated|newly graduated|graduated tokens?|tokens? that (?:just )?graduated|recent graduations)\b/',
            'plan' => 'Plan: read the launchpad pools and their graduation progress on CoinGecko, find the tokens that left their bonding curve in the last day and were not checked yet, and give the newest a full token check and a rug pull watch on their new pools.',
            'blurb' => 'Tokens that just left their launchpad curve (pump.fun and others) for a normal trading pool, each given a full safety check and a watch on money leaving its pools in its first hours.',
            'every' => 60,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        $c = isset($T['data']['checked'][0]) ? $T['data']['checked'][0] : null;
        $sym = $c && $c['symbol'] !== '' ? Token::stripNums($c['symbol']) . ', ' : '';
        return 'Just graduated, ' . $sym . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();
        $pads = Launchpad::PADS;

        // The busiest pools on each launchpad (the same calls as About to graduate, so the cache is shared).
        $s = $ctx->begin('fetch', 'Reading the busiest pools on ' . count($pads) . ' Solana launchpads');
        $specs = [];
        foreach ($pads as $id => $nm) {
            $specs[$id] = ['path' => '/onchain/networks/solana/dexes/' . $id . '/pools', 'params' => ['sort' => 'h24_volume_usd_desc', 'include' => 'base_token', 'page' => 1], 'ttl' => 120, 'label' => 'Busiest pools on ' . $nm, 'docs' => 'top-pools-dex'];
        }
        $r = $ctx->cg->batch($specs);
        $skip = [Solana::WSOL => true, Solana::USDC => true, Solana::USDT => true];
        $cand = [];
        $answered = [];
        foreach ($r as $pad => $x) {
            if (!$x['ok']) {
                continue;
            }
            $answered[$pad] = $x['call'];
            $inc = [];
            foreach ((array) dig($x['json'], 'included', []) as $t) {
                if (is_array($t) && !empty($t['id'])) {
                    $inc[(string) $t['id']] = (array) dig($t, 'attributes', []);
                }
            }
            foreach ((array) dig($x['json'], 'data', []) as $i => $pl) {
                if (!is_array($pl)) {
                    continue;
                }
                $bid = (string) dig($pl, 'relationships.base_token.data.id', '');
                $mint = preg_replace('/^solana_/', '', $bid);
                if (!is_sol_address($mint) || isset($skip[$mint]) || isset($cand[$mint])) {
                    continue;
                }
                $ta = isset($inc[$bid]) ? $inc[$bid] : [];
                $img = (string) (isset($ta['image_url']) ? $ta['image_url'] : '');
                $cand[$mint] = [
                    'mint' => $mint, 'pad' => $pad,
                    'symbol' => self::clean(isset($ta['symbol']) ? $ta['symbol'] : '', 20),
                    'name' => self::clean(isset($ta['name']) ? $ta['name'] : '', 40),
                    'image' => $img !== '' && strpos($img, 'missing') === false ? $img : null,
                ];
            }
        }
        if (!$answered) {
            $ctx->end($s, 'error', 'No launchpad answered');
            $first = reset($r);
            return ['ok' => false, 'error' => 'CoinGecko did not return pools for any Solana launchpad' . ($first && $first['error'] ? ': ' . $first['error'] : '') . '.'];
        }
        $ctx->end($s, 'ok', count($answered) . ' of ' . count($pads) . ' launchpads answered, ' . count($cand) . ' tokens');
        if (!$cand) {
            return ['ok' => false, 'error' => 'The launchpads answered, but none of their busiest pools had a token to read.'];
        }

        // Which of them finished their curve, and when.
        $s = $ctx->begin('fetch', 'Reading which tokens finished their bonding curve');
        $tspecs = [];
        foreach (array_chunk(array_keys($cand), Launchpad::BATCH) as $ci => $chunk) {
            $tspecs['t' . $ci] = ['label' => 'Token data with launchpad progress, batch ' . ($ci + 1)] + CoinGecko::sTokensMulti($chunk);
        }
        $tr = $ctx->cg->batch($tspecs);
        $tokEv = [];
        $grad = [];
        foreach ($tr as $key => $x) {
            if (!$x['ok']) {
                continue;
            }
            $rows = (array) dig($x['json'], 'data', []);
            $tokEv[] = $L->add($x['call'], 'Tokens returned with launchpad data, batch ' . ((int) substr($key, 1) + 1), count($rows), 'count', 'data[*]');
            foreach ($rows as $j => $d) {
                $addr = (string) dig($d, 'attributes.address', '');
                $lp = dig($d, 'attributes.launchpad_details');
                if (!isset($cand[$addr]) || !is_array($lp) || empty($lp['completed'])) {
                    continue;
                }
                $at = !empty($lp['completed_at']) ? strtotime((string) $lp['completed_at']) : false;
                if (!$at || $now - $at > self::RECENT * 3600 || $at > $now + 300) {
                    continue;
                }
                $ta = (array) dig($d, 'attributes', []);
                $c = $cand[$addr];
                if ($c['symbol'] === '' && !empty($ta['symbol'])) {
                    $c['symbol'] = self::clean($ta['symbol'], 20);
                }
                if ($c['name'] === '' && !empty($ta['name'])) {
                    $c['name'] = self::clean($ta['name'], 40);
                }
                if (!$c['image'] && !empty($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false) {
                    $c['image'] = (string) $ta['image_url'];
                }
                $grad[$addr] = $c + [
                    'at' => $at, 'tcall' => $x['call'], 'j' => $j,
                    'liq' => num(isset($ta['total_reserve_in_usd']) ? $ta['total_reserve_in_usd'] : null),
                    'vol' => num(dig($ta, 'volume_usd.h24')),
                    'pool' => is_string(isset($lp['migrated_destination_pool_address']) ? $lp['migrated_destination_pool_address'] : null) ? (string) $lp['migrated_destination_pool_address'] : '',
                ];
            }
        }
        if (!$tokEv) {
            $ctx->end($s, 'error', 'No token data');
            $first = reset($tr);
            return ['ok' => false, 'error' => 'CoinGecko did not return the launchpad progress of the tokens' . ($first && $first['error'] ? ': ' . $first['error'] : '') . '.'];
        }
        $grad = array_values($grad);
        usort($grad, function ($a, $b) {
            return $b['at'] <=> $a['at'];
        });
        $ctx->end($s, 'ok', count($grad) . ' graduated in the last ' . self::RECENT . ' hours');

        $padEv = [];
        foreach ($answered as $pad => $call) {
            $padEv[] = $L->add($call, 'Pools read on ' . $pads[$pad], count((array) dig($r[$pad]['json'], 'data', [])), 'count', 'data[*]');
        }
        $f['pads'] = $L->derive('Launchpads read', count($answered), 'count', 'Launchpads whose busiest pools CoinGecko returned', $padEv);
        $f['grad'] = $L->derive('Tokens that graduated in the last ' . self::RECENT . ' hours', count($grad), 'count', 'Tokens whose launchpad_details.completed is true, with completed_at in the last ' . self::RECENT . ' hours', $tokEv);

        $tag = function (array $c) {
            return ($c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint'])) . ' (' . short_addr($c['mint']) . '): ';
        };
        foreach ($grad as $k => $c) {
            if ($k >= 60) {
                break;
            }
            $L->prefix = $tag($c);
            $grad[$k]['e_at'] = $L->derive('graduated', round(max(0, $now - $c['at']) / 3600, 2), 'hours', 'Now minus launchpad_details.completed_at', [], ['call' => $c['tcall'], 'path' => 'data[' . $c['j'] . '].attributes.launchpad_details.completed_at']);
            $grad[$k]['e_liq'] = $L->add($c['tcall'], 'money in its trading pools now', $c['liq'], 'usd_c', 'data[' . $c['j'] . '].attributes.total_reserve_in_usd');
            $grad[$k]['e_vol'] = $L->add($c['tcall'], '24h DEX volume', $c['vol'], 'usd_c', 'data[' . $c['j'] . '].attributes.volume_usd.h24');
            $L->prefix = '';
        }

        // What was checked before.
        $prev = json_decode((string) Db::kvGet(self::KV, ''), true);
        $first = !is_array($prev) || !isset($prev['checked']) || !is_array($prev['checked']);
        $seen = $first ? [] : $prev['checked'];
        if (!$first) {
            $runId = isset($prev['run']) && is_string($prev['run']) && Db::one('SELECT id FROM runs WHERE id = ?', [$prev['run']]) ? $prev['run'] : null;
            $src = $L->addSource('Tokens checked by the previous Just graduated run', $runId ? '/r/' . $runId : '', ['at' => (int) $prev['at'], 'run' => $runId, 'checked' => array_keys($seen)]);
            $f['prev_at'] = $L->add($src, 'Previous Just graduated run', (int) $prev['at'], 'time', 'at');
        }
        $todo = [];
        foreach ($grad as $k => $c) {
            if ($k < 60 && !isset($seen[$c['mint']]) && count($todo) < self::CHECK) {
                $todo[] = $k;
            }
        }
        $unchecked = count(array_filter($grad, function ($c) use ($seen) {
            return !isset($seen[$c['mint']]);
        }));
        $f['unchecked'] = $L->derive('Graduations not checked before this run', $unchecked, 'count', 'Graduated tokens whose mint no earlier run checked', array_filter([$f['grad'], isset($f['prev_at']) ? $f['prev_at'] : null]));

        // A full token check and a rug pull watch on the newest unchecked graduations.
        $checked = [];
        foreach ($todo as $k) {
            $c = $grad[$k];
            $sym = $c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']);
            $L->prefix = $tag($c);
            $ctx->tag = $sym;
            $T = null;
            try {
                $T = Token::collect($ctx, $c['mint']);
            } catch (\Throwable $e) {
                $T = ['ok' => false, 'error' => 'The check failed: ' . $e->getMessage()];
            }
            $x = $c + ['ok' => false, 'error' => null, 'level' => null, 'score' => null, 'e_score' => null, 'e_level' => null, 'failed' => [], 'warned' => [], 'rug' => null];
            if ($T['ok']) {
                $x['ok'] = true;
                $x['level'] = $T['risk']['level'];
                $x['score'] = $T['risk']['score'];
                $x['e_score'] = $T['risk']['e']['score'];
                $x['e_level'] = $L->derive('risk level', $T['risk']['level'], 'text', 'Risk level from the risk score, raised to High when a critical check fails', [$x['e_score']]);
                foreach ($T['checks'] as $ck) {
                    if ($ck['status'] === 'fail') {
                        $x['failed'][] = label_lc($ck['label']);
                    } elseif ($ck['status'] === 'warn') {
                        $x['warned'][] = label_lc($ck['label']);
                    }
                }
                if (!$x['image'] && !empty($T['subject']['image'])) {
                    $x['image'] = $T['subject']['image'];
                }
            } else {
                $x['error'] = isset($T['error']) ? (string) $T['error'] : 'No data.';
            }
            // Money taken out of its pools since it graduated.
            $W = null;
            try {
                $W = Liquidity::collect($ctx, ['mint' => $c['mint']]);
            } catch (\Throwable $e) {
                $W = ['ok' => false, 'error' => $e->getMessage()];
            }
            if ($W['ok']) {
                foreach ($W['checks'] as $ck) {
                    if ($ck['key'] === 'rug_pull' || ($ck['key'] === 'rug_cover' && $ck['status'] === 'unknown')) {
                        $x['rug'] = ['key' => $ck['key'], 'status' => $ck['status'], 'detail' => $ck['detail'], 'evidence' => isset($ck['evidence']) ? $ck['evidence'] : []];
                        break;
                    }
                }
            }
            $L->prefix = '';
            $ctx->tag = '';
            $checked[] = $x;
            $seen[$c['mint']] = $now;
        }
        foreach ($seen as $m => $t) {
            if (!is_string($m) || (int) $t < $now - self::KEEP * 86400) {
                unset($seen[$m]);
            }
        }
        Db::kvSet(self::KV, json_enc(['at' => $now, 'run' => $ctx->runId, 'checked' => array_slice($seen, -500, 500, true)]));

        // Checks: one per checked graduation.
        $checks = [];
        foreach ($checked as $k => $x) {
            $label = self::named($x);
            if (!$x['ok']) {
                $checks[] = Risk::check('graduated_' . $k, $label, 'unknown', 'Graduated from ' . $pads[$x['pad']] . ' ' . $L->t($x['e_at']) . ' ago. The token check could not finish: ' . self::sentence($x['error']), [$x['e_at']]);
                continue;
            }
            $st = in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail');
            if ($x['rug'] && $x['rug']['status'] === 'fail') {
                $st = 'fail';
            } elseif ($x['rug'] && $x['rug']['status'] === 'warn' && $st === 'pass') {
                $st = 'warn';
            }
            $checks[] = Risk::check('graduated_' . $k, $label, $st, self::line($x, $L, $pads), array_merge([$x['e_at'], $x['e_score'], $x['e_level']], $x['rug'] ? (array) $x['rug']['evidence'] : []));
        }

        // Tables.
        $rows = [];
        foreach (array_slice($grad, 0, self::ROWS) as $c) {
            $was = null;
            foreach ($checked as $x) {
                if ($x['mint'] === $c['mint']) {
                    $was = $x;
                }
            }
            $rows[] = [
                ['tok' => ['symbol' => $c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']), 'name' => $c['name'], 'image' => $c['image']]],
                ['t' => $pads[$c['pad']]],
                isset($c['e_at']) ? ['e' => $c['e_at'], 'sub' => gmdate('M j, H:i', $c['at']) . ' UTC'] : ['t' => gmdate('M j, H:i', $c['at']) . ' UTC'],
                isset($c['e_liq']) && $c['e_liq'] ? ['e' => $c['e_liq']] : 'n/a',
                isset($c['e_vol']) && $c['e_vol'] ? ['e' => $c['e_vol']] : 'n/a',
                $was && $was['ok'] ? ['badge' => in_array($was['level'], ['Low', 'Moderate'], true) ? 'pass' : ($was['level'] === 'High' ? 'warn' : 'fail'), 't' => $was['level'] . ' risk', 'sub' => 'Checked now'] : (isset($seen[$c['mint']]) && !$was ? ['t' => 'Checked before'] : ['t' => 'Not checked yet']),
                ['run' => $c['mint'], 't' => 'Check'],
            ];
        }
        $tables = [];
        if ($rows) {
            $tables[] = [
                'title' => 'Graduated in the last ' . self::RECENT . ' hours',
                'sub' => 'Newest first, from the busiest pools on each launchpad. Money in pools and volume cover all of the token\'s pools now.',
                'cols' => ['Token', 'Launchpad', ['t' => 'Graduated', 'num' => true], ['t' => 'Money in pools', 'num' => true], ['t' => '24h volume', 'num' => true], 'Check', ['t' => 'Action']],
                'rows' => $rows,
            ];
        }
        $data = [
            'at' => $now,
            'first_run' => $first,
            'checked' => array_map(function ($x) use ($pads) {
                return [
                    'mint' => $x['mint'], 'symbol' => $x['symbol'], 'name' => $x['name'], 'pad' => $pads[$x['pad']], 'at' => $x['at'], 'image' => $x['image'],
                    'ok' => $x['ok'], 'error' => $x['error'], 'level' => $x['level'], 'score' => $x['score'], 'e_at' => $x['e_at'], 'e_score' => $x['e_score'],
                    'e_liq' => isset($x['e_liq']) ? $x['e_liq'] : null, 'failed' => $x['failed'], 'warned' => $x['warned'],
                    'rug' => $x['rug'] ? ['status' => $x['rug']['status'], 'key' => $x['rug']['key'], 'detail' => $x['rug']['detail']] : null,
                ];
            }, $checked),
            'listed' => array_map(function ($c) use ($pads) {
                return ['mint' => $c['mint'], 'symbol' => $c['symbol'], 'name' => $c['name'], 'pad' => $pads[$c['pad']], 'e_at' => isset($c['e_at']) ? $c['e_at'] : null];
            }, array_slice($grad, 0, self::ROWS)),
            'tables' => $tables,
            'charts' => [],
        ];
        $lead = $checked ? $checked[0] : null;
        return ['ok' => true, 'subject' => ['name' => $lead ? ($lead['name'] !== '' ? $lead['name'] : $lead['symbol']) : 'Just graduated on Solana launchpads', 'symbol' => $lead && $lead['symbol'] !== '' ? $lead['symbol'] : 'GRADUATED', 'image' => $lead ? $lead['image'] : null, 'mint' => $lead ? $lead['mint'] : null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $p = [];
        $checked = $d['checked'];
        if ($checked) {
            foreach ($checked as $i => $x) {
                $nm = '**' . self::named($x) . '**';
                if ($i === 0) {
                    $s = $nm . ' graduated from ' . $x['pad'] . ' ' . $L->t($x['e_at']) . ' ago, leaving its bonding curve for a normal trading pool. ';
                } else {
                    $s = 'Also checked: ' . $nm . ', graduated from ' . $x['pad'] . ' ' . $L->t($x['e_at']) . ' ago. ';
                }
                if ($x['ok']) {
                    $s .= 'A full token check rates it **' . $x['level'] . ' risk** with a score of ' . $L->t($x['e_score']) . '.';
                    if ($x['failed']) {
                        $s .= ' Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
                    }
                } else {
                    $s .= 'The token check could not finish: ' . self::sentence($x['error']);
                }
                $s .= ' ' . self::rugSentence($x);
                $p[] = trim($s);
            }
            $p[] = 'In all, ' . $t('grad') . ' tokens graduated in the last ⟦' . self::RECENT . '⟧ hours on the ' . $t('pads') . ' launchpads read.';
        } else {
            $p[] = '**No new graduation to check.** ' . $t('grad') . ' tokens graduated in the last ⟦' . self::RECENT . '⟧ hours on the ' . $t('pads') . ' launchpads read, and ' . ((int) $L->v(isset($f['unchecked']) ? $f['unchecked'] : null) === 0 ? 'every one of them was checked by an earlier run.' : 'none could be checked this run.');
        }

        $sections = [];
        foreach ($checked as $x) {
            $lines = [];
            if ($x['ok']) {
                $lines[] = '- Risk: **' . $x['level'] . '**, with a score of ' . $L->t($x['e_score']) . ' (higher is riskier).';
                if ($x['failed']) {
                    $lines[] = '- Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
                }
                if ($x['warned']) {
                    $lines[] = '- Needs caution: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['warned'])) . '.';
                }
            } else {
                $lines[] = '- The token check could not finish: ' . self::sentence($x['error']);
            }
            $lines[] = '- Money in its pools: ' . self::rugSentence($x);
            $lines[] = '- [Run the full token check again](/?q=' . $x['mint'] . ') or [watch the money in its pools](/?kind=liquidity&mint=' . $x['mint'] . ').';
            $sections[] = ['title' => self::named($x) . ', graduated from ' . $x['pad'], 'md' => implode("\n", $lines)];
        }
        $rest = array_values(array_filter($d['listed'], function ($c) use ($checked) {
            foreach ($checked as $x) {
                if ($x['mint'] === $c['mint']) {
                    return false;
                }
            }
            return true;
        }));
        if ($rest) {
            $lines = [];
            foreach (array_slice($rest, 0, 8) as $c) {
                $lines[] = '- **' . self::named($c) . '** from ' . $c['pad'] . ($L->has($c['e_at']) ? ', ' . $L->t($c['e_at']) . ' ago' : '') . '. [Check it](/?q=' . $c['mint'] . ')';
            }
            $sections[] = ['title' => 'Other recent graduations', 'md' => implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read Just graduated', 'md' => implode("\n", [
            '- A launchpad token starts on a bonding curve, a formula that raises the price with every buy. When the curve fills, the token "graduates": its money moves to a normal trading pool.',
            '- **Graduating is not a sign of safety.** Most launchpad tokens lose most of their value, many in their first hours after graduating. Treat every check here as a starting point.',
            '- The token check covers printing and freezing powers, the honeypot test, a Jupiter buy and sell back, holders, the creator and the first buyers. The money check watches withdrawals from its new pools where CoinGecko records them.',
            '- Each run checks the newest one or two graduations it has not checked before; the table lists the rest with a button to check them.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $checked = isset($rep['data']['checked']) ? $rep['data']['checked'] : [];
        if (!$checked) {
            return null;
        }
        $bits = [];
        foreach ($checked as $x) {
            $b = ($x['symbol'] !== '' ? $x['symbol'] : short_addr($x['mint'])) . ' from ' . $x['pad'] . ': ';
            $b .= $x['ok'] ? $x['level'] . ' risk' . ($x['failed'] ? ' (failed: ' . implode(', ', array_slice($x['failed'], 0, 3)) . ')' : '') : 'check did not finish';
            if ($x['rug']) {
                $b .= $x['rug']['status'] === 'fail' ? ', money is being pulled out of its pool' : ($x['rug']['status'] === 'warn' ? ', money is leaving its pool' : ($x['rug']['status'] === 'pass' ? ', no large withdrawal' : ''));
            }
            $bits[] = $b;
        }
        return 'Just graduated: ' . implode('; ', $bits) . '. Graduating is not a sign of safety.';
    }

    // The money check for one graduation, in one sentence.
    private static function rugSentence(array $x): string
    {
        $r = isset($x['rug']) ? $x['rug'] : null;
        if (!$r) {
            return 'The money in its pools could not be watched this run.';
        }
        if ($r['key'] === 'rug_cover') {
            return 'CoinGecko does not record money moving in and out of its pools on this DEX, so withdrawals could not be watched.';
        }
        $lead = $r['status'] === 'fail' ? '**Money is being pulled out.** ' : ($r['status'] === 'warn' ? 'Money is leaving its pools. ' : '');
        return trim($lead . $r['detail']);
    }

    private static function line(array $x, Ledger $L, array $pads): string
    {
        $s = 'Graduated from ' . $pads[$x['pad']] . ' ' . $L->t($x['e_at']) . ' ago. **' . $x['level'] . ' risk**, with a score of ' . $L->t($x['e_score']) . '.';
        if ($x['failed']) {
            $s .= ' Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
        }
        return $s . ' ' . self::rugSentence($x);
    }

    private static function named(array $c): string
    {
        $sym = Token::stripNums($c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']));
        return $sym . ($c['name'] !== '' && $c['name'] !== $c['symbol'] ? ' (' . Token::stripNums($c['name']) . ')' : '');
    }

    // A token name or symbol from the API, without bidirectional or zero-width marks (they can reverse text on screen).
    private static function clean($s, int $max): string
    {
        $s = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', (string) $s);
        return mb_substr(trim((string) $s), 0, $max);
    }

    private static function sentence($s): string
    {
        $s = trim((string) $s);
        return $s === '' ? '' : Token::stripNums(rtrim($s, '.') . '.');
    }
}
