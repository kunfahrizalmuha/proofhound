<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Resolver;
use Proofhound\Risk;

// Whale tracker: are the largest holders of a Solana token accumulating or distributing?
// Reads CoinGecko's top holders (with trade history where CoinGecko has it) and the holder
// count history. Each run stores a snapshot of the top list in holder_snapshots and compares
// it with the latest snapshot that is about an hour old or older: who added, who reduced,
// who entered or left the top list, and how the top 10's share of supply moved.
class Whales
{
    const HOLDERS = 40;  // CoinGecko's maximum for Solana tokens
    const GAP = 3000;    // seconds an earlier snapshot must be old before it is compared
    const MOVE = 1.0;    // percent of a holder's own balance that counts as added or reduced
    const FLAT = 0.1;    // points of supply: a smaller move in the top 10 share reads as steady
    const KEEP = 90;     // days of snapshots kept per token
    const ROWS = 12;

    public static function meta(): array
    {
        return [
            'kind' => 'whales',
            'label' => 'Whale watch',
            'cmd' => 'whales',
            'emoji' => "\u{1F40B}",
            'mcp' => 'whale_tracker',
            'needs' => 'token',
            'optional' => false,
            'match' => '/\b(?:whales?|whale tracker|top holders? (?:are |is )?(?:accumulating|distributing|buying|selling)|who(?:\'s| is) (?:accumulating|distributing|buying up))\b/',
            'plan' => 'Plan: read the token\'s top holders and holder count history on CoinGecko, compare them with the last snapshot, and measure whether the largest holders are accumulating or distributing.',
            'blurb' => 'The biggest holders of a token, compared with last time: who bought more, who sold, and who is new in the top list.',
            'every' => null,
            'example' => 'BONK',
        ];
    }

