<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Ledger;
use Proofhound\Risk;

// Listing radar: the coins CoinGecko listed most recently that live on Solana.
// /coins/list/new gives the newest listings on every chain. The cached coin list maps
// coin IDs to Solana mints; the newest coins it has not caught yet are looked up on their
// own coin page. The newest Solana listings get light due diligence, and the IDs already
// reported are kept in the kv store so autonomous runs point out what is new since the last run.
class Listings
{
    const FALLBACK = 15;
    const SCREEN = 5;
    const ROWS = 12;
    const KV = 'listings_seen';
    const WORDS = ['no', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];
    const CHAINS = [
        'ethereum' => 'Ethereum', 'binance-smart-chain' => 'BNB Chain', 'base' => 'Base', 'arbitrum-one' => 'Arbitrum',
        'polygon-pos' => 'Polygon', 'avalanche' => 'Avalanche', 'the-open-network' => 'TON', 'optimistic-ethereum' => 'Optimism',
        'sui' => 'Sui', 'tron' => 'Tron', 'aptos' => 'Aptos', 'hyperliquid' => 'Hyperliquid', 'hyperevm' => 'HyperEVM',
        'sonic' => 'Sonic', 'xdai' => 'Gnosis', 'osmosis' => 'Osmosis', 'cronos' => 'Cronos',
    ];

    public static function meta(): array
    {
        return [
            'kind' => 'listings',
            'label' => 'New coins',
            'cmd' => 'listings',
            'emoji' => "\u{1F4E1}",
            'mcp' => 'listing_radar',
            'needs' => 'none',
            'optional' => true,
            'match' => '/\b(?:new(?:ly)?[\s-]+listed|new(?:est)? (?:coingecko )?listings?|listing radar|new coins?|just listed|recent(?:ly)? listed|recent listings?|fresh listings?)\b/',
            'plan' => 'Plan: read the coins CoinGecko listed most recently, find the ones that live on Solana, and run a light token check on the newest of them.',
            'blurb' => 'The coins CoinGecko listed most recently that live on Solana, checked for risk, the money in their pools and their trading.',
            'every' => 60,
            'example' => '',
        ];
    }

