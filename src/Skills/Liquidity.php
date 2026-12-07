<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;

// Rug pull watch: is money being taken out of a token's trading pools?
// Reads the token's largest pools on CoinGecko, then each pool's liquidity events
// (money added to or taken out of the pool, with the wallet that did it). CoinGecko
// records these events only on some DEXes, so pools on other DEXes are listed as not
// watched. The main measure is the share of a pool's money taken out in the last 24h:
// money taken out divided by money taken out plus the money in the pool now.
class Liquidity
{
    const POOLS = 5;        // largest pools read
    const EXTRA = 3;        // more pools tried on DEXes where CoinGecko records events, when the largest are not watched
    const PER_PAGE = 50;    // events read per pool, the endpoint maximum
    const PULL_FAIL = 50;   // percent of a pool's money taken out in 24h that fails the check
    const PULL_WARN = 20;   // percent that needs caution
    const COVER = 50;       // percent of the token's pool money that should sit in watched pools
    const ROWS = 15;
    const FLOW_DAYS = 7;    // window of the money in versus money out check
    // DEXes where CoinGecko answered with events in testing (December 2026). Others are tried too.
    const TRACKED = ['pumpswap', 'meteora-damm-v2'];

    public static function meta(): array
    {
        return [
            'kind' => 'liquidity',
            'label' => 'Rug pull watch',
            'cmd' => 'rugwatch',
            'emoji' => "\u{1F6B0}",
            'mcp' => 'rug_pull_watch',
            'needs' => 'token',
            'optional' => false,
            'match' => '/\b(?:rug ?pull watch|rug ?watch|liquidity (?:pulls?|removals?|events?|watch|withdrawals?)|(?:pulled|removed|pulling|removing) (?:the )?liquidity|who (?:pulled|removed) (?:the )?liquidity)\b/',
            'plan' => 'Plan: read the token\'s largest trading pools on CoinGecko, then the money added to and taken out of each pool, and measure how much was taken out in the last 24 hours.',
            'blurb' => 'Watches the money in a token\'s trading pools: who added money, who took it out, and whether a big share was pulled out in the last day (a rug pull).',
            'every' => null,
            'example' => 'BONK',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Rug pull watch, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        $res = self::resolveToken($ctx, $opt, 'watch', 'watches');
        if (isset($res['error'])) {
            return ['ok' => false, 'error' => $res['error']];
        }
        $mint = $res['mint'];

        $s = $ctx->begin('fetch', 'Reading the token\'s trading pools from CoinGecko');
        $r = $ctx->cg->batch(['pools' => CoinGecko::sPools($mint), 'token' => CoinGecko::sToken($mint)]);
        if (!$r['pools']['ok']) {
            $ctx->end($s, 'error', 'No pool list: ' . $r['pools']['error']);
            return ['ok' => false, 'error' => $r['pools']['status'] === 404 ? 'CoinGecko has no trading pools for this address. It may be a wallet rather than a token mint, or a token that does not trade on a Solana DEX.' : 'CoinGecko did not return the token\'s pools: ' . $r['pools']['error']];
        }
        $pc = $r['pools']['call'];
        $pools = [];
        foreach ((array) dig($r['pools']['json'], 'data', []) as $i => $p) {
            $a = isset($p['attributes']) ? $p['attributes'] : [];
            if (empty($a['address'])) {
                continue;
            }
            $pools[] = [
                'i' => $i, 'address' => (string) $a['address'], 'name' => trim((string) (isset($a['name']) ? $a['name'] : '')),
                'dex' => (string) dig($p, 'relationships.dex.data.id', ''), 'liq' => (float) num(isset($a['reserve_in_usd']) ? $a['reserve_in_usd'] : 0),
                'status' => 'skipped', 'error' => null, 'call' => null, 'events' => [], 'more' => false,
            ];
        }
        if (!$pools) {
            $ctx->end($s, 'error', 'No pools');
            return ['ok' => false, 'error' => 'CoinGecko lists no trading pools for this token, so there is no money to watch.'];
        }
        usort($pools, function ($a, $b) {
            return $b['liq'] <=> $a['liq'];
        });
        $ta = $r['token']['ok'] ? (array) dig($r['token']['json'], 'data.attributes', []) : [];
        $symbol = ltrim(strtoupper(trim((string) (!empty($ta['symbol']) ? $ta['symbol'] : $res['symbol']))), '$');
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : short_addr($mint);
        $name = !empty($ta['name']) ? (string) $ta['name'] : $symbol;
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null;
        $ctx->end($s, 'ok', count($pools) . ' pools, the largest on ' . Token::dexName($pools[0]['dex']));

        // Which pools to read: the largest, plus a few on DEXes CoinGecko is known to record when none of the largest is one of them.
        $pick = array_slice(array_keys($pools), 0, self::POOLS);
        $hasTracked = false;
        foreach ($pick as $k) {
            if (in_array($pools[$k]['dex'], self::TRACKED, true)) {
                $hasTracked = true;
            }
        }
        if (!$hasTracked) {
            $extra = 0;
            foreach ($pools as $k => $p) {
                if ($extra < self::EXTRA && !in_array($k, $pick, true) && in_array($p['dex'], self::TRACKED, true)) {
                    $pick[] = $k;
                    $extra++;
                }
            }
        }

        $s = $ctx->begin('fetch', 'Reading money added to and taken out of ' . count($pick) . ' pools');
        $specs = [];
        foreach ($pick as $k) {
            $p = $pools[$k];
            $specs[$k] = ['path' => '/onchain/networks/solana/pools/' . $p['address'] . '/liquidity_events', 'params' => ['per_page' => self::PER_PAGE], 'ttl' => 120, 'label' => 'Money added and taken out, pool ' . ($p['name'] !== '' ? $p['name'] : short_addr($p['address'])) . ' (' . Token::dexName($p['dex']) . ')', 'docs' => 'pool-liquidity-events-contract-address'];
        }
        $nTracked = 0;
        $nEvents = 0;
        foreach ($ctx->cg->batch($specs) as $k => $x) {
            if ($x['ok']) {
                $pools[$k]['status'] = 'tracked';
                $pools[$k]['call'] = $x['call'];
                $pools[$k]['more'] = (string) dig($x['json'], 'meta.next_cursor', '') !== '';
                foreach ((array) dig($x['json'], 'data', []) as $j => $ev) {
                    $a = isset($ev['attributes']) ? $ev['attributes'] : [];
                    $kind = isset($a['kind']) ? (string) $a['kind'] : '';
                    $usd = num(isset($a['volume_in_usd']) ? $a['volume_in_usd'] : null);
                    $at = !empty($a['block_timestamp']) ? strtotime((string) $a['block_timestamp']) : false;
                    if (!in_array($kind, ['add', 'remove'], true) || $usd === null || !$at) {
                        continue;
                    }
                    $pools[$k]['events'][] = ['j' => $j, 'kind' => $kind, 'usd' => (float) $usd, 'wallet' => (string) (isset($a['tx_from_address']) ? $a['tx_from_address'] : ''), 'at' => (int) $at, 'tx' => (string) (isset($a['tx_hash']) ? $a['tx_hash'] : '')];
                }
                $nTracked++;
                $nEvents += count($pools[$k]['events']);
            } elseif ($x['status'] === 400) {
                $pools[$k]['status'] = 'untracked';
                $pools[$k]['error'] = $x['error'];
            } else {
                $pools[$k]['status'] = 'error';
                $pools[$k]['error'] = $x['error'];
            }
        }
        $ctx->end($s, $nTracked ? 'ok' : 'warn', $nTracked . ' of ' . count($pick) . ' pools watched by CoinGecko, ' . $nEvents . ' events read');

        // Totals across every pool on the list.
        $liqAll = 0.0;
        foreach ($pools as $p) {
            $liqAll += $p['liq'];
        }
        $f['pools'] = $L->derive('Trading pools listed', count($pools), 'count', 'Pools in the response', [], ['call' => $pc, 'path' => 'data[*].attributes.address']);
        $f['liq_all'] = $L->derive('Money in all listed pools', round($liqAll, 2), 'usd_c', 'Sum of reserve_in_usd over the listed pools', [], ['call' => $pc, 'path' => 'data[*].attributes.reserve_in_usd']);

        // Per pool measures.
        $all = [];
        $liqTracked = 0.0;
        foreach ($pick as $k) {
            $p = $pools[$k];
            $tag = 'Pool ' . ($p['name'] !== '' ? $p['name'] : short_addr($p['address'])) . ' (' . Token::dexName($p['dex']) . ')';
            $pools[$k]['tag'] = $tag;
            $pools[$k]['e_liq'] = $L->add($pc, $tag . ': money in the pool now', round($p['liq'], 2), 'usd_c', 'data.' . $p['i'] . '.attributes.reserve_in_usd');
            if ($p['status'] !== 'tracked') {
                continue;
            }
            $liqTracked += $p['liq'];
            $lc = $p['call'];
            $ev = $p['events'];
            $add = 0.0;
            $rem = 0.0;
            $nAdd = 0;
            $nRem = 0;
            $rem24 = 0.0;
            $oldest = null;
            foreach ($ev as $e) {
                if ($e['kind'] === 'add') {
                    $add += $e['usd'];
                    $nAdd++;
                } else {
                    $rem += $e['usd'];
                    $nRem++;
                    if ($e['at'] >= $now - 86400) {
                        $rem24 += $e['usd'];
                    }
                }
                $oldest = $oldest === null ? $e['at'] : min($oldest, $e['at']);
                $all[] = $e + ['k' => $k];
            }
            $o = ['call' => $lc, 'path' => 'data[*].attributes.volume_in_usd'];
            $pools[$k]['e_n'] = $L->derive($tag . ': events read', count($ev), 'count', 'Liquidity events in the response', [], ['call' => $lc, 'path' => 'data']);
            $pools[$k]['complete'] = !$p['more'] || ($oldest !== null && $oldest <= $now - 86400);
            if (!$ev) {
                continue;
            }
            $pools[$k]['e_span'] = $L->derive($tag . ': time covered by the events read', round(($now - $oldest) / 3600, 2), 'hours', 'Now minus the block time of the oldest event read', [], ['call' => $lc, 'path' => 'data[last].attributes.block_timestamp']);
            $pools[$k]['e_add'] = $L->derive($tag . ': money added', round($add, 2), 'usd_c', 'Sum of volume_in_usd over the add events read', [], $o);
            $pools[$k]['e_rem'] = $L->derive($tag . ': money taken out', round($rem, 2), 'usd_c', 'Sum of volume_in_usd over the remove events read', [], $o);
            $pools[$k]['e_nadd'] = $L->derive($tag . ': times money was added', $nAdd, 'count', 'Add events read', [], ['call' => $lc, 'path' => 'data[*].attributes.kind']);
            $pools[$k]['e_nrem'] = $L->derive($tag . ': times money was taken out', $nRem, 'count', 'Remove events read', [], ['call' => $lc, 'path' => 'data[*].attributes.kind']);
            $pools[$k]['rem24'] = $rem24;
            $pools[$k]['e_rem24'] = $L->derive($tag . ': money taken out in the last 24h', round($rem24, 2), 'usd_c', 'Sum of volume_in_usd over the remove events of the last 24 hours', [], $o);
            if ($rem24 + $p['liq'] > 0) {
                $pools[$k]['share24'] = round($rem24 / ($rem24 + $p['liq']) * 100, 2);
                $pools[$k]['e_share24'] = $L->derive($tag . ': share of the pool\'s money taken out in the last 24h', $pools[$k]['share24'], 'pct_abs', 'Money taken out in the last 24 hours divided by that amount plus the money in the pool now', [$pools[$k]['e_rem24'], $pools[$k]['e_liq']]);
            }
        }
        $tracked = array_values(array_filter($pools, function ($p) {
            return $p['status'] === 'tracked';
        }));
        $untracked = array_values(array_filter($pools, function ($p) {
            return in_array($p['status'], ['untracked', 'error'], true);
        }));
        if ($tracked) {
            $f['tracked'] = $L->derive('Pools CoinGecko watches', count($tracked), 'count', 'Pools whose liquidity events endpoint answered', []);
            $f['liq_tracked'] = $L->derive('Money in the watched pools', round($liqTracked, 2), 'usd_c', 'Sum of reserve_in_usd over the watched pools', [], ['call' => $pc, 'path' => 'data[*].attributes.reserve_in_usd']);
            if ($liqAll > 0) {
                $f['cover'] = $L->derive('Share of the token\'s pool money in watched pools', round($liqTracked / $liqAll * 100, 2), 'pct_abs', 'Money in the watched pools divided by the money in all listed pools', [$f['liq_tracked'], $f['liq_all']]);
            }
        }

        // Totals over the watched pools and the largest withdrawals.
        $add = 0.0;
        $rem = 0.0;
        $rem24 = 0.0;
        $add7 = 0.0;
        $rem7 = 0.0;
        $n7 = 0;
        $oldestAll = null;
        foreach ($all as $e) {
            $recent = $e['at'] >= $now - self::FLOW_DAYS * 86400;
            $n7 += $recent ? 1 : 0;
            $oldestAll = $oldestAll === null ? $e['at'] : min($oldestAll, $e['at']);
            if ($e['kind'] === 'add') {
                $add += $e['usd'];
                $add7 += $recent ? $e['usd'] : 0;
            } else {
                $rem += $e['usd'];
                $rem7 += $recent ? $e['usd'] : 0;
                if ($e['at'] >= $now - 86400) {
                    $rem24 += $e['usd'];
                }
            }
        }
        if ($all) {
            $f['events'] = $L->derive('Events read in the watched pools', count($all), 'count', 'Liquidity events read across the watched pools', [$f['tracked']]);
            $f['added'] = $L->derive('Money added to the watched pools', round($add, 2), 'usd_c', 'Sum of volume_in_usd over every add event read', [$f['events']]);
            $f['removed'] = $L->derive('Money taken out of the watched pools', round($rem, 2), 'usd_c', 'Sum of volume_in_usd over every remove event read', [$f['events']]);
            $f['net'] = $L->derive('Difference between money added and taken out', round(abs($add - $rem), 2), 'usd_c', 'Money added minus money taken out, as a size', [$f['added'], $f['removed']]);
            $f['removed24'] = $L->derive('Money taken out of the watched pools in the last 24h', round($rem24, 2), 'usd_c', 'Sum of volume_in_usd over the remove events of the last 24 hours', [$f['events']]);
            $f['span'] = $L->derive('Time covered by the events read', round(($now - $oldestAll) / 3600, 2), 'hours', 'Now minus the block time of the oldest event read in any watched pool', [$f['events']]);
            if ($n7) {
                $f['events7'] = $L->derive('Events in the last ' . self::FLOW_DAYS . ' days', $n7, 'count', 'Events read with a block time in the last ' . self::FLOW_DAYS . ' days', [$f['events']]);
                $f['added7'] = $L->derive('Money added in the last ' . self::FLOW_DAYS . ' days', round($add7, 2), 'usd_c', 'Sum of volume_in_usd over the add events of the window', [$f['events7']]);
                $f['removed7'] = $L->derive('Money taken out in the last ' . self::FLOW_DAYS . ' days', round($rem7, 2), 'usd_c', 'Sum of volume_in_usd over the remove events of the window', [$f['events7']]);
                $f['net7'] = $L->derive('Difference between money added and taken out in the last ' . self::FLOW_DAYS . ' days', round(abs($add7 - $rem7), 2), 'usd_c', 'Money added minus money taken out over the window, as a size', [$f['added7'], $f['removed7']]);
            }
        }
        $removals = array_values(array_filter($all, function ($e) {
            return $e['kind'] === 'remove';
        }));
        usort($removals, function ($a, $b) {
            return $b['usd'] <=> $a['usd'];
        });
        $big = [];
        foreach (array_slice($removals, 0, 3) as $e) {
            $p = $pools[$e['k']];
            $e['e_usd'] = $L->add($p['call'], $p['tag'] . ': withdrawal by ' . short_addr($e['wallet']), round($e['usd'], 2), 'usd_c', 'data.' . $e['j'] . '.attributes.volume_in_usd');
            $e['e_at'] = $L->add($p['call'], $p['tag'] . ': time of the withdrawal by ' . short_addr($e['wallet']), $e['at'], 'time', 'data.' . $e['j'] . '.attributes.block_timestamp');
            $e['e_ago'] = $L->derive($p['tag'] . ': time since the withdrawal by ' . short_addr($e['wallet']), round(($now - $e['at']) / 3600, 2), 'hours', 'Now minus the block time of the withdrawal', [$e['e_at']]);
            $e['pool'] = $p['name'] !== '' ? $p['name'] : short_addr($p['address']);
            $e['dex'] = $p['dex'];
            $big[] = $e;
        }

        // Checks.
        $s = $ctx->begin('score', 'Scoring withdrawals and coverage');
        $checks = [];
        $dexOff = array_values(array_unique(array_map(function ($p) {
            return Token::dexName($p['dex']);
        }, array_filter($untracked, function ($p) {
            return $p['status'] === 'untracked';
        }))));
        if (!$tracked) {
            $checks[] = Risk::check('rug_cover', 'Pools this watch can see', 'unknown', 'CoinGecko does not record money added to or taken out of the largest pools of this token' . ($dexOff ? ' (on ' . Token::listJoin($dexOff) . ')' : '') . ', so there is nothing to watch here. The token check still shows the money in its pools.', []);
        } else {
            $cv = $L->v(isset($f['cover']) ? $f['cover'] : null);
            $st = $cv === null ? 'unknown' : ($cv >= self::COVER ? 'pass' : 'warn');
            if ($liqAll < 1) {
                $st = 'pass';
            }
            $checks[] = Risk::check('rug_cover', 'Pools this watch can see', $st, $liqAll < 1 ? 'CoinGecko records money going in and out for the pools read, and they hold ' . $L->t($f['liq_tracked']) . ' now: the pools are empty.' : 'CoinGecko records money going in and out for pools holding ' . $L->t($f['liq_tracked']) . ($cv !== null ? ', ' . $L->t($f['cover']) . ' of the money in all of this token\'s pools' : '') . '.' . ($st === 'warn' ? ' That is less than ⟦' . self::COVER . '%⟧, so most of the money sits in pools this watch cannot see' . ($dexOff ? ' (on ' . Token::listJoin($dexOff) . ')' : '') . '.' : ''), [$f['liq_tracked'], isset($f['cover']) ? $f['cover'] : null]);

            $worst = null;
            foreach ($tracked as $p) {
                if (isset($p['share24']) && ($worst === null || $p['share24'] > $worst['share24'])) {
                    $worst = $p;
                }
            }
            if ($worst === null || !$L->has(isset($worst['e_share24']) ? $worst['e_share24'] : null)) {
                $checks[] = Risk::check('rug_pull', 'Money taken out in the last 24h', 'pass', 'No money was taken out of the watched pools in the events CoinGecko returned.', []);
            } else {
                $sh = (float) $worst['share24'];
                $st = $sh >= self::PULL_FAIL ? 'fail' : ($sh >= self::PULL_WARN ? 'warn' : 'pass');
                $pn = '**' . Token::stripNums($worst['name'] !== '' ? $worst['name'] : short_addr($worst['address'])) . '**';
                $lead = $worst['complete'] ? '' : 'at least ';
                if ($worst['rem24'] <= 0) {
                    $d = 'No money was taken out of the watched pools in the last 24h.';
                } else {
                    $d = 'In the last 24h, ' . $lead . $L->t($worst['e_rem24']) . ' was taken out of ' . $pn . ', ' . $L->t($worst['e_share24']) . ' of the money it held, leaving ' . $L->t($worst['e_liq']) . ' in it now.';
                    $d .= $st === 'fail' ? ' Half or more of a pool\'s money (⟦' . self::PULL_FAIL . '%⟧) leaving in one day is how a rug pull looks: there may be too little left to sell into.' : ($st === 'warn' ? ' That is more than ⟦' . self::PULL_WARN . '%⟧ in one day. Selling gets harder as money leaves.' : ' That is under ⟦' . self::PULL_WARN . '%⟧, a normal amount.');
                }
                $checks[] = Risk::check('rug_pull', 'Money taken out in the last 24h', $worst['rem24'] <= 0 ? 'pass' : $st, $d, [$worst['e_rem24'], $worst['e_share24'], $worst['e_liq']]);
            }

            if ($L->has(isset($f['events7']) ? $f['events7'] : null)) {
                $out = $rem7 > $add7;
                $checks[] = Risk::check('rug_flow', 'Money in versus money out', $out ? 'warn' : 'pass', 'Over the last ⟦' . self::FLOW_DAYS . '⟧ days, people added ' . $L->t($f['added7']) . ' to the watched pools and took out ' . $L->t($f['removed7']) . ($out ? ': ' . $L->t($f['net7']) . ' more left than came in.' : ($add7 > $rem7 ? ': more came in than left.' : '.')), [$f['added7'], $f['removed7'], $out ? $f['net7'] : null]);
            } elseif ($all) {
                $checks[] = Risk::check('rug_flow', 'Money in versus money out', 'pass', 'No money was added to or taken out of the watched pools in the last ⟦' . self::FLOW_DAYS . '⟧ days.', []);
            } else {
                $checks[] = Risk::check('rug_flow', 'Money in versus money out', 'unknown', 'CoinGecko returned no money added or taken out for the watched pools.', []);
            }
        }
        $ctx->end($s, 'ok', count($checks) . ' checks');

        // Tables.
        $rows = [];
        foreach ($pick as $k) {
            $p = $pools[$k];
            if ($p['status'] === 'tracked') {
                $w = ['badge' => 'pass', 't' => 'Watched'];
            } elseif ($p['status'] === 'untracked') {
                $w = ['badge' => 'unknown', 't' => 'Not recorded', 'sub' => 'CoinGecko does not track this DEX'];
            } else {
                $w = ['badge' => 'unknown', 't' => 'No answer'];
            }
            $rows[] = [
                ['t' => $p['name'] !== '' ? $p['name'] : short_addr($p['address']), 'sub' => Token::dexName($p['dex'])],
                ['e' => $p['e_liq']],
                $w,
                isset($p['e_add']) ? ['e' => $p['e_add']] : '',
                isset($p['e_rem']) ? ['e' => $p['e_rem']] : '',
                isset($p['e_rem24']) ? ['e' => $p['e_rem24']] : '',
            ];
        }
        $data = ['at' => $now, 'mint' => $mint, 'note' => $res['note'], 'tables' => [], 'charts' => [], 'big' => $big, 'dex_off' => $dexOff];
        $data['tables'][] = [
            'title' => 'Pools of ' . $symbol,
            'sub' => 'The largest pools first. Added and taken out cover the latest events CoinGecko returned for each pool.',
            'call' => $pc,
            'cols' => ['Pool', ['t' => 'Money now', 'num' => true], 'Watch', ['t' => 'Added', 'num' => true], ['t' => 'Taken out', 'num' => true], ['t' => 'Out in 24h', 'num' => true]],
            'rows' => $rows,
        ];
        usort($all, function ($a, $b) {
            return $b['at'] <=> $a['at'];
        });
        $rowsE = [];
        foreach (array_slice($all, 0, self::ROWS) as $e) {
            $p = $pools[$e['k']];
            $eu = $L->add($p['call'], $p['tag'] . ': ' . ($e['kind'] === 'add' ? 'money added' : 'money taken out') . ' by ' . short_addr($e['wallet']) . ' at ' . gmdate('M j H:i', $e['at']), round($e['usd'], 2), 'usd_c', 'data.' . $e['j'] . '.attributes.volume_in_usd');
            $rowsE[] = [
                $e['kind'] === 'add' ? ['badge' => 'pass', 't' => 'Added'] : ['badge' => 'warn', 't' => 'Taken out'],
                ['e' => $eu],
                ['t' => $p['name'] !== '' ? $p['name'] : short_addr($p['address']), 'sub' => Token::dexName($p['dex'])],
                $e['wallet'] !== '' ? ['addr' => $e['wallet']] : '',
                ['t' => ago($e['at']), 'sub' => gmdate('M j, H:i', $e['at']) . ' UTC'],
                $e['wallet'] !== '' ? ['href' => '/?kind=wallet&address=' . rawurlencode($e['wallet']), 't' => 'Scan wallet'] : '',
            ];
        }
        if ($rowsE) {
            $data['tables'][] = [
                'title' => 'Latest money added and taken out',
                'sub' => 'Newest first, across the watched pools. The amount is both sides of the pool together, in US dollars at the time.',
                'cols' => ['What', ['t' => 'Amount', 'num' => true], 'Pool', 'Wallet', 'When', ['t' => 'Action']],
                'rows' => $rowsE,
            ];
        }
        $data['pools'] = array_map(function ($k) use ($pools) {
            return $pools[$k];
        }, $pick);
        return ['ok' => true, 'subject' => ['name' => $name, 'symbol' => $symbol, 'image' => $image, 'mint' => $mint], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $sym = '**' . Token::stripNums((string) $T['subject']['symbol']) . '**';
        $chk = [];
        foreach ($T['checks'] as $c) {
            $chk[$c['key']] = $c;
        }
        $pull = isset($chk['rug_pull']) ? $chk['rug_pull'] : null;
        $p = [];
        if (!$L->has(isset($f['tracked']) ? $f['tracked'] : null)) {
            $p[] = '**Nothing to watch.** CoinGecko does not record money added to or taken out of the largest pools of ' . $sym . ($d['dex_off'] ? ', which trade on ' . Token::listJoin($d['dex_off']) : '') . '. The ' . $L->t($f['liq_all']) . ' in its pools can still be read in the token check.';
        } else {
            $head = ['fail' => '**Money is being pulled out.**', 'warn' => '**Some money was taken out.**', 'pass' => '**No large withdrawal.**'];
            $st = $pull ? $pull['status'] : 'pass';
            $p[] = (isset($head[$st]) ? $head[$st] : '') . ' ' . ($pull ? $pull['detail'] : '');
            if ($L->has(isset($f['events']) ? $f['events'] : null)) {
                $p[] = 'Across the watched pools of ' . $sym . ', the ' . $L->t($f['events']) . ' latest events, over the last ' . $L->t($f['span']) . ', ' . self::flow($L, $f['added'], $f['removed']) . '.';
            }
            if ($d['big']) {
                $b = $d['big'][0];
                $p[] = 'The biggest withdrawal was ' . $L->t($b['e_usd']) . ' by wallet `' . short_addr($b['wallet']) . '`, ' . $L->t($b['e_ago']) . ' ago.';
            }
            if ($L->has(isset($f['cover']) ? $f['cover'] : null) && $L->v($f['cover']) < self::COVER) {
                $p[] = 'Only ' . $L->t($f['cover']) . ' of the token\'s pool money sits in pools this watch can see.';
            }
        }
        $sections = [];
        $lines = [];
        foreach ($d['pools'] as $x) {
            $pn = '**' . Token::stripNums($x['name'] !== '' ? $x['name'] : short_addr($x['address'])) . '** on ' . Token::dexName($x['dex']);
            if ($x['status'] === 'untracked') {
                $lines[] = '- ' . $pn . ', holding ' . $L->t($x['e_liq']) . ': not watched. CoinGecko does not record money going in and out on this DEX.';
            } elseif ($x['status'] === 'error') {
                $lines[] = '- ' . $pn . ', holding ' . $L->t($x['e_liq']) . ': CoinGecko did not answer for this pool.';
            } elseif (empty($x['events'])) {
                $lines[] = '- ' . $pn . ', holding ' . $L->t($x['e_liq']) . ': watched, with no money added or taken out in the events returned.';
            } else {
                $bits = [];
                $bits[] = $L->v($x['e_nadd']) > 0 ? 'money was added ' . $L->t($x['e_nadd']) . ($L->v($x['e_nadd']) == 1 ? ' time (' : ' times (') . $L->t($x['e_add']) . ')' : 'no money was added';
                $bits[] = $L->v($x['e_nrem']) > 0 ? 'taken out ' . $L->t($x['e_nrem']) . ($L->v($x['e_nrem']) == 1 ? ' time (' : ' times (') . $L->t($x['e_rem']) . ')' : 'none was taken out';
                $ln = '- ' . $pn . ', holding ' . $L->t($x['e_liq']) . ': over the last ' . $L->t($x['e_span']) . ', ' . implode(' and ', $bits) . '.';
                if ($x['rem24'] > 0 && isset($x['e_share24'])) {
                    $ln .= ' In the last 24h, ' . ($x['complete'] ? '' : 'at least ') . $L->t($x['e_rem24']) . ' left, ' . $L->t($x['e_share24']) . ' of its money.';
                }
                $lines[] = $ln;
            }
        }
        $sections[] = ['title' => 'Pools watched', 'md' => implode("\n", $lines)];
        if ($d['big']) {
            $lines = [];
            foreach ($d['big'] as $b) {
                $lines[] = '- ' . $L->t($b['e_usd']) . ' taken out of **' . Token::stripNums($b['pool']) . '** on ' . Token::dexName($b['dex']) . ' by wallet `' . short_addr($b['wallet']) . '` at ' . $L->t($b['e_at']) . ', ' . $L->t($b['e_ago']) . ' ago. [Scan this wallet](/?kind=wallet&address=' . $b['wallet'] . ')';
            }
            $sections[] = ['title' => 'Biggest withdrawals', 'md' => implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read the rug pull watch', 'md' => implode("\n", [
            '- A trading pool holds two tokens, for example the token and SOL. That money is what lets you sell. When someone takes their money out of a pool, there is less to sell into.',
            '- A rug pull is when the people behind a token take most of the money out of its pools at once. Holders are then left with a token they can barely sell.',
            '- Taking money out is normal too: people who supply money to pools move it around. What matters is how big a share leaves and how fast.',
            '- The share is the money taken out over the last day divided by that amount plus what is in the pool now. Amounts count both sides of the pool, in US dollars at the time.',
            '- CoinGecko records this only on some DEXes. Pools on other DEXes are listed as not watched; this watch says nothing about them.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        foreach (isset($rep['checks']) ? $rep['checks'] : [] as $c) {
            if ($c['key'] === 'rug_pull' && $c['status'] === 'fail') {
                $sym = isset($rep['subject']['symbol']) ? (string) $rep['subject']['symbol'] : 'A token';
                return 'Rug pull watch: ' . $sym . ' lost half or more of the money in a pool in the last 24 hours.';
            }
        }
        return null;
    }

    // The share of a pool's money taken out in the 24 hours before $now: money taken out divided by that amount plus the
    // money in the pool now, in percent (null when both are zero). $events: liquidity_events data items.
    public static function pullShare(array $events, float $liq, int $now): array
    {
        $rem24 = 0.0;
        foreach ($events as $ev) {
            $a = isset($ev['attributes']) && is_array($ev['attributes']) ? $ev['attributes'] : [];
            $usd = num(isset($a['volume_in_usd']) ? $a['volume_in_usd'] : null);
            $at = !empty($a['block_timestamp']) ? strtotime((string) $a['block_timestamp']) : false;
            if ((isset($a['kind']) ? $a['kind'] : '') === 'remove' && $usd !== null && $at && $at >= $now - 86400) {
                $rem24 += (float) $usd;
            }
        }
        return ['removed24' => round($rem24, 2), 'share' => $rem24 + $liq > 0 ? round($rem24 / ($rem24 + $liq) * 100, 2) : null];
    }

    // A quick look for alarms: the share of each token's main pool money taken out in the last 24 hours, from one
    // token data call for all the tokens and one liquidity events call per token whose main pool is on a DEX
    // CoinGecko records. No ledger here: an alarm that trips runs the full Rug pull watch, whose report carries
    // the evidence. Returns mint => share, money taken out, money in the pool now, pool name and DEX.
    public static function quickPull(array $mints, $cg = null): array
    {
        $mints = array_values(array_unique(array_filter($mints, 'is_sol_address')));
        if (!$mints) {
            return [];
        }
        $cg = $cg ?: new CoinGecko(null);
        $t = $cg->get(['ttl' => 300] + CoinGecko::sTokensMulti(array_slice($mints, 0, 30)));
        if (!$t['ok']) {
            return [];
        }
        $inc = [];
        foreach ((array) dig($t['json'], 'included', []) as $p) {
            if (isset($p['type'], $p['id']) && $p['type'] === 'pool') {
                $inc[$p['id']] = $p;
            }
        }
        $pools = [];
        foreach ((array) dig($t['json'], 'data', []) as $tok) {
            $mint = (string) dig($tok, 'attributes.address', '');
            $pid = (string) dig($tok, 'relationships.top_pools.data.0.id', '');
            if ($mint === '' || !isset($inc[$pid])) {
                continue;
            }
            $dex = (string) dig($inc[$pid], 'relationships.dex.data.id', '');
            $addr = (string) dig($inc[$pid], 'attributes.address', '');
            if ($addr === '' || !in_array($dex, self::TRACKED, true)) {
                continue;
            }
            $pools[$mint] = ['address' => $addr, 'name' => trim((string) dig($inc[$pid], 'attributes.name', '')), 'dex' => $dex, 'liq' => (float) num(dig($inc[$pid], 'attributes.reserve_in_usd', 0))];
        }
        if (!$pools) {
            return [];
        }
        $specs = [];
        foreach ($pools as $mint => $p) {
            $specs[$mint] = ['path' => '/onchain/networks/solana/pools/' . $p['address'] . '/liquidity_events', 'params' => ['per_page' => self::PER_PAGE], 'ttl' => 300, 'label' => 'Money added and taken out', 'docs' => 'pool-liquidity-events-contract-address'];
        }
        $out = [];
        $now = time();
        foreach ($cg->batch($specs) as $mint => $x) {
            if ($x['ok']) {
                $out[$mint] = self::pullShare((array) dig($x['json'], 'data', []), $pools[$mint]['liq'], $now) + ['liq' => $pools[$mint]['liq'], 'pool' => $pools[$mint]['name'], 'dex' => $pools[$mint]['dex']];
            }
        }
        return $out;
    }

    // "added $X and took out $Y", leaving out a side with nothing on it.
    private static function flow(Ledger $L, $eAdd, $eRem): string
    {
        $a = (float) $L->v($eAdd);
        $r = (float) $L->v($eRem);
        if ($a > 0 && $r > 0) {
            return 'added ' . $L->t($eAdd) . ' and took out ' . $L->t($eRem);
        }
        return $a > 0 ? 'added ' . $L->t($eAdd) . ' and took nothing out' : 'took out ' . $L->t($eRem) . ' and added nothing';
    }

    // The token: a mint, or a ticker resolved the same way the rest of Proofhound does.
    // Shared with the top traders agent. $verb: 'Name a Solana token to <verb>', 'This <verbs> the first match'.
    public static function resolveToken(Ctx $ctx, array $opt, string $verb, string $verbs): array
    {
        if (!empty($opt['mint']) && is_sol_address((string) $opt['mint'])) {
            return ['mint' => (string) $opt['mint'], 'symbol' => '', 'note' => null];
        }
        $q = trim(preg_replace('/^\$/', '', trim((string) (isset($opt['arg']) ? $opt['arg'] : ''))));
        if ($q === '') {
            return ['error' => 'Name a Solana token to ' . $verb . ', by ticker or mint address, for example BONK.'];
        }
        if (is_sol_address($q)) {
            return ['mint' => $q, 'symbol' => '', 'note' => null];
        }
        $s = $ctx->begin('fetch', 'Finding the Solana mint for ' . strtoupper(mb_substr($q, 0, 30)));
        $t = Resolver::resolveTerm($q, $ctx);
        $mint = null;
        $sym = '';
        $note = null;
        if ($t['type'] === 'choose' && !empty($t['options'])) {
            $mint = $t['options'][0]['mint'];
            $sym = (string) $t['options'][0]['symbol'];
            $note = 'Several Solana tokens use the ticker ' . strtoupper($q) . '. This ' . $verbs . ' the first match, ranked by CoinGecko listing and liquidity; give the mint to pick another.';
        } elseif ($t['type'] === 'token') {
            $mint = $t['mint'];
            $sym = isset($t['symbol']) ? (string) $t['symbol'] : '';
        }
        if ($mint === null) {
            $ctx->end($s, 'error', 'No Solana token matches');
            return ['error' => isset($t['note']) ? $t['note'] : 'No Solana token matches ' . $q . '. Try the mint address.'];
        }
        $ctx->end($s, 'ok', ($sym !== '' ? strtoupper($sym) . ', ' : '') . 'mint ' . short_addr($mint));
        return ['mint' => $mint, 'symbol' => $sym, 'note' => $note];
    }
}