    public static function title(array $T): string
    {
        $sym = isset($T['subject']['symbol']) ? (string) $T['subject']['symbol'] : '';
        return 'Whale watch, ' . ($sym !== '' ? $sym . ', ' : '') . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        // The token: a mint, or a ticker resolved the same way the rest of Proofhound does.
        $mint = !empty($opt['mint']) && is_sol_address((string) $opt['mint']) ? (string) $opt['mint'] : null;
        $sym = '';
        $note = null;
        if ($mint === null) {
            $q = trim(preg_replace('/^\$/', '', trim((string) (isset($opt['arg']) ? $opt['arg'] : ''))));
            if ($q === '') {
                return ['ok' => false, 'error' => 'Name a Solana token to track, by ticker or mint address, for example BONK.'];
            }
            if (is_sol_address($q)) {
                $mint = $q;
            } else {
                $s = $ctx->begin('fetch', 'Finding the Solana mint for ' . strtoupper(mb_substr($q, 0, 30)));
                $t = Resolver::resolveTerm($q, $ctx);
                if ($t['type'] === 'choose' && !empty($t['options'])) {
                    $mint = $t['options'][0]['mint'];
                    $sym = (string) $t['options'][0]['symbol'];
                    $note = 'Several Solana tokens use the ticker ' . strtoupper($q) . '. This tracks the first match, ranked by CoinGecko listing and liquidity; give the mint to pick another.';
                } elseif ($t['type'] === 'token') {
                    $mint = $t['mint'];
                    $sym = isset($t['symbol']) ? (string) $t['symbol'] : '';
                }
                if ($mint === null) {
                    $ctx->end($s, 'error', 'No Solana token matches');
                    return ['ok' => false, 'error' => isset($t['note']) ? $t['note'] : 'No Solana token matches ' . $q . '. Try the mint address.'];
                }
                $ctx->end($s, 'ok', ($sym !== '' ? strtoupper($sym) . ', ' : '') . 'mint ' . short_addr($mint));
            }
        }

        $s = $ctx->begin('fetch', 'Reading the top holders and the holder count history from CoinGecko');
        $r = $ctx->cg->batch([
            'holders' => ['path' => '/onchain/networks/solana/tokens/' . $mint . '/top_holders', 'params' => ['holders' => self::HOLDERS, 'include_pnl_details' => 'true'], 'ttl' => 300, 'label' => 'Top token holders with trade history', 'docs' => 'top-token-holders-token-address'],
            'token' => CoinGecko::sToken($mint),
            'h7' => ['label' => 'Holder count history, 7 days'] + CoinGecko::sHoldersChart($mint, '7'),
            'h30' => ['label' => 'Holder count history, 30 days'] + CoinGecko::sHoldersChart($mint, '30'),
        ]);
        if (!$r['holders']['ok']) {
            $ctx->end($s, 'error', 'No holder list: ' . $r['holders']['error']);
            return ['ok' => false, 'error' => $r['holders']['status'] === 404 ? 'CoinGecko has no holder data for this address. It may be a wallet rather than a token mint, or a token that does not trade on a Solana DEX.' : 'CoinGecko did not return the top holders: ' . $r['holders']['error']];
        }
        $hc = $r['holders']['call'];
        $H = [];
        foreach ((array) dig($r['holders']['json'], 'data.attributes.holders', []) as $i => $h) {
            if (!is_array($h) || empty($h['address']) || num(isset($h['amount']) ? $h['amount'] : null) === null) {
                continue;
            }
            $label = trim((string) (isset($h['label']) ? $h['label'] : ''));
            $H[] = [
                'i' => $i, 'rank' => (int) (isset($h['rank']) ? $h['rank'] : count($H) + 1), 'address' => (string) $h['address'],
                'raw' => (string) $h['amount'], 'amount' => (float) num($h['amount']), 'pct' => num(isset($h['percentage']) ? $h['percentage'] : null),
                'value' => num(isset($h['value']) ? $h['value'] : null), 'label' => $label, 'kind' => self::kind($label),
                'buys' => num(isset($h['total_buy_count']) ? $h['total_buy_count'] : null), 'sells' => num(isset($h['total_sell_count']) ? $h['total_sell_count'] : null),
                'move' => null, 'rel' => null, 'd' => null, 'e_pct' => null, 'e_val' => null, 'e_rel' => null, 'e_d' => null, 'e_dv' => null,
            ];
        }
        if (!$H) {
            $ctx->end($s, 'error', 'Empty holder list');
            return ['ok' => false, 'error' => 'CoinGecko returned an empty holder list for this token.'];
        }
        $answered = 0;
        foreach ($r as $x) {
            $answered += $x['ok'] ? 1 : 0;
        }
        $ctx->end($s, 'ok', count($H) . ' top holders read; ' . $answered . ' of ' . count($r) . ' CoinGecko endpoints answered');

        $ta = $r['token']['ok'] ? (array) dig($r['token']['json'], 'data.attributes', []) : [];
        $symbol = ltrim(strtoupper(trim((string) (!empty($ta['symbol']) ? $ta['symbol'] : $sym))), '$');
        $symbol = $symbol !== '' ? mb_substr($symbol, 0, 20) : short_addr($mint);
        $name = !empty($ta['name']) ? (string) $ta['name'] : $symbol;
        $image = isset($ta['image_url']) && strpos((string) $ta['image_url'], 'missing') === false ? $ta['image_url'] : null;
        $price = num(isset($ta['price_usd']) ? $ta['price_usd'] : null);
        $f['price'] = $L->add($r['token']['call'], 'Price', $price, 'usd', 'data.attributes.price_usd');

        // Concentration now.
        $top10 = 0.0;
        $top10v = 0.0;
        $all = 0.0;
        foreach ($H as $k => $h) {
            $all += (float) $h['pct'];
            if ($k < 10) {
                $top10 += (float) $h['pct'];
                $top10v += (float) $h['value'];
            }
        }
        $n10 = min(10, count($H));
        $f['top10'] = $L->derive('Supply held by the top 10 holders', round($top10, 4), 'pct_abs', 'Sum of the ' . $n10 . ' largest holder percentages', [], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].percentage']);
        $f['top10_value'] = $L->derive('Value held by the top 10 holders', round($top10v, 2), 'usd_c', 'Sum of the ' . $n10 . ' largest holder values', [], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].value']);
        $f['top_all'] = $L->derive('Supply held by the top ' . count($H) . ' holders', round($all, 4), 'pct_abs', 'Sum of every holder percentage in the list', [], ['call' => $hc, 'path' => 'data.attributes.holders[*].percentage']);
        $f['listed'] = $L->derive('Top holders read', count($H), 'count', 'Holders in CoinGecko\'s top holder list', [], ['call' => $hc, 'path' => 'data.attributes.holders']);
        foreach ($H as $k => $h) {
            if ($k < self::ROWS || $h['label'] !== '') {
                $H[$k]['e_pct'] = $L->add($hc, 'Holder ' . short_addr($h['address']) . ' share of supply', $h['pct'], 'pct_abs', 'data.attributes.holders.' . $h['i'] . '.percentage');
                $H[$k]['e_val'] = $L->add($hc, 'Holder ' . short_addr($h['address']) . ' value', $h['value'], 'usd_c', 'data.attributes.holders.' . $h['i'] . '.value');
            }
        }
        $f['top1'] = $H[0]['e_pct'];
        $own10 = 0.0;
        foreach (array_slice($H, 0, 10) as $h) {
            if (!in_array($h['kind'], ['pool', 'exchange'], true)) {
                $own10 += (float) $h['pct'];
            }
        }
        $labelled = array_values(array_filter($H, function ($h) {
            return $h['label'] !== '';
        }));
        $poolsTop10 = count(array_filter(array_slice($H, 0, 10), function ($h) {
            return in_array($h['kind'], ['pool', 'exchange'], true);
        }));
        if ($poolsTop10) {
            $f['top10_own'] = $L->derive('Top 10 share without labelled pools and exchanges', round($own10, 4), 'pct_abs', 'Sum of the top 10 holder percentages, leaving out holders labelled as a pool or an exchange', [$f['top10']], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].label']);
        }
        if ($labelled) {
            $f['labelled'] = $L->derive('Top holders with a CoinGecko label', count($labelled), 'count', 'Holders in the list whose label is not empty', [], ['call' => $hc, 'path' => 'data.attributes.holders[*].label']);
        }

        // Trade history of the top 10, where CoinGecko has it.
        $traded = array_values(array_filter(array_slice($H, 0, 10), function ($h) {
            return $h['buys'] !== null && $h['sells'] !== null;
        }));
        if ($traded) {
            $f['tr_n'] = $L->derive('Top 10 holders with trade history', count($traded), 'count', 'Top 10 holders with buy and sell counts in the response', [], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].total_buy_count']);
            $f['tr_buy'] = $L->derive('Top 10 holders that have only bought', count(array_filter($traded, function ($h) {
                return $h['sells'] == 0;
            })), 'count', 'Top 10 holders with trade history and a sell count of zero', [$f['tr_n']], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].total_sell_count']);
            $f['tr_sold'] = $L->derive('Top 10 holders that have sold some', count(array_filter($traded, function ($h) {
                return $h['sells'] > 0;
            })), 'count', 'Top 10 holders with trade history and at least one sell', [$f['tr_n']], ['call' => $hc, 'path' => 'data.attributes.holders[0..9].total_sell_count']);
        }

        // Holder count history: the 7 day chart is near hourly, the 30 day chart daily.
        $p7 = self::series($r['h7']);
        $p30 = self::series($r['h30']);
        $data = ['at' => $now, 'mint' => $mint, 'note' => $note, 'tables' => [], 'charts' => []];
        if ($p7) {
            $n7 = count($p7);
            $last = $p7[$n7 - 1];
            $f['holders'] = $L->add($r['h7']['call'], 'Holder count', $last[1], 'count', 'data.attributes.token_holders_list.' . $last[2] . '.1');
            if ($n7 >= 2 && $p7[0][1] > 0 && $last[0] - $p7[0][0] >= 5 * 86400) {
                $f['h7_from'] = $L->add($r['h7']['call'], 'Holder count at the start of the 7 day chart', $p7[0][1], 'count', 'data.attributes.token_holders_list.' . $p7[0][2] . '.1');
                $f['h7'] = $L->derive('Holder count change over 7 days', round(($last[1] / $p7[0][1] - 1) * 100, 2), 'pct', 'Latest holder count divided by the first count in the 7 day chart, minus 1', [$f['holders'], $f['h7_from']], ['call' => $r['h7']['call'], 'path' => 'data.attributes.token_holders_list']);
            }
        } elseif ($p30) {
            $last = $p30[count($p30) - 1];
            $f['holders'] = $L->add($r['h30']['call'], 'Holder count', $last[1], 'count', 'data.attributes.token_holders_list.' . $last[2] . '.1');
        }
        if (count($p30) >= 2 && $p30[0][1] > 0) {
            // Measured to the latest count, so the 7 and 30 day changes end at the same point.
            $l30 = $p30[count($p30) - 1];
            $nowCount = $L->has(isset($f['holders']) ? $f['holders'] : null) ? (float) $L->v($f['holders']) : $l30[1];
            $span = $l30[0] - $p30[0][0];
            $o = ['call' => $r['h30']['call'], 'path' => 'data.attributes.token_holders_list'];
            $f['h30_from'] = $L->add($r['h30']['call'], 'Holder count at the start of the daily chart', $p30[0][1], 'count', 'data.attributes.token_holders_list.' . $p30[0][2] . '.1');
            if ($span >= 20 * 86400) {
                $f['h30'] = $L->derive('Holder count change over 30 days', round(($nowCount / $p30[0][1] - 1) * 100, 2), 'pct', 'Latest holder count divided by the first count in the 30 day chart, minus 1', [isset($f['holders']) ? $f['holders'] : null, $f['h30_from']], $o);
            } elseif ($span >= 2 * 86400) {
                $f['hspan'] = $L->derive('Days of daily holder history', round(($now - $p30[0][0]) / 3600, 1), 'hours', 'Now minus the first date in the 30 day chart', [], $o);
                $f['hwin'] = $L->derive('Holder count change over the daily chart', round(($nowCount / $p30[0][1] - 1) * 100, 2), 'pct', 'Latest holder count divided by the first count in the daily chart, minus 1', [isset($f['holders']) ? $f['holders'] : null, $f['h30_from']], $o);
            }
        }
        $series = [];
        $cut = $p7 ? $p7[0][0] : PHP_INT_MAX;
        foreach ($p30 as $p) {
            if ($p[0] < $cut) {
                $series[] = [$p[0], $p[1]];
            }
        }
        $step = max(1, (int) ceil(count($p7) / 60));
        foreach ($p7 as $k => $p) {
            if ($k % $step === 0 || $k === count($p7) - 1) {
                $series[] = [$p[0], $p[1]];
            }
        }
        if (count($series) >= 3) {
            $data['charts'][] = ['title' => 'Holder count over time', 'sub' => 'Daily counts from the 30 day chart, then the finer 7 day chart. From CoinGecko onchain data.', 'points' => $series, 'label' => 'Holders', 'date' => 'M j'];
        }

        // Snapshots: compare with the latest one about an hour old or older, then store this one.
        Db::exec('CREATE TABLE IF NOT EXISTS holder_snapshots (mint TEXT NOT NULL, at INTEGER NOT NULL, holders TEXT NOT NULL, PRIMARY KEY (mint, at))');
        $prevRow = Db::one('SELECT at, holders FROM holder_snapshots WHERE mint = ? AND at <= ? ORDER BY at DESC LIMIT 1', [$mint, $now - self::GAP]);
        $lastRow = Db::one('SELECT at FROM holder_snapshots WHERE mint = ? ORDER BY at DESC LIMIT 1', [$mint]);
        $updated = (string) dig($r['holders']['json'], 'data.attributes.last_updated_at', '');
        Db::exec('INSERT OR REPLACE INTO holder_snapshots (mint, at, holders) VALUES (?, ?, ?)', [$mint, $now, json_enc([
            'run' => $ctx->runId, 'symbol' => $symbol, 'price' => $price, 'updated' => $updated, 'top10' => round($top10, 4),
            'holders' => array_map(function ($h) {
                return [$h['address'], $h['raw'], $h['pct'], $h['label']];
            }, $H),
        ])]);
        Db::exec('DELETE FROM holder_snapshots WHERE mint = ? AND at < ?', [$mint, $now - self::KEEP * 86400]);

        $cmp = null;
        $P = $prevRow ? json_decode((string) $prevRow['holders'], true) : null;
        if (is_array($P) && !empty($P['holders']) && is_array($P['holders'])) {
            $s = $ctx->begin('context', 'Comparing the top holders with the snapshot from ' . ago($prevRow['at']));
            $prevAt = (int) $prevRow['at'];
            $runId = !empty($P['run']) && is_string($P['run']) && Db::one('SELECT id FROM runs WHERE id = ?', [$P['run']]) ? $P['run'] : null;
            $src = $L->addSource('Holder snapshot from an earlier whale tracker run', $runId ? '/r/' . $runId : '', ['at' => $prevAt, 'run' => $runId, 'updated' => isset($P['updated']) ? $P['updated'] : null, 'top10' => isset($P['top10']) ? $P['top10'] : null, 'holders' => $P['holders']]);
            $f['prev_at'] = $L->add($src, 'Earlier snapshot taken', $prevAt, 'time', 'at');
            $f['gap'] = $L->derive('Time since the earlier snapshot', round(($now - $prevAt) / 3600, 2), 'hours', 'Now minus the time of the earlier snapshot', [$f['prev_at']]);
            $f['prev_top10'] = $L->add($src, 'Top 10 share of supply at the earlier snapshot', num(isset($P['top10']) ? $P['top10'] : null), 'pct_abs', 'top10');
            if ($L->has($f['prev_top10'])) {
                $f['d_top10'] = $L->derive('Change in the top 10 share of supply', round($top10 - (float) $L->v($f['prev_top10']), 4), 'pct', 'Top 10 share now minus the top 10 share at the earlier snapshot', [$f['top10'], $f['prev_top10']]);
            }
            $old = [];
            foreach ($P['holders'] as $j => $x) {
                if (is_array($x) && isset($x[0], $x[1])) {
                    $old[(string) $x[0]] = ['j' => $j, 'amount' => (float) num($x[1]), 'pct' => num(isset($x[2]) ? $x[2] : null), 'label' => isset($x[3]) ? (string) $x[3] : ''];
                }
            }
            $both = 0;
            $net = 0.0;
            foreach ($H as $k => $h) {
                if (!isset($old[$h['address']])) {
                    $H[$k]['move'] = 'entered';
                    continue;
                }
                $both++;
                $o = $old[$h['address']];
                $d = $h['amount'] - $o['amount'];
                $net += $d;
                $rel = $o['amount'] > 0 ? $d / $o['amount'] * 100 : null;
                $H[$k]['d'] = $d;
                $H[$k]['rel'] = $rel;
                $H[$k]['move'] = $rel === null ? 'steady' : ($rel >= self::MOVE ? 'added' : ($rel <= -self::MOVE ? 'reduced' : 'steady'));
            }
            $cur = array_flip(array_column($H, 'address'));
            $left = [];
            foreach ($old as $a => $o) {
                if (!isset($cur[$a])) {
                    $o['address'] = $a;
                    $o['e_pct'] = $L->add($src, 'Holder ' . short_addr($a) . ' share at the earlier snapshot', $o['pct'], 'pct_abs', 'holders.' . $o['j'] . '.2');
                    $left[] = $o;
                }
            }
            // Evidence for the table rows and the largest moves either way.
            $byValue = function ($a, $b) {
                return abs((float) $b['d']) <=> abs((float) $a['d']);
            };
            $adds = array_filter($H, function ($h) {
                return $h['move'] === 'added';
            });
            $cuts = array_filter($H, function ($h) {
                return $h['move'] === 'reduced';
            });
            uasort($adds, $byValue);
            uasort($cuts, $byValue);
            $want = array_merge(array_slice(array_keys($H), 0, self::ROWS), array_slice(array_keys($adds), 0, 3), array_slice(array_keys($cuts), 0, 3));
            foreach (array_unique($want) as $k) {
                $h = $H[$k];
                if ($h['rel'] === null) {
                    continue;
                }
                $who = 'Holder ' . short_addr($h['address']);
                $o = ['call' => $hc, 'path' => 'data.attributes.holders.' . $h['i'] . '.amount'];
                $H[$k]['e_rel'] = $L->derive($who . ' balance change since the earlier snapshot', round($h['rel'], 2), 'pct', 'Balance now divided by the balance at the earlier snapshot, minus 1', [$f['prev_at']], $o);
                if ($h['move'] !== 'steady') {
                    $H[$k]['e_d'] = $L->derive($who . ' tokens ' . ($h['d'] > 0 ? 'added' : 'removed'), abs($h['d']), 'amount', 'Balance now minus the balance at the earlier snapshot, as a size', [$H[$k]['e_rel']], $o);
                    if ($price !== null) {
                        $H[$k]['e_dv'] = $L->derive($who . ' value of the change', round(abs($h['d']) * $price, 2), 'usd_c', 'Tokens added or removed times the current price', [$H[$k]['e_d'], $f['price']]);
                    }
                    if ($h['e_pct'] === null) {
                        $H[$k]['e_pct'] = $L->add($hc, $who . ' share of supply', $h['pct'], 'pct_abs', 'data.attributes.holders.' . $h['i'] . '.percentage');
                    }
                }
            }
            $entered = array_values(array_filter($H, function ($h) {
                return $h['move'] === 'entered';
            }));
            foreach ($entered as $k => $h) {
                if ($h['e_pct'] === null) {
                    $entered[$k]['e_pct'] = $L->add($hc, 'Holder ' . short_addr($h['address']) . ' share of supply', $h['pct'], 'pct_abs', 'data.attributes.holders.' . $h['i'] . '.percentage');
                }
            }
            $f['n_both'] = $L->derive('Wallets in both top lists', $both, 'count', 'Addresses in the current list that were also in the earlier snapshot', [$f['prev_at']]);
            $f['n_add'] = $L->derive('Wallets that added', count($adds), 'count', 'Wallets in both lists whose balance rose by at least ' . self::MOVE . '% of the earlier balance', [$f['n_both']]);
            $f['n_cut'] = $L->derive('Wallets that reduced', count($cuts), 'count', 'Wallets in both lists whose balance fell by at least ' . self::MOVE . '% of the earlier balance', [$f['n_both']]);
            $f['n_in'] = $L->derive('Wallets that entered the top list', count($entered), 'count', 'Addresses in the current list that were not in the earlier snapshot', [$f['prev_at']]);
            $f['n_out'] = $L->derive('Wallets that left the top list', count($left), 'count', 'Addresses in the earlier snapshot that are not in the current list', [$f['prev_at']]);
            if ($both) {
                $f['net'] = $L->derive('Net tokens ' . ($net >= 0 ? 'added' : 'removed') . ' by wallets in both lists', abs($net), 'amount', 'Sum of balance changes of the wallets in both lists, as a size', [$f['n_both']], ['call' => $hc, 'path' => 'data.attributes.holders[*].amount']);
                if ($price !== null) {
                    $f['net_v'] = $L->derive('Value of the net change', round(abs($net) * $price, 2), 'usd_c', 'Net tokens times the current price', [$f['net'], $f['price']]);
                }
            }
            $dt = $L->v(isset($f['d_top10']) ? $f['d_top10'] : null);
            $stale = $updated !== '' && isset($P['updated']) && $P['updated'] === $updated;
            $verdict = $stale ? 'stale' : ($dt === null ? 'unknown' : ($dt >= self::FLAT ? 'accumulating' : ($dt <= -self::FLAT ? 'distributing' : 'steady')));
            // Re-read the movers from $H, which now carries their evidence ids.
            $pick = function (array $keys) use ($H) {
                $out = [];
                foreach ($keys as $k) {
                    $out[] = $H[$k];
                }
                return $out;
            };
            $cmp = ['verdict' => $verdict, 'net' => $net, 'adds' => $pick(array_keys($adds)), 'cuts' => $pick(array_keys($cuts)), 'entered' => $entered, 'left' => $left];
            $ctx->end($s, $verdict === 'distributing' ? 'warn' : 'ok', ucfirst($verdict) . ': ' . count($adds) . ' added, ' . count($cuts) . ' reduced, ' . count($entered) . ' entered, ' . count($left) . ' left');
        } elseif ($lastRow) {
            $src = $L->addSource('Most recent holder snapshot of this token', '', ['at' => (int) $lastRow['at']]);
            $f['last_at'] = $L->add($src, 'Most recent snapshot taken', (int) $lastRow['at'], 'time', 'at');
            $f['last_ago'] = $L->derive('Time since the most recent snapshot', round(($now - (int) $lastRow['at']) / 3600, 3), 'hours', 'Now minus the time of the most recent snapshot', [$f['last_at']]);
        }

        // Checks.
        $s = $ctx->begin('score', 'Scoring concentration, holder trend and whale flow');
        $checks = [];
        $t10 = $L->v($f['top10']);
        $st = $t10 > 60 ? 'fail' : ($t10 > 35 ? 'warn' : 'pass');
        $words = ['None', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];
        $checks[] = Risk::check('concentration', 'Share held by the biggest wallets', $st, 'The single biggest wallet owns ' . $L->t($f['top1']) . ' of all tokens, and the biggest ⟦10⟧ wallets own ' . $L->t($f['top10']) . ' together' . ($st !== 'pass' ? ', more than ⟦' . ($st === 'fail' ? '60%' : '35%') . '⟧. If they sell, the price can fall hard' : '') . '.' . ($poolsTop10 ? ' ' . $words[$poolsTop10] . ' of these ⟦10⟧ ' . ($poolsTop10 === 1 ? 'is' : 'are') . ' labelled as a trading pool or exchange; leaving ' . ($poolsTop10 === 1 ? 'it' : 'them') . ' out, the rest own ' . $L->t($f['top10_own']) . '.' : ' CoinGecko marks none of these ⟦10⟧ as a trading pool or exchange, but a wallet without a label can still be one.'), [$f['top10'], $f['top1'], isset($f['top10_own']) ? $f['top10_own'] : null]);
        $h7 = $L->v(isset($f['h7']) ? $f['h7'] : null);
        $h30 = $L->v(isset($f['h30']) ? $f['h30'] : null);
        $hw = $L->v(isset($f['hwin']) ? $f['hwin'] : null);
        if ($h7 !== null || $h30 !== null || $hw !== null) {
            $st = ($h7 !== null && $h7 < -3) || ($h30 !== null && $h30 < -10) || ($h7 === null && $hw !== null && $hw < -3) ? 'warn' : 'pass';
            $bits = [];
            if ($h7 !== null) {
                $bits[] = $L->t($f['h7']) . ' over 7d';
            }
            if ($h30 !== null) {
                $bits[] = $L->t($f['h30']) . ' over 30d';
            } elseif ($hw !== null) {
                $bits[] = $L->t($f['hwin']) . ' over the ' . $L->t($f['hspan']) . ' of daily history';
            }
            $checks[] = Risk::check('holder_trend', 'Holders joining or leaving', $st, 'The number of holders is ' . $L->t(isset($f['holders']) ? $f['holders'] : null) . ', and it changed ' . Token::listJoin($bits) . ($st === 'warn' ? '. That is a fall faster than ⟦3%⟧ a week or ⟦10%⟧ a month: people are leaving this token.' : '.'), [isset($f['holders']) ? $f['holders'] : null, isset($f['h7']) ? $f['h7'] : null, isset($f['h30']) ? $f['h30'] : null, isset($f['hwin']) ? $f['hwin'] : null]);
        } else {
            $checks[] = Risk::check('holder_trend', 'Holders joining or leaving', 'unknown', 'CoinGecko has too little history of the holder count to tell whether people are joining or leaving.', []);
        }
        if ($cmp && in_array($cmp['verdict'], ['accumulating', 'steady', 'distributing'], true)) {
            $v = $cmp['verdict'];
            $checks[] = Risk::check('whale_flow', 'Big holders adding or cutting', $v === 'distributing' ? 'warn' : 'pass', 'The share owned by the biggest ⟦10⟧ wallets changed by ' . $L->t($f['d_top10']) . ' since the last check ' . $L->t($f['gap']) . ' ago' . ($v === 'steady' ? ', less than ⟦0.1%⟧ of all tokens either way: they are holding steady.' : ($v === 'accumulating' ? ', more than ⟦0.1%⟧ of all tokens: the biggest holders are adding to what they own.' : ', more than ⟦0.1%⟧ of all tokens: the biggest holders are cutting what they own.')), [$f['d_top10'], $f['gap']]);
        } elseif ($cmp && $cmp['verdict'] === 'stale') {
            $checks[] = Risk::check('whale_flow', 'Big holders adding or cutting', 'unknown', 'CoinGecko has not updated its list of holders since the last check ' . $L->t($f['gap']) . ' ago, so there is no change to measure yet.', [$f['gap']]);
        } else {
            $checks[] = Risk::check('whale_flow', 'Big holders adding or cutting', 'unknown', 'There is no earlier record to compare with yet. Running this again in about an hour will show the change.', []);
        }
        $ctx->end($s, 'ok', count($checks) . ' checks');

        // Tables.
        $rows = [];
        foreach (array_slice($H, 0, self::ROWS) as $h) {
            $sub = [];
            if ($h['label'] !== '') {
                $sub[] = $h['label'];
            }
            if ($h['buys'] !== null && $h['sells'] !== null) {
                $sub[] = (int) $h['buys'] . ' buys, ' . (int) $h['sells'] . ' sells';
            }
            if (!$cmp) {
                $chg = 'n/a';
            } elseif ($h['move'] === 'entered') {
                $chg = ['badge' => 'unknown', 't' => 'Entered'];
            } elseif ($h['rel'] !== null) {
                $chg = ['chg' => round($h['rel'], 2), 'e' => $h['e_rel']];
            } else {
                $chg = 'n/a';
            }
            $rows[] = [(string) $h['rank'], ['addr' => $h['address'], 'sub' => implode(', ', $sub)], ['e' => $h['e_pct']], $h['e_val'] ? ['e' => $h['e_val']] : 'n/a', $chg];
        }
        $data['tables'][] = [
            'title' => 'Top holders of ' . $symbol,
            'sub' => $cmp ? 'Change is each wallet\'s balance against the earlier snapshot.' : 'The change column fills in once there is an earlier snapshot to compare with.',
            'call' => $hc,
            'cols' => [['t' => 'Rank', 'num' => true], 'Holder', ['t' => 'Share', 'num' => true], ['t' => 'Value', 'num' => true], ['t' => 'Change', 'num' => true]],
            'rows' => $rows,
        ];
        if ($cmp && $cmp['left']) {
            $rowsL = [];
            foreach (array_slice($cmp['left'], 0, self::ROWS) as $o) {
                $rowsL[] = [['addr' => $o['address'], 'sub' => $o['label']], ['e' => $o['e_pct']]];
            }
            $data['tables'][] = ['title' => 'Left the top list since the earlier snapshot', 'sub' => 'They sold, moved tokens to another wallet or were overtaken.', 'cols' => ['Holder', ['t' => 'Share then', 'num' => true]], 'rows' => $rowsL];
        }

        $data['holders'] = array_slice($H, 0, self::ROWS);
        $data['labelled'] = array_slice($labelled, 0, 6);
        $data['pools_top10'] = $poolsTop10;
        $data['cmp'] = $cmp;
        $data['has_trades'] = (bool) $traded;
        return [
            'ok' => true,
            'subject' => ['name' => $name, 'symbol' => $symbol, 'image' => $image, 'mint' => $mint],
            'f' => $f,
            'data' => $data,
            'checks' => $checks,
            'risk' => null,
        ];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $cmp = $d['cmp'];
        $g = function ($k) use ($f) {
            return isset($f[$k]) ? $f[$k] : null;
        };
        $t = function ($k) use ($L, $g) {
            return $L->t($g($k));
        };
        $has = function ($k) use ($L, $g) {
            return $L->has($g($k));
        };
        $sym = Token::stripNums($T['subject']['symbol']);
        $trend = [];
        if ($has('h7')) {
            $trend[] = $t('h7') . ' over 7d';
        }
        if ($has('h30')) {
            $trend[] = $t('h30') . ' over 30d';
        } elseif ($has('hwin')) {
            $trend[] = $t('hwin') . ' over the ' . $t('hspan') . ' of daily history';
        }
        $holdersLine = $has('holders') ? 'Holder count is ' . $t('holders') . ($trend ? ', ' . Token::listJoin($trend) : '') . '.' : '';

        $p = [];
        if ($cmp && $cmp['verdict'] === 'stale') {
            $p[] = '**No change to measure yet for ' . $sym . ':** CoinGecko\'s holder list has not refreshed since the snapshot ' . $t('gap') . ' ago.';
            $p[] = 'The top 10 holders own ' . $t('top10') . ' of supply and the largest wallet ' . $t('top1') . '.';
        } elseif ($cmp) {
            $v = $cmp['verdict'];
            $head = ['accumulating' => 'The largest ' . $sym . ' holders are accumulating.', 'distributing' => 'The largest ' . $sym . ' holders are distributing.', 'steady' => 'The largest ' . $sym . ' holders are holding steady.', 'unknown' => 'The largest ' . $sym . ' holders were compared with an earlier snapshot.'];
            $p[] = '**' . $head[$v] . '**';
            $p[] = 'The top 10 own ' . $t('top10') . ' of supply' . ($has('d_top10') ? ', a change of ' . $t('d_top10') . ' since the snapshot ' . $t('gap') . ' ago' : '') . '.';
            if ($has('n_both') && $L->v($g('n_both')) > 0) {
                $p[] = 'Of the ' . $t('n_both') . ' wallets in both lists, ' . $t('n_add') . ' added and ' . $t('n_cut') . ' reduced by more than ⟦1%⟧ of their balance' . ($has('net') ? ', a net ' . $t('net') . ' tokens ' . ($cmp['net'] >= 0 ? 'added' : 'removed') . ($has('net_v') ? ', about ' . $t('net_v') : '') : '') . '.';
            }
        } elseif ($has('last_ago')) {
            $p[] = '**Too soon to compare for ' . $sym . ':** the last snapshot was taken at ' . $t('last_at') . ($L->v($g('last_ago')) >= 1 / 60 ? ', ' . $t('last_ago') . ' ago' : '') . ', and a comparison needs about an hour between snapshots.';
            $p[] = 'Right now the top 10 holders own ' . $t('top10') . ' of supply and the largest wallet ' . $t('top1') . '.';
        } else {
            $p[] = '**This is the first whale snapshot of ' . $sym . ',** so whether its largest holders are accumulating or distributing cannot be measured yet. A run about an hour from now will compare against this one.';
            $p[] = 'Right now the top 10 holders own ' . $t('top10') . ' of supply and the largest wallet ' . $t('top1') . '.';
        }
        if ($holdersLine !== '') {
            $p[] = $holdersLine;
        }

        $sections = [];
        $addr = function ($h) {
            return '⟪' . short_addr($h['address']) . '⟫' . ($h['label'] !== '' ? ' (labelled "' . Token::stripNums($h['label']) . '")' : '');
        };
        if ($cmp && $cmp['verdict'] !== 'stale') {
            $lines = [];
            foreach (array_slice($cmp['adds'], 0, 3) as $h) {
                $lines[] = '- ' . $addr($h) . ' added ' . $L->t($h['e_d']) . ' tokens, ' . $L->t($h['e_rel']) . ' of its balance' . ($L->has($h['e_dv']) ? ', about ' . $L->t($h['e_dv']) : '') . '. It now holds ' . $L->t($h['e_pct']) . ' of supply.';
            }
            foreach (array_slice($cmp['cuts'], 0, 3) as $h) {
                $lines[] = '- ' . $addr($h) . ' reduced by ' . $L->t($h['e_d']) . ' tokens, ' . $L->t($h['e_rel']) . ' of its balance' . ($L->has($h['e_dv']) ? ', about ' . $L->t($h['e_dv']) : '') . '. It now holds ' . $L->t($h['e_pct']) . ' of supply.';
            }
            foreach (array_slice($cmp['entered'], 0, 3) as $h) {
                $lines[] = '- ' . $addr($h) . ' entered the top list with ' . $L->t($h['e_pct']) . ' of supply.';
            }
            foreach (array_slice($cmp['left'], 0, 3) as $o) {
                $lines[] = '- ' . $addr($o) . ' left the top list; it held ' . $L->t($o['e_pct']) . ' at the earlier snapshot.';
            }
            $intro = 'Compared with the snapshot taken at ' . $t('prev_at') . ': ' . $t('n_add') . ' wallets added, ' . $t('n_cut') . ' reduced, ' . $t('n_in') . ' entered the top list and ' . $t('n_out') . ' left it. A move counts when a balance changes by at least ⟦1%⟧.';
            $sections[] = ['title' => 'What changed since the earlier snapshot', 'md' => $intro . ($lines ? "\n\n" . implode("\n", $lines) : "\n\nNo wallet in the top list moved by that much.")];
        } elseif (!$cmp) {
            $sections[] = ['title' => 'No earlier snapshot yet', 'md' => ($has('last_at') ? 'This run stored a new snapshot; the one before it is from ' . $t('last_at') . ', too recent to compare. ' : 'This run stored the first snapshot of the top holders. ') . 'The whale tracker compares the top list with the latest snapshot that is about an hour old or older, so run it again later to see who added, who reduced and who entered or left the top list.' . ($d['has_trades'] ? ' Until then, the trade history below is the best read on what the largest wallets have been doing.' : '')];
        }

        $lines = ['- The top 10 holders own ' . $t('top10') . ' of supply, worth ' . $t('top10_value') . ($has('price') ? ' at ' . $t('price') . ' per token' : '') . '; the ' . $t('listed') . ' largest own ' . $t('top_all') . '.'];
        $first = $d['holders'][0];
        $lines[] = '- The largest wallet, ' . $addr($first) . ', holds ' . $L->t($first['e_pct']) . ' of supply' . ($L->has($first['e_val']) ? ', worth ' . $L->t($first['e_val']) : '') . '.';
        if ($d['labelled']) {
            $lab = [];
            foreach ($d['labelled'] as $h) {
                $lab[] = $addr($h) . ' with ' . $L->t($h['e_pct']);
            }
            $lines[] = '- CoinGecko labels ' . $t('labelled') . ' of the top holders: ' . Token::listJoin($lab) . '. Pools and exchange wallets hold tokens for many people, so they overstate concentration.';
        } else {
            $lines[] = '- CoinGecko labels none of the top holders. Some of them may still be pools or exchange wallets, which hold tokens for many people.';
        }
        $sections[] = ['title' => 'Concentration and labels', 'md' => implode("\n", $lines)];

        if ($d['has_trades']) {
            $sections[] = ['title' => 'Trade history of the top 10', 'md' => 'CoinGecko has trade history for ' . $t('tr_n') . ' of the top 10 holders: ' . $t('tr_buy') . ($L->v($g('tr_buy')) == 1 ? ' has' : ' have') . ' only bought and ' . $t('tr_sold') . ($L->v($g('tr_sold')) == 1 ? ' has' : ' have') . ' sold some of their position. Wallets without trade history are often pools, exchanges or wallets that received tokens by transfer.'];
        }
        if ($holdersLine !== '') {
            $lines = ['- Now: ' . $t('holders') . ' holders.'];
            if ($has('h7_from')) {
                $lines[] = '- At the start of the 7d chart: ' . $t('h7_from') . ', a change of ' . $t('h7') . ' since.';
            }
            if ($has('h30')) {
                $lines[] = '- At the start of the 30d chart: ' . $t('h30_from') . ', a change of ' . $t('h30') . ' since.';
            } elseif ($has('hwin')) {
                $lines[] = '- The daily chart covers only the last ' . $t('hspan') . ': ' . $t('h30_from') . ' at its start, a change of ' . $t('hwin') . ' since.';
            }
            $lines[] = '- A rising count while whale balances hold or grow points to broad demand. A falling count while whales add means supply is moving into fewer hands.';
            $sections[] = ['title' => 'Holder count trend', 'md' => implode("
", $lines)];
        }
        if (!empty($d['note'])) {
            $sections[] = ['title' => 'Which token this is', 'md' => Token::stripNums($d['note']) . ' Mint ⟪' . $d['mint'] . '⟫.'];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    // [timestamp, count, index in the response], oldest first.
    private static function series(array $x): array
    {
        if (!$x['ok']) {
            return [];
        }
        $pts = [];
        foreach ((array) dig($x['json'], 'data.attributes.token_holders_list', []) as $i => $row) {
            $ts = is_array($row) && isset($row[0]) ? strtotime((string) $row[0]) : false;
            if ($ts && isset($row[1]) && is_numeric($row[1])) {
                $pts[] = [$ts, (float) $row[1], $i];
            }
        }
        usort($pts, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        return $pts;
    }

    private static function kind(string $label): string
    {
        if ($label === '') {
            return '';
        }
        if (preg_match('/\b(?:lp|pool|amm|liquidity|raydium|orca|meteora|pump\.?fun|pumpswap|vault)\b/i', $label)) {
            return 'pool';
        }
        if (preg_match('/(?:binance|coinbase|okx|bybit|kraken|kucoin|gate\.io|mexc|bitget|htx|huobi|crypto\.com|bitfinex|upbit|exchange)/i', $label)) {
            return 'exchange';
        }
        return 'other';
    }
}