    public static function title(array $T): string
    {
        return 'New coins, ' . gmdate('M j, H:i', isset($T['data']['at']) ? (int) $T['data']['at'] : time()) . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $now = time();

        $s = $ctx->begin('fetch', 'Reading the coins CoinGecko listed most recently');
        $r = $ctx->cg->get(['path' => '/coins/list/new', 'ttl' => 120, 'label' => 'Coins newly listed on CoinGecko', 'docs' => 'coins-list-new']);
        if (!$r['ok']) {
            $ctx->end($s, 'error', 'No answer: ' . $r['error']);
            return ['ok' => false, 'error' => 'CoinGecko did not return its newly listed coins: ' . $r['error']];
        }
        $nc = $r['call'];
        $all = [];
        foreach ((array) $r['json'] as $i => $c) {
            if (!is_array($c) || empty($c['id']) || num(isset($c['activated_at']) ? $c['activated_at'] : null) === null) {
                continue;
            }
            $all[] = [
                'i' => $i, 'id' => (string) $c['id'], 'symbol' => strtoupper(trim((string) (isset($c['symbol']) ? $c['symbol'] : ''))),
                'name' => trim((string) (isset($c['name']) ? $c['name'] : '')), 'at' => (int) $c['activated_at'],
                'mint' => null, 'chain' => null, 'via' => null, 'call' => null, 'image' => null, 'new' => false,
            ];
        }
        if (!$all) {
            $ctx->end($s, 'error', 'The list was empty');
            return ['ok' => false, 'error' => 'CoinGecko returned an empty list of new coins.'];
        }
        usort($all, function ($a, $b) {
            return $b['at'] <=> $a['at'];
        });
        $ctx->end($s, 'ok', count($all) . ' recent listings, the newest ' . ago($all[0]['at']));

        // Which of them live on Solana: the cached coin list first, then the coin page of the newest ones it does not map.
        $s = $ctx->begin('fetch', 'Finding which new listings live on Solana');
        foreach ($all as $k => $c) {
            $m = CoinIndex::mint($c['id'], $ctx);
            if ($m) {
                $all[$k]['mint'] = $m;
                $all[$k]['chain'] = 'Solana';
                $all[$k]['via'] = 'list';
            }
        }
        $specs = [];
        foreach ($all as $k => $c) {
            if ($c['mint'] === null && count($specs) < self::FALLBACK) {
                $specs[$k] = ['label' => 'Coin page of ' . ($c['name'] !== '' ? $c['name'] : $c['id']) . ' (platforms)'] + CoinGecko::sCoin($c['id']);
            }
        }
        $fb = $specs ? $ctx->cg->batch($specs) : [];
        $found = 0;
        foreach ($fb as $k => $x) {
            if (!$x['ok']) {
                $all[$k]['chain'] = 'Unknown';
                continue;
            }
            $j = $x['json'];
            $img = dig($j, 'image.small');
            $all[$k]['image'] = is_string($img) && strpos($img, 'missing') === false ? $img : null;
            $m = trim((string) dig($j, 'detail_platforms.solana.contract_address', ''));
            if ($m === '') {
                $m = trim((string) dig($j, 'platforms.solana', ''));
            }
            if ($m !== '' && is_sol_address($m)) {
                $all[$k]['mint'] = $m;
                $all[$k]['chain'] = 'Solana';
                $all[$k]['via'] = 'page';
                $all[$k]['call'] = $x['call'];
                $found++;
                continue;
            }
            $pid = (string) dig($j, 'asset_platform_id', '');
            if ($pid === '') {
                $keys = array_values(array_filter(array_keys((array) dig($j, 'platforms', []))));
                $pid = $keys ? (string) $keys[0] : '';
            }
            $all[$k]['chain'] = $pid === '' ? 'Own chain' : (isset(self::CHAINS[$pid]) ? self::CHAINS[$pid] : ucwords(str_replace(['-', '_'], ' ', $pid)));
        }
        $sol = array_values(array_filter($all, function ($c) {
            return $c['mint'] !== null;
        }));
        $ctx->end($s, 'ok', count($sol) . ' live on Solana' . ($specs ? '; ' . count($specs) . ' coin pages checked, ' . $found . ' more found' : ''));

        // What the last run already reported.
        $prev = json_decode((string) Db::kvGet(self::KV, ''), true);
        $first = !is_array($prev) || !isset($prev['ids']) || !is_array($prev['ids']);
        $seen = $first ? [] : array_flip($prev['ids']);
        foreach ($all as $k => $c) {
            $all[$k]['new'] = !$first && !isset($seen[$c['id']]);
        }
        foreach ($sol as $k => $c) {
            $sol[$k]['new'] = !$first && !isset($seen[$c['id']]);
        }
        Db::kvSet(self::KV, json_enc(['at' => $now, 'run' => $ctx->runId, 'ids' => array_column($all, 'id')]));

        // Totals for the memo.
        $oldest = $all[count($all) - 1];
        $f['listed'] = $L->derive('Listings in the feed', count($all), 'count', 'Coins in CoinGecko\'s newly listed feed', [], ['call' => $nc, 'path' => '[*].id']);
        $f['window'] = $L->derive('Time covered by the feed', round(($now - $oldest['at']) / 3600, 1), 'hours', 'Now minus activated_at of the oldest coin in the feed', [], ['call' => $nc, 'path' => '[' . $oldest['i'] . '].activated_at']);
        $f['sol'] = $L->derive('Solana listings in the feed', count($sol), 'count', 'Coins in the feed with a Solana mint in the CoinGecko coin list or on their coin page', [$f['listed']], ['call' => $nc, 'path' => '[*].id']);
        $nNewSol = count(array_filter($sol, function ($c) {
            return $c['new'];
        }));
        if (!$first) {
            $runId = isset($prev['run']) && is_string($prev['run']) && Db::one('SELECT id FROM runs WHERE id = ?', [$prev['run']]) ? $prev['run'] : null;
            $src = $L->addSource('Listings reported by the previous new coins run', $runId ? '/r/' . $runId : '', ['at' => (int) $prev['at'], 'run' => $runId, 'ids' => $prev['ids']]);
            $f['prev_at'] = $L->add($src, 'Previous new coins run', (int) $prev['at'], 'time', 'at');
            $f['new_all'] = $L->derive('Listings new since the last run', count(array_filter($all, function ($c) {
                return $c['new'];
            })), 'count', 'Coins in the feed whose ID the previous run had not seen', [$f['prev_at']]);
            $f['new_sol'] = $L->derive('Solana listings new since the last run', $nNewSol, 'count', 'Solana listings whose ID the previous run had not seen', [$f['prev_at']]);
        }

        // How long ago each Solana listing went live.
        foreach ($sol as $k => $c) {
            $L->prefix = self::sym($c) . ': ';
            $sol[$k]['e_listed'] = $L->derive('listed on CoinGecko', round(($now - $c['at']) / 3600, 2), 'hours', 'Now minus activated_at', [], ['call' => $nc, 'path' => '[' . $c['i'] . '].activated_at']);
            $L->prefix = '';
        }
        $newSol = array_values(array_filter($sol, function ($c) {
            return $c['new'];
        }));

        // Market data for the table and the Solana listings.
        $ids = array_column(array_slice($all, 0, self::ROWS), 'id');
        foreach (array_slice($sol, 0, 20) as $c) {
            $ids[] = $c['id'];
        }
        $ids = array_values(array_unique($ids));
        $mk = $ctx->cg->get(['path' => '/coins/markets', 'params' => ['vs_currency' => 'usd', 'ids' => implode(',', $ids), 'per_page' => 50, 'page' => 1, 'price_change_percentage' => '24h'], 'ttl' => 120, 'label' => 'Market data for the newest listings', 'docs' => 'coins-markets']);
        $mkt = [];
        if ($mk['ok']) {
            foreach ((array) $mk['json'] as $i => $m) {
                if (!empty($m['id'])) {
                    $mkt[$m['id']] = ['i' => $i, 'vol' => num(isset($m['total_volume']) ? $m['total_volume'] : null), 'chg' => num(isset($m['price_change_percentage_24h']) ? $m['price_change_percentage_24h'] : null), 'image' => isset($m['image']) && strpos((string) $m['image'], 'missing') === false ? $m['image'] : null];
                }
            }
        }

        // Light due diligence on the newest Solana listings.
        $screened = [];
        foreach (array_slice($sol, 0, self::SCREEN) as $k => $c) {
            $sym = self::sym($c);
            $L->prefix = $sym . ': ';
            $ctx->tag = $sym;
            $T = null;
            try {
                $T = Token::collect($ctx, $c['mint'], ['light' => true]);
            } catch (\Throwable $e) {
                $T = ['ok' => false, 'error' => 'The screen failed: ' . $e->getMessage()];
            }
            $x = $c + ['ok' => false, 'error' => null, 'level' => null, 'score' => null, 'e_score' => null, 'e_level' => null, 'e_liq' => null, 'e_vol' => null, 'failed' => [], 'warned' => []];
            if ($T['ok']) {
                $x['ok'] = true;
                $x['level'] = $T['risk']['level'];
                $x['score'] = $T['risk']['score'];
                $x['e_score'] = $T['risk']['e']['score'];
                $x['e_level'] = $L->derive('risk level', $T['risk']['level'], 'text', 'Risk level from the risk score, raised to High when a critical check fails', [$x['e_score']]);
                $x['e_liq'] = isset($T['f']['liq']) ? $T['f']['liq'] : null;
                $x['e_vol'] = isset($T['f']['vol24']) ? $T['f']['vol24'] : null;
                foreach ($T['checks'] as $ck) {
                    if ($ck['status'] === 'fail') {
                        $x['failed'][] = self::lower($ck['label']);
                    } elseif ($ck['status'] === 'warn') {
                        $x['warned'][] = self::lower($ck['label']);
                    }
                }
                if (!empty($T['subject']['image']) && !$x['image']) {
                    $x['image'] = $T['subject']['image'];
                }
            } else {
                $x['error'] = isset($T['error']) ? $T['error'] : 'No data.';
            }
            $L->prefix = '';
            $ctx->tag = '';
            $screened[] = $x;
        }

        // Checks: one per screened listing.
        $checks = [];
        $tally = ['ok' => 0, 'high' => 0, 'critical' => 0, 'none' => 0];
        foreach ($screened as $k => $x) {
            $label = Token::stripNums($x['symbol'] !== '' ? $x['symbol'] : $x['id']) . ($x['name'] !== '' ? ' (' . Token::stripNums($x['name']) . ')' : '');
            if (!$x['ok']) {
                $tally['none']++;
                $checks[] = Risk::check('listing_' . $k, $label, 'unknown', 'Added to CoinGecko ' . $L->t($x['e_listed']) . ' ago. ' . self::sentence($x['error']), [$x['e_listed']]);
                continue;
            }
            $st = in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail');
            $tally[$st === 'pass' ? 'ok' : ($st === 'warn' ? 'high' : 'critical')]++;
            $checks[] = Risk::check('listing_' . $k, $label, $st, self::line($x, $L), [$x['e_score'], $x['e_level'], $x['e_liq'], $x['e_vol'], $x['e_listed']]);
        }

        // Tables.
        $rows = [];
        foreach (array_slice($all, 0, self::ROWS) as $c) {
            $m = isset($mkt[$c['id']]) ? $mkt[$c['id']] : null;
            $img = $c['image'] ?: ($m ? $m['image'] : null);
            $eVol = $m && $m['vol'] !== null ? $L->add($mk['call'], self::sym($c) . ': 24h trading volume (all markets)', $m['vol'], 'usd_c', '[' . $m['i'] . '].total_volume') : null;
            $rows[] = [
                ['tok' => ['symbol' => $c['symbol'], 'name' => $c['name'], 'image' => $img]],
                ['t' => $c['chain'] ?: 'Not checked', 'sub' => $c['new'] ? 'New since last run' : ($c['via'] === 'page' ? 'Found on its coin page' : '')],
                ['t' => ago($c['at']), 'sub' => gmdate('M j, H:i', $c['at']) . ' UTC'],
                $eVol ? ['e' => $eVol] : 'n/a',
                $m && $m['chg'] !== null ? ['chg' => $m['chg']] : 'n/a',
                $c['mint'] ? ['run' => $c['mint'], 't' => 'Investigate'] : '',
            ];
        }
        $tables = [[
            'title' => 'Newest listings on CoinGecko',
            'sub' => 'Every chain, newest first. Solana listings are marked in the chain column.',
            'call' => $nc,
            'cols' => ['Coin', 'Chain', 'Listed', ['t' => '24h volume', 'num' => true], ['t' => '24h', 'num' => true], ['t' => 'Action']],
            'rows' => $rows,
        ]];
        $rowsS = [];
        foreach ($screened as $x) {
            $badge = !$x['ok'] ? ['badge' => 'unknown', 't' => 'Not screened'] : ['badge' => in_array($x['level'], ['Low', 'Moderate'], true) ? 'pass' : ($x['level'] === 'High' ? 'warn' : 'fail'), 't' => $x['level'] . ' risk', 'sub' => $x['score'] . '/100', 'e' => $x['e_score']];
            $rowsS[] = [
                ['tok' => ['symbol' => $x['symbol'], 'name' => $x['name'], 'image' => $x['image'] ?: (isset($mkt[$x['id']]) ? $mkt[$x['id']]['image'] : null)]],
                ['t' => ago($x['at']), 'sub' => $x['new'] ? 'New since last run' : '', 'e' => $x['e_listed']],
                $badge,
                $x['e_liq'] ? ['e' => $x['e_liq']] : 'n/a',
                $x['e_vol'] ? ['e' => $x['e_vol']] : 'n/a',
                ['run' => $x['mint'], 't' => 'Investigate'],
            ];
        }
        if ($rowsS) {
            $tables[] = [
                'title' => 'Newest Solana listings, screened',
                'sub' => 'A light token check: security flags, liquidity, volume, holders and a Jupiter round trip.',
                'cols' => ['Token', 'Listed', 'Risk', ['t' => 'Liquidity', 'num' => true], ['t' => '24h DEX volume', 'num' => true], ['t' => 'Action']],
                'rows' => $rowsS,
            ];
        }

        $rest = [];
        foreach (array_slice($sol, self::SCREEN, 8) as $c) {
            $rest[] = $c;
        }
        $data = [
            'at' => $now,
            'first_run' => $first,
            'screened' => $screened,
            'rest' => $rest,
            'new_solana' => array_map(function ($c) use ($screened) {
                $lvl = null;
                foreach ($screened as $x) {
                    if ($x['id'] === $c['id'] && $x['ok']) {
                        $lvl = $x['level'];
                    }
                }
                return ['id' => $c['id'], 'symbol' => $c['symbol'], 'name' => $c['name'], 'mint' => $c['mint'], 'at' => $c['at'], 'e_listed' => $c['e_listed'], 'level' => $lvl];
            }, $newSol),
            'tally' => $tally,
            'tables' => $tables,
            'charts' => [],
        ];
        return ['ok' => true, 'subject' => ['name' => 'New CoinGecko listings on Solana', 'symbol' => 'LISTINGS', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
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
        $names = function (array $list) {
            return Token::listJoin(array_map(function ($c) {
                return '**' . Token::stripNums($c['symbol'] !== '' ? $c['symbol'] : $c['id']) . '**';
            }, array_slice($list, 0, 6))) . (count($list) > 6 ? ' and more' : '');
        };
        $n = count($d['new_solana']);
        $p = [];
        if ($d['first_run']) {
            $p[] = 'First new coins run: ' . $t('sol') . ' of the ' . $t('listed') . ' coins CoinGecko listed over the last ' . $t('window') . ' live on Solana. The next run will flag what is new since this one.';
        } elseif ($n) {
            $p[] = '**' . $t('new_sol') . ' new Solana ' . ($n === 1 ? 'listing' : 'listings') . '** on CoinGecko since the last run at ' . $t('prev_at') . ': ' . $names($d['new_solana']) . '.';
            $p[] = 'In all, ' . $t('sol') . ' of the ' . $t('listed') . ' coins listed over the last ' . $t('window') . ' live on Solana.';
        } else {
            $p[] = '**No new Solana listing** on CoinGecko since the last run at ' . $t('prev_at') . '.';
            $p[] = 'In all, ' . $t('sol') . ' of the ' . $t('listed') . ' coins listed over the last ' . $t('window') . ' live on Solana.';
        }
        $top = null;
        foreach ($d['screened'] as $x) {
            if ($x['ok']) {
                $top = $x;
                break;
            }
        }
        if ($top) {
            $p[] = 'The newest screened, **' . Token::stripNums($top['symbol']) . '** (' . Token::stripNums($top['name']) . '), went live ' . $L->t($top['e_listed']) . ' ago and rates **' . $top['level'] . ' risk** with a score of ' . $L->t($top['e_score']) . ($L->has($top['e_liq']) ? ' and ' . $L->t($top['e_liq']) . ' of DEX liquidity' : '') . '.';
        }
        $tl = $d['tally'];
        $ns = count($d['screened']);
        if ($ns > 1) {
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
                $p[] = 'All ' . $w($ns) . ' newest Solana listings screened rate ' . preg_replace('/^\S+ /', '', $parts[0]) . ' risk.';
            } else {
                $p[] = 'Of the ' . $w($ns) . ' newest Solana listings screened, ' . ($parts ? Token::listJoin($parts) . ' risk' : 'none could be scored') . ($tl['none'] ? ($parts ? ', and ' : '; ') . $w($tl['none']) . ' had no DEX data yet' : '') . '.';
            }
        }
        $sections = [];
        if ($d['screened']) {
            $lines = [];
            foreach ($d['screened'] as $x) {
                $head = '- **' . Token::stripNums($x['symbol'] !== '' ? $x['symbol'] : $x['id']) . '**' . ($x['name'] !== '' ? ' (' . Token::stripNums($x['name']) . ')' : '') . ($x['new'] ? ', new since the last run' : '') . ': ';
                $lines[] = $head . ($x['ok'] ? self::line($x, $L) : 'listed ' . $L->t($x['e_listed']) . ' ago. ' . self::sentence($x['error']));
            }
            $sections[] = ['title' => 'Newest Solana listings, screened', 'md' => implode("\n", $lines)];
        }
        if (!$d['first_run']) {
            $others = $L->v(isset($f['new_all']) ? $f['new_all'] : null) - $n;
            if ($n) {
                $lines = [];
                foreach ($d['new_solana'] as $c) {
                    $lines[] = '- **' . Token::stripNums($c['symbol'] !== '' ? $c['symbol'] : $c['id']) . '**' . ($c['name'] !== '' ? ' (' . Token::stripNums($c['name']) . ')' : '') . ', live ' . $L->t($c['e_listed']) . ' ago' . ($c['level'] ? ', ' . $c['level'] . ' risk.' : ', not screened this run: [investigate](/?q=' . $c['mint'] . ').');
                }
                $md = 'Since the last run at ' . $t('prev_at') . ', CoinGecko listed ' . $t('new_all') . ' new coins across all chains, ' . $t('new_sol') . ' of them on Solana:' . "\n\n" . implode("\n", $lines);
            } else {
                $md = 'Since the last run at ' . $t('prev_at') . ', CoinGecko listed ' . ($others > 0 ? $t('new_all') . ' new coins on other chains and none on Solana. They are in the table below.' : 'no new coin on any chain.');
            }
            $sections[] = ['title' => 'New since the last run', 'md' => $md];
        }
        if ($d['rest']) {
            $lines = [];
            foreach ($d['rest'] as $c) {
                $lines[] = '- **' . Token::stripNums($c['symbol'] !== '' ? $c['symbol'] : $c['id']) . '**' . ($c['name'] !== '' ? ' (' . Token::stripNums($c['name']) . ')' : '') . ', live ' . $L->t($c['e_listed']) . ' ago' . ($c['new'] ? ', new since the last run' : '') . '. [Investigate](/?q=' . $c['mint'] . ')';
            }
            $sections[] = ['title' => 'Other recent Solana listings', 'md' => 'Not screened this run.' . "\n\n" . implode("\n", $lines)];
        }
        $sections[] = ['title' => 'How to read the listing radar', 'md' => implode("\n", [
            '- A CoinGecko listing means the coin met CoinGecko\'s listing review. It is not an endorsement and says nothing about price.',
            '- The screen is light due diligence: mint and freeze authority, honeypot flag, liquidity, volume, holder concentration and a Jupiter buy and sell-back. Investigate a token for the full report.',
            '- Very new tokens often have thin liquidity and short price history, so their risk can change within hours.',
        ])];
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $new = isset($rep['data']['new_solana']) ? $rep['data']['new_solana'] : [];
        if (!$new) {
            return null;
        }
        $n = count($new);
        $bits = [];
        foreach (array_slice($new, 0, 4) as $c) {
            $bits[] = ($c['symbol'] !== '' ? $c['symbol'] : $c['id']) . ($c['level'] ? ' (' . $c['level'] . ' risk)' : ' (not screened)');
        }
        $count = isset(self::WORDS[$n]) ? self::WORDS[$n] : (string) $n;
        return 'New coins: ' . ucfirst($count) . ' new Solana ' . ($n === 1 ? 'listing' : 'listings') . ' on CoinGecko: ' . Token::listJoin($bits) . ($n > 4 ? ' and more' : '') . '.';
    }

    // One screened listing in prose: risk, score, liquidity, volume and what failed.
    private static function line(array $x, Ledger $L): string
    {
        $s = '**' . $x['level'] . ' risk**, with a risk score of ' . $L->t($x['e_score']) . '. It was added to CoinGecko ' . $L->t($x['e_listed']) . ' ago';
        $m = [];
        if ($L->has($x['e_liq'])) {
            $m[] = $L->t($x['e_liq']) . ' in its trading pools';
        }
        if ($L->has($x['e_vol'])) {
            $m[] = $L->t($x['e_vol']) . ' of trading over 24h';
        }
        $s .= $m ? ' and has ' . Token::listJoin($m) . '.' : '.';
        if ($x['failed']) {
            $s .= ' Failed checks: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['failed'])) . '.';
        }
        if ($x['warned']) {
            $s .= ' Needs caution: ' . Token::listJoin(array_map([Token::class, 'stripNums'], $x['warned'])) . '.';
        }
        return $s;
    }

    // Check labels mid-sentence: "Trade depth" becomes "trade depth", "DEX liquidity" stays.
    private static function lower(string $s): string
    {
        return preg_match('/^.\S*[A-Z]/u', $s) ? $s : lcfirst($s);
    }

    private static function sentence($s): string
    {
        $s = trim((string) $s);
        return $s === '' ? '' : Token::stripNums(rtrim($s, '.') . '.');
    }

    private static function sym(array $c): string
    {
        $s = $c['symbol'] !== '' ? $c['symbol'] : strtoupper($c['id']);
        return mb_substr($s, 0, 20);
    }
}
