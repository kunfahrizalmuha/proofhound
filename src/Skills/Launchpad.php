<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;
use Proofhound\Solana;

// About to graduate: tokens on Solana launchpads (pump.fun, Raydium LaunchLab, Meteora DBC and
// others) that are close to leaving their bonding curve. A new token starts on a curve that sets
// its price by formula; when the curve fills, the token "graduates" and its money moves to a normal
// trading pool. CoinGecko lists the busiest pools on each launchpad, and its token data carries the
// launchpad progress (graduation percentage, completed, completed at). The tokens closest to
// graduating get a light token check, and the kv store remembers what was reported so autonomous
// runs point out what is new since the last run.
class Launchpad
{
    const PADS = [
        'pump-fun' => 'pump.fun', 'raydium-launchlab' => 'Raydium LaunchLab', 'meteora-dbc' => 'Meteora DBC',
        'letsbonk-fun' => 'LetsBonk', 'bags-fm' => 'Bags', 'moonshot' => 'Moonshot',
    ];
    const NEAR = 80.0;    // a curve at least this full (percent) counts as close to graduating
    const ALERT = 90.0;   // new tokens at least this full (percent) are sent as an alert
    const RECENT = 24;    // hours: a graduation this recent is listed
    const SCREEN = 3;     // closest tokens that get a light token check
    const ROWS = 12;
    const LIST = 8;
    const BATCH = 30;     // CoinGecko's limit of tokens per multi request
    const KV = 'launchpad_seen';
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];

    public static function meta(): array
    {
        return [
            'kind' => 'launchpad',
            'label' => 'About to graduate',
            'cmd' => 'graduate',
            'emoji' => "\u{1F393}",
            'mcp' => 'launchpad_radar',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(?:launchpad(?: radar)?|bonding curves?|about to graduate|graduat(?:e|ing|ion)|pump\.?fun (?:tokens?|coins?|radar)|near(?:ly)? graduat\w*)\b/',
            'plan' => 'Plan: read the busiest pools on the Solana launchpads, read how full each token\'s bonding curve is on CoinGecko, list the tokens closest to graduating and the ones that just graduated, and run a light token check on the closest.',
            'blurb' => 'New tokens on launchpads such as pump.fun that are close to graduating (leaving their starting curve for a normal trading pool), the ones that just did, and a quick risk check on the closest.',
            'every' => 60,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        return 'About to graduate, ' . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        // The busiest pools on each launchpad.
        $s = $ctx->begin('fetch', 'Reading the busiest pools on ' . count(self::PADS) . ' Solana launchpads');
        $specs = [];
        foreach (self::PADS as $id => $nm) {
            $specs[$id] = ['path' => '/onchain/networks/solana/dexes/' . $id . '/pools', 'params' => ['sort' => 'h24_volume_usd_desc', 'include' => 'base_token', 'page' => 1], 'ttl' => 120, 'label' => 'Busiest pools on ' . $nm, 'docs' => 'top-pools-dex'];
        }
        $r = $ctx->cg->batch($specs);
        $skip = [Solana::WSOL => true, Solana::USDC => true, Solana::USDT => true];
        $pads = [];
        $cand = [];
        foreach ($r as $pad => $x) {
            if (!$x['ok']) {
                continue;
            }
            $list = (array) dig($x['json'], 'data', []);
            if (!$list) {
                continue;
            }
            $inc = [];
            foreach ((array) dig($x['json'], 'included', []) as $t) {
                if (is_array($t) && !empty($t['id'])) {
                    $inc[(string) $t['id']] = (array) dig($t, 'attributes', []);
                }
            }
            $pads[$pad] = ['id' => $pad, 'name' => self::PADS[$pad], 'call' => $x['call'], 'n' => count($list), 'vol' => 0.0, 'grad' => 0, 'near' => 0];
            foreach ($list as $i => $pl) {
                if (!is_array($pl)) {
                    continue;
                }
                $a = (array) dig($pl, 'attributes', []);
                $bid = (string) dig($pl, 'relationships.base_token.data.id', '');
                $mint = preg_replace('/^solana_/', '', $bid);
                $vol = num(dig($a, 'volume_usd.h24'));
                $pads[$pad]['vol'] += (float) $vol;
                if (!is_sol_address($mint) || isset($skip[$mint]) || $vol === null) {
                    continue;
                }
                // A token listed on two launchpads keeps its busiest pool.
                if (isset($cand[$mint]) && $cand[$mint]['vol'] >= $vol) {
                    continue;
                }
                $ta = isset($inc[$bid]) ? $inc[$bid] : [];
                $img = (string) (isset($ta['image_url']) ? $ta['image_url'] : '');
                $created = !empty($a['pool_created_at']) ? strtotime((string) $a['pool_created_at']) : false;
                $cand[$mint] = [
                    'mint' => $mint, 'pad' => $pad, 'call' => $x['call'], 'i' => $i,
                    'symbol' => mb_substr(trim((string) (isset($ta['symbol']) ? $ta['symbol'] : '')), 0, 20),
                    'name' => mb_substr(trim((string) (isset($ta['name']) ? $ta['name'] : '')), 0, 40),
                    'image' => $img !== '' && strpos($img, 'missing') === false ? $img : null,
                    'vol' => (float) $vol, 'res' => num(isset($a['reserve_in_usd']) ? $a['reserve_in_usd'] : null),
                    'created' => $created ?: null,
                    'lp' => null, 'tcall' => null, 'j' => null,
                ];
            }
        }
        if (!$pads) {
            $ctx->end($s, 'error', 'No launchpad answered');
            $first = reset($r);
            return ['ok' => false, 'error' => 'CoinGecko did not return pools for any Solana launchpad' . ($first && $first['error'] ? ': ' . $first['error'] : '') . '.'];
        }
        $ctx->end($s, 'ok', count($pads) . ' of ' . count(self::PADS) . ' launchpads answered, ' . count($cand) . ' tokens');
        if (!$cand) {
            return ['ok' => false, 'error' => 'The launchpads answered, but none of their busiest pools had a token to read.'];
        }

        // How full each token's bonding curve is.
        $s = $ctx->begin('fetch', 'Reading how full each token\'s bonding curve is');
        $tspecs = [];
        foreach (array_chunk(array_keys($cand), self::BATCH) as $ci => $chunk) {
            $tspecs['t' . $ci] = ['label' => 'Token data with launchpad progress, batch ' . ($ci + 1)] + CoinGecko::sTokensMulti($chunk);
        }
        $tr = $ctx->cg->batch($tspecs);
        $tokEv = [];
        $answered = 0;
        foreach ($tr as $key => $x) {
            if (!$x['ok']) {
                continue;
            }
            $rows = (array) dig($x['json'], 'data', []);
            $tokEv[] = $L->add($x['call'], 'Tokens returned with launchpad data, batch ' . ((int) substr($key, 1) + 1), count($rows), 'count', 'data[*]');
            foreach ($rows as $j => $d) {
                $addr = (string) dig($d, 'attributes.address', '');
                if (!isset($cand[$addr])) {
                    continue;
                }
                $answered++;
                $ta = (array) dig($d, 'attributes', []);
                $lp = isset($ta['launchpad_details']) && is_array($ta['launchpad_details']) ? $ta['launchpad_details'] : null;
                $cand[$addr]['lp'] = $lp;
                $cand[$addr]['tcall'] = $x['call'];
                $cand[$addr]['j'] = $j;
                $cand[$addr]['liq_now'] = num(isset($ta['total_reserve_in_usd']) ? $ta['total_reserve_in_usd'] : null);
                $cand[$addr]['vol_now'] = num(dig($ta, 'volume_usd.h24'));
                if ($cand[$addr]['symbol'] === '' && !empty($ta['symbol'])) {
                    $cand[$addr]['symbol'] = mb_substr(trim((string) $ta['symbol']), 0, 20);
                }
                if ($cand[$addr]['name'] === '' && !empty($ta['name'])) {
                    $cand[$addr]['name'] = mb_substr(trim((string) $ta['name']), 0, 40);
                }
                if (!$cand[$addr]['image'] && !empty($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false) {
                    $cand[$addr]['image'] = (string) $ta['image_url'];
                }
            }
        }
        if (!$tokEv) {
            $ctx->end($s, 'error', 'No token data');
            $first = reset($tr);
            return ['ok' => false, 'error' => 'CoinGecko did not return the launchpad progress of the tokens' . ($first && $first['error'] ? ': ' . $first['error'] : '') . '.'];
        }

        // On the curve, graduated recently, or no progress reported.
        $curve = [];
        $grad = [];
        $none = 0;
        foreach ($cand as $m => $c) {
            $lp = $c['lp'];
            if (!$lp) {
                $none++;
                continue;
            }
            if (!empty($lp['completed'])) {
                $at = !empty($lp['completed_at']) ? strtotime((string) $lp['completed_at']) : false;
                if ($at && $now - $at <= self::RECENT * 3600) {
                    $grad[] = $c + ['at' => $at];
                    $pads[$c['pad']]['grad']++;
                }
                continue;
            }
            $g = num(isset($lp['graduation_percentage']) ? $lp['graduation_percentage'] : null);
            if ($g === null) {
                $none++;
                continue;
            }
            $curve[] = $c + ['g' => (float) $g];
            if ($g >= self::NEAR) {
                $pads[$c['pad']]['near']++;
            }
        }
        usort($curve, function ($a, $b) {
            return $a['g'] === $b['g'] ? $b['vol'] <=> $a['vol'] : $b['g'] <=> $a['g'];
        });
        usort($grad, function ($a, $b) {
            return $b['at'] <=> $a['at'];
        });
        $near = array_values(array_filter($curve, function ($c) {
            return $c['g'] >= self::NEAR;
        }));
        $ctx->end($s, 'ok', count($curve) . ' still on their curve, ' . count($near) . ' at least ' . self::NEAR . '% full, ' . count($grad) . ' graduated in the last ' . self::RECENT . ' hours');

        // Totals.
        $padEv = [];
        foreach ($pads as $pad => $p) {
            $pads[$pad]['e_n'] = $L->add($p['call'], 'Pools read on ' . $p['name'], $p['n'], 'count', 'data[*]');
            $pads[$pad]['e_vol'] = $L->derive($p['name'] . ': 24h volume in its busiest pools', round($p['vol'], 2), 'usd_c', 'Sum of volume_usd.h24 over the pools read on this launchpad', [], ['call' => $p['call'], 'path' => 'data[*].attributes.volume_usd.h24']);
            $padEv[] = $pads[$pad]['e_n'];
        }
        $f['pads'] = $L->derive('Launchpads read', count($pads), 'count', 'Launchpads whose busiest pools CoinGecko returned', $padEv);
        $f['tokens'] = $L->derive('Launchpad tokens read', count($cand), 'count', 'Distinct base tokens of the pools read, without SOL, USDC and USDT', $padEv);
        $f['curve'] = $L->derive('Tokens still on their bonding curve', count($curve), 'count', 'Tokens whose launchpad_details.completed is false and that report a graduation percentage', $tokEv);
        $f['near'] = $L->derive('Tokens on the curve at least ' . self::NEAR . '% full', count($near), 'count', 'Tokens on the curve with launchpad_details.graduation_percentage of ' . self::NEAR . ' or more', [$f['curve']]);
        $f['grad'] = $L->derive('Tokens that graduated in the last ' . self::RECENT . ' hours', count($grad), 'count', 'Tokens whose launchpad_details.completed is true, with completed_at in the last ' . self::RECENT . ' hours', $tokEv);

        // Figures per token.
        $tag = function (array $c) {
            return ($c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint'])) . ' (' . short_addr($c['mint']) . '): ';
        };
        foreach (array_slice($curve, 0, max(self::ROWS, self::SCREEN)) as $k => $c) {
            $L->prefix = $tag($c);
            $pn = self::PADS[$c['pad']];
            $curve[$k]['e_g'] = $L->add($c['tcall'], 'bonding curve filled', $c['g'], 'pct_abs', 'data[' . $c['j'] . '].attributes.launchpad_details.graduation_percentage');
            $curve[$k]['e_vol'] = $L->add($c['call'], '24h trading on its ' . $pn . ' pool', $c['vol'], 'usd_c', 'data[' . $c['i'] . '].attributes.volume_usd.h24');
            $curve[$k]['e_res'] = $L->add($c['call'], 'money in its ' . $pn . ' curve', $c['res'], 'usd_c', 'data[' . $c['i'] . '].attributes.reserve_in_usd');
            $curve[$k]['e_age'] = $c['created'] ? $L->derive('age of its launchpad pool', round(max(0, $now - $c['created']) / 3600, 2), 'hours', 'Now minus pool_created_at', [], ['call' => $c['call'], 'path' => 'data[' . $c['i'] . '].attributes.pool_created_at']) : null;
            $L->prefix = '';
        }
        foreach (array_slice($grad, 0, self::ROWS) as $k => $c) {
            $L->prefix = $tag($c);
            $grad[$k]['e_at'] = $L->derive('graduated', round(max(0, $now - $c['at']) / 3600, 2), 'hours', 'Now minus launchpad_details.completed_at', [], ['call' => $c['tcall'], 'path' => 'data[' . $c['j'] . '].attributes.launchpad_details.completed_at']);
            $grad[$k]['e_liq'] = $L->add($c['tcall'], 'money in its trading pools now', isset($c['liq_now']) ? $c['liq_now'] : null, 'usd_c', 'data[' . $c['j'] . '].attributes.total_reserve_in_usd');
            $grad[$k]['e_vol'] = $L->add($c['tcall'], '24h DEX volume', isset($c['vol_now']) ? $c['vol_now'] : null, 'usd_c', 'data[' . $c['j'] . '].attributes.volume_usd.h24');
            $L->prefix = '';
        }

        // What the last run reported.
        $prev = json_decode((string) Db::kvGet(self::KV, ''), true);
        $first = !is_array($prev) || !isset($prev['near'], $prev['grad']) || !is_array($prev['near']) || !is_array($prev['grad']);
        $seenNear = $first ? [] : array_flip($prev['near']);
        $seenGrad = $first ? [] : array_flip($prev['grad']);
        foreach ($curve as $k => $c) {
            $curve[$k]['new'] = !$first && $c['g'] >= self::NEAR && !isset($seenNear[$c['mint']]) && !isset($seenGrad[$c['mint']]);
        }
        foreach ($grad as $k => $c) {
            $grad[$k]['new'] = !$first && !isset($seenGrad[$c['mint']]);
        }
        if (!$first) {
            $runId = isset($prev['run']) && is_string($prev['run']) && Db::one('SELECT id FROM runs WHERE id = ?', [$prev['run']]) ? $prev['run'] : null;
            $src = $L->addSource('Tokens reported by the previous launchpad run', $runId ? '/r/' . $runId : '', ['at' => (int) $prev['at'], 'run' => $runId, 'near' => $prev['near'], 'grad' => $prev['grad']]);
            $f['prev_at'] = $L->add($src, 'Previous launchpad run', (int) $prev['at'], 'time', 'at');
        }
        // Tokens that reach the line stay remembered for a day, so one hovering around it is reported once.
        $keepNear = array_column($near, 'mint');
        if (!$first) {
            foreach ($prev['near'] as $m) {
                if (is_string($m) && !in_array($m, $keepNear, true) && (int) $prev['at'] > $now - 86400) {
                    $keepNear[] = $m;
                }
            }
        }
        $keepGrad = array_values(array_unique(array_merge(array_column($grad, 'mint'), $first ? [] : array_slice(array_filter($prev['grad'], 'is_string'), 0, 300))));
        Db::kvSet(self::KV, json_enc(['at' => $now, 'run' => $ctx->runId, 'near' => array_slice($keepNear, 0, 300), 'grad' => $keepGrad]));
        $newNear = array_values(array_filter($curve, function ($c) {
            return !empty($c['new']);
        }));
        $newGrad = array_values(array_filter($grad, function ($c) {
            return !empty($c['new']);
        }));
        if (!$first) {
            $f['new_near'] = $L->derive('Tokens newly at least ' . self::NEAR . '% full since the last run', count($newNear), 'count', 'Tokens on the curve at or above the line whose mint the previous run had not reported', [$f['near'], $f['prev_at']]);
            $f['new_grad'] = $L->derive('Tokens graduated since the last run', count($newGrad), 'count', 'Graduated tokens whose mint the previous run had not reported', [$f['grad'], $f['prev_at']]);
        }

        // A light token check on the tokens closest to graduating.
        $screened = [];
        foreach (array_slice($curve, 0, self::SCREEN) as $k => $c) {
            $sym = $c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']);
            $L->prefix = $tag($c);
            $ctx->tag = $sym;
            $T = null;
            try {
                $T = Token::collect($ctx, $c['mint'], ['light' => true]);
            } catch (\Throwable $e) {
                $T = ['ok' => false, 'error' => 'The check failed: ' . $e->getMessage()];
            }
            $x = $c + ['ok' => false, 'error' => null, 'level' => null, 'score' => null, 'e_score' => null, 'e_liq' => null, 'e_vol24' => null, 'failed' => [], 'warned' => []];
            if ($T['ok']) {
                $x['ok'] = true;
                $x['level'] = $T['risk']['level'];
                $x['score'] = $T['risk']['score'];
                $x['e_score'] = $T['risk']['e']['score'];
                $x['e_liq'] = isset($T['f']['liq']) ? $T['f']['liq'] : null;
                $x['e_vol24'] = isset($T['f']['vol24']) ? $T['f']['vol24'] : null;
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
                $x['error'] = isset($T['error']) ? $T['error'] : 'No data.';
            }
            $L->prefix = '';
            $ctx->tag = '';
            $screened[] = $x;
        }

        // Checks: one per screened token.
        $checks = [];
        $tally = ['ok' => 0, 'high' => 0, 'critical' => 0, 'none' => 0];
        foreach ($screened as $k => $x) {
            $label = Token::stripNums($x['symbol'] !== '' ? $x['symbol'] : short_addr($x['mint'])) . self::named($x);
            if (!$x['ok']) {
                $tally['none']++;
                $checks[] = Risk::check('graduate_' . $k, $label, 'unknown', 'Its curve on ' . self::PADS[$x['pad']] . ' is ' . $L->t($x['e_g']) . ' full. ' . self::sentence($x['error']), [$x['e_g']]);
                continue;
            }
            $st = in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail');
            $tally[$st === 'pass' ? 'ok' : ($st === 'warn' ? 'high' : 'critical')]++;
            $checks[] = Risk::check('graduate_' . $k, $label, $st, self::line($x, $L), [$x['e_score'], $x['e_g'], $x['e_vol'], $x['e_liq']]);
        }

        // Tables.
        $tables = [];
        $rows = [];
        foreach (array_slice($curve, 0, self::ROWS) as $c) {
            $rows[] = [
                ['tok' => ['symbol' => $c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']), 'name' => $c['name'], 'image' => $c['image']]],
                ['t' => self::PADS[$c['pad']], 'sub' => !empty($c['new']) ? 'New since last run' : ''],
                ['e' => $c['e_g']],
                $c['e_vol'] ? ['e' => $c['e_vol']] : 'n/a',
                $c['e_res'] ? ['e' => $c['e_res']] : 'n/a',
                $c['e_age'] ? ['t' => ago($c['created']), 'e' => $c['e_age']] : 'n/a',
                ['run' => $c['mint'], 't' => 'Check'],
            ];
        }
        if ($rows) {
            $tables[] = [
                'title' => 'Closest to graduating',
                'sub' => 'Tokens still on their bonding curve, the fullest curve first. Curve filled is CoinGecko\'s graduation percentage.',
                'cols' => ['Token', 'Launchpad', ['t' => 'Curve filled', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Money in curve', 'num' => true, 'hide' => true], ['t' => 'Age', 'hide' => true], ['t' => 'Action']],
                'rows' => $rows,
            ];
        }
        $rowsS = [];
        foreach ($screened as $x) {
            $badge = !$x['ok'] ? ['badge' => 'unknown', 't' => 'Not checked'] : ['badge' => in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail'), 't' => $x['level'] . ' risk', 'sub' => $x['score'] . '/100', 'e' => $x['e_score']];
            $rowsS[] = [
                ['tok' => ['symbol' => $x['symbol'] !== '' ? $x['symbol'] : short_addr($x['mint']), 'name' => $x['name'], 'image' => $x['image']]],
                ['e' => $x['e_g']],
                $badge,
                $x['e_liq'] ? ['e' => $x['e_liq']] : 'n/a',
                $x['e_vol24'] ? ['e' => $x['e_vol24']] : 'n/a',
                ['run' => $x['mint'], 't' => 'Full check'],
            ];
        }
        if ($rowsS) {
            $tables[] = [
                'title' => 'Closest to graduating, checked',
                'sub' => 'A light token check: printing and freezing powers, honeypot flag, the money in its pools, trading, big holders and a Jupiter buy and sell back.',
                'cols' => ['Token', ['t' => 'Curve filled', 'num' => true], 'Risk', ['t' => 'Money in pools', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Action']],
                'rows' => $rowsS,
            ];
        }
        $rowsG = [];
        foreach (array_slice($grad, 0, self::ROWS) as $c) {
            $rowsG[] = [
                ['tok' => ['symbol' => $c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint']), 'name' => $c['name'], 'image' => $c['image']]],
                ['t' => self::PADS[$c['pad']], 'sub' => !empty($c['new']) ? 'New since last run' : ''],
                ['t' => ago($c['at']), 'e' => $c['e_at']],
                !empty($c['e_vol']) ? ['e' => $c['e_vol']] : 'n/a',
                !empty($c['e_liq']) ? ['e' => $c['e_liq']] : 'n/a',
                ['run' => $c['mint'], 't' => 'Check'],
            ];
        }
        if ($rowsG) {
            $tables[] = [
                'title' => 'Graduated in the last day',
                'sub' => 'Tokens whose curve filled, so their money moved to a normal trading pool. Newest first.',
                'cols' => ['Token', 'Launchpad', 'Graduated', ['t' => '24h volume', 'num' => true], ['t' => 'Money in pools now', 'num' => true, 'hide' => true], ['t' => 'Action']],
                'rows' => $rowsG,
            ];
        }
        $rowsP = [];
        foreach ($pads as $p) {
            $rowsP[] = [['t' => $p['name']], ['e' => $p['e_n']], ['e' => $p['e_vol']], ['t' => (string) $p['near']], ['t' => (string) $p['grad']]];
        }
        $tables[] = [
            'title' => 'Launchpads',
            'sub' => 'The busiest pools CoinGecko lists on each launchpad.',
            'cols' => ['Launchpad', ['t' => 'Pools read', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Close to graduating', 'num' => true], ['t' => 'Graduated in a day', 'num' => true, 'hide' => true]],
            'rows' => $rowsP,
        ];

        $slim = function (array $c) {
            return array_intersect_key($c, array_flip(['mint', 'pad', 'symbol', 'name', 'g', 'at', 'new', 'e_g', 'e_vol', 'e_res', 'e_age', 'e_at', 'e_liq']));
        };
        $levelOf = [];
        foreach ($screened as $x) {
            if ($x['ok']) {
                $levelOf[$x['mint']] = $x['level'];
            }
        }
        $data = [
            'at' => $now,
            'first_run' => $first,
            'curve' => array_map($slim, array_slice($curve, 0, self::ROWS)),
            'graduated' => array_map($slim, array_slice($grad, 0, self::ROWS)),
            'screened' => array_map(function ($x) {
                return array_intersect_key($x, array_flip(['mint', 'pad', 'symbol', 'name', 'g', 'ok', 'error', 'level', 'score', 'e_score', 'e_g', 'e_vol', 'e_liq', 'e_vol24', 'failed', 'warned']));
            }, $screened),
            'new_near' => array_map(function ($c) use ($levelOf) {
                return ['mint' => $c['mint'], 'symbol' => $c['symbol'], 'pad' => self::PADS[$c['pad']], 'g' => $c['g'], 'e_g' => isset($c['e_g']) ? $c['e_g'] : null, 'level' => isset($levelOf[$c['mint']]) ? $levelOf[$c['mint']] : null];
            }, $newNear),
            'new_grad' => array_map(function ($c) {
                return ['mint' => $c['mint'], 'symbol' => $c['symbol'], 'pad' => self::PADS[$c['pad']], 'e_at' => isset($c['e_at']) ? $c['e_at'] : null];
            }, $newGrad),
            'tally' => $tally,
            'no_progress' => $none,
            'tables' => $tables,
            'charts' => [],
        ];
        return ['ok' => true, 'subject' => ['name' => 'Solana launchpad tokens close to graduating', 'symbol' => 'LAUNCHPAD', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $w = function ($n) {
            return isset(self::WORDS[$n]) ? self::WORDS[$n] : 'several';
        };
        $sym = function (array $c) {
            return '**' . Token::stripNums($c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint'])) . '**';
        };
        $p = [];
        $top = $d['curve'] ? $d['curve'][0] : null;
        if ($top) {
            $p[] = $sym($top) . self::named($top) . ' on ' . self::PADS[$top['pad']] . ' is the closest to graduating: its bonding curve is ' . $L->t($top['e_g']) . ' full' . ($L->has($top['e_vol']) ? ', with ' . $L->t($top['e_vol']) . ' of trading over 24h' : '') . '.';
        }
        $p[] = 'Of the ' . $t('tokens') . ' tokens read on ' . $t('pads') . ' launchpads, ' . $t('curve') . ' are still on their curve' . ($L->v(isset($f['near']) ? $f['near'] : null) ? ' and ' . $t('near') . ' are at least ⟦' . self::NEAR . '%⟧ full.' : '; none is ⟦' . self::NEAR . '%⟧ full yet.');
        if ($d['graduated']) {
            $p[] = $t('grad') . ' graduated in the last ⟦' . self::RECENT . '⟧ hours, among them ' . Token::listJoin(array_map($sym, array_slice($d['graduated'], 0, 3))) . '.';
        } else {
            $p[] = 'None of the tokens read graduated in the last ⟦' . self::RECENT . '⟧ hours.';
        }
        if (!$d['first_run']) {
            $nn = count($d['new_near']);
            $ng = count($d['new_grad']);
            if ($nn || $ng) {
                $bits = [];
                if ($nn) {
                    $bits[] = $t('new_near') . ' newly at least ⟦' . self::NEAR . '%⟧ full';
                }
                if ($ng) {
                    $bits[] = $t('new_grad') . ' newly graduated';
                }
                $p[] = 'Since the last run at ' . $t('prev_at') . ': ' . Token::listJoin($bits) . '.';
            } else {
                $p[] = 'Nothing new crossed the line or graduated since the last run at ' . $t('prev_at') . '.';
            }
        } else {
            $p[] = 'This is the first launchpad run. The next one will flag what is new.';
        }
        $tl = $d['tally'];
        $ns = count($d['screened']);
        if ($ns) {
            $parts = [];
            if ($tl['ok']) {
                $parts[] = $w($tl['ok']) . ' Low or Moderate';
            }
            if ($tl['high']) {
                $parts[] = $w($tl['high']) . ' High';
            }
            if ($tl['critical']) {
                $parts[] = $w($tl['critical']) . ' Critical';
            }
            if (count($parts) === 1 && !$tl['none']) {
                $p[] = 'A quick check of the ' . $w($ns) . ' closest: ' . ($ns === 1 ? 'it rates ' : 'all ' . $w($ns) . ' rate ') . preg_replace('/^\S+ /', '', $parts[0]) . ' risk.';
            } else {
                $p[] = 'A quick check of the ' . $w($ns) . ' closest: ' . ($parts ? Token::listJoin($parts) . ' risk' : 'none could be scored') . ($tl['none'] ? ($parts ? ', and ' : '; ') . $w($tl['none']) . ' had no data yet' : '') . '.';
            }
        }

        $sections = [];
        if ($d['curve']) {
            $lines = [];
            foreach (array_slice($d['curve'], 0, self::LIST) as $c) {
                $bits = ['curve ' . $L->t($c['e_g']) . ' full'];
                if ($L->has($c['e_vol'])) {
                    $bits[] = $L->t($c['e_vol']) . ' traded over 24h';
                }
                if ($L->has($c['e_res'])) {
                    $bits[] = $L->t($c['e_res']) . ' in the curve';
                }
                if ($L->has(isset($c['e_age']) ? $c['e_age'] : null)) {
                    $bits[] = 'launched ' . $L->t($c['e_age']) . ' ago';
                }
                $lines[] = '- ' . $sym($c) . self::named($c) . ', ' . self::PADS[$c['pad']] . ': ' . Token::listJoin($bits) . '.' . (!empty($c['new']) ? ' New since the last run.' : '');
            }
            $sections[] = ['title' => 'Closest to graduating', 'md' => implode("\n", $lines)];
        }
        if ($d['screened']) {
            $lines = [];
            foreach ($d['screened'] as $x) {
                $lines[] = '- ' . $sym($x) . self::named($x) . ': ' . ($x['ok'] ? self::line($x, $L) : 'curve ' . $L->t($x['e_g']) . ' full. ' . self::sentence($x['error']));
            }
            $sections[] = ['title' => 'Closest to graduating, checked', 'md' => implode("\n", $lines)];
        }
        if ($d['graduated']) {
            $lines = [];
            foreach (array_slice($d['graduated'], 0, self::LIST) as $c) {
                $bits = [];
                if ($L->has(isset($c['e_liq']) ? $c['e_liq'] : null)) {
                    $bits[] = $L->t($c['e_liq']) . ' in its trading pools now';
                }
                if ($L->has(isset($c['e_vol']) ? $c['e_vol'] : null)) {
                    $bits[] = $L->t($c['e_vol']) . ' traded over 24h';
                }
                $lines[] = '- ' . $sym($c) . self::named($c) . ', ' . self::PADS[$c['pad']] . ': graduated ' . $L->t($c['e_at']) . ' ago' . ($bits ? '; ' . Token::listJoin($bits) : '') . '.' . (!empty($c['new']) ? ' New since the last run.' : '');
            }
            $sections[] = ['title' => 'Graduated in the last day', 'md' => implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read the launchpad radar', 'md' => implode("\n", [
            '- **Most launchpad tokens lose most of their value, many within hours.** Graduating is not a sign of safety. Creators and early buyers often sell soon after the move to a normal pool.',
            '- A bonding curve sets the price by formula: every buy raises it, every sale lowers it. When the curve is full, the token graduates and its money moves to a normal trading pool.',
            '- Curve filled is CoinGecko\'s graduation percentage. A curve can also empty again when buyers sell, so a token close to the line may never graduate.',
            '- This reads the busiest pools CoinGecko lists on each launchpad, not every new token. The quick check covers only the closest few; run a full token check before you buy anything.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $new = isset($rep['data']['new_near']) ? $rep['data']['new_near'] : [];
        $hot = array_values(array_filter($new, function ($c) {
            return isset($c['g']) && $c['g'] >= self::ALERT;
        }));
        if (!$hot) {
            return null;
        }
        $bits = [];
        foreach (array_slice($hot, 0, 4) as $c) {
            $bits[] = ($c['symbol'] !== '' ? $c['symbol'] : short_addr($c['mint'])) . ' (' . $c['pad'] . ', curve ' . Format::pct($c['g'], false) . ' full' . ($c['level'] ? ', ' . $c['level'] . ' risk' : ', not checked') . ')';
        }
        return 'About to graduate: ' . Token::listJoin($bits) . (count($hot) > 4 ? ' and more' : '') . '. Most launchpad tokens lose most of their value; check before you buy.';
    }

    // One checked token in prose: risk, score, curve, trading and what failed.
    private static function line(array $x, Ledger $L): string
    {
        $s = '**' . $x['level'] . ' risk**, with a risk score of ' . $L->t($x['e_score']) . '. Its curve on ' . self::PADS[$x['pad']] . ' is ' . $L->t($x['e_g']) . ' full';
        $m = [];
        if ($L->has($x['e_liq'])) {
            $m[] = $L->t($x['e_liq']) . ' in its trading pools';
        }
        if ($L->has($x['e_vol'])) {
            $m[] = $L->t($x['e_vol']) . ' of trading on that pool over 24h';
        }
        $s .= $m ? ', with ' . Token::listJoin($m) . '.' : '.';
        if ($x['failed']) {
            $s .= ' Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
        }
        if ($x['warned']) {
            $s .= ' Needs caution: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['warned'])) . '.';
        }
        return $s;
    }

    // " (Name)" after a ticker, left out when the name only repeats the ticker.
    private static function named(array $c): string
    {
        $n = isset($c['name']) ? trim((string) $c['name']) : '';
        return $n === '' || strcasecmp($n, (string) $c['symbol']) === 0 ? '' : ' (' . Token::stripNums($n) . ')';
    }

    private static function sentence($s): string
    {
        $s = trim((string) $s);
        return $s === '' ? '' : Token::stripNums(rtrim($s, '.') . '.');
    }
}
