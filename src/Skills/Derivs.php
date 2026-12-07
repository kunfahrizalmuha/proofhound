<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\CoinIndex;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Risk;

// Funding and basis radar for Solana-ecosystem assets. Reads the largest perpetual
// contracts on CoinGecko (sorted by open interest), keeps the ones on coins from
// CoinGecko's Solana ecosystem category plus SOL, and per asset weights each venue's
// funding rate by its open interest. A crowded long pays a weighted rate well above
// the standard baseline, a crowded short the mirror image. The board keeps coins
// native to Solana (their first CoinGecko platform is Solana); a focused asset may be
// any non-stable coin of the category. The state is stored for the other agents.
class Derivs
{
    // 250 contracts a page, largest open interest first.
    const PAGES = 12;
    // Crowding line, percent per funding interval as each venue quotes it.
    const CROWD = 0.03;
    // A contract whose index is further than this (percent) from the coin's spot price is another asset.
    const MATCH_GAP = 10.0;
    // One venue holding more than this share (percent) of an asset's open interest.
    const TOP_SHARE = 50.0;
    const ROWS = 12;

    public static function meta(): array
    {
        return [
            'kind' => 'derivs',
            'label' => 'Futures bets',
            'cmd' => 'funding',
            'emoji' => "\u{1F4CA}",
            'mcp' => 'funding_radar',
            'needs' => 'query',
            'optional' => true,
            'match' => '/\b(funding|basis|open interest|perps?|perpetuals?|derivatives?|futures(?: bets?)?)\b/',
            'plan' => 'Plan: read the largest perpetual contracts on CoinGecko, keep the Solana-ecosystem ones, weight each asset\'s funding by open interest across venues and flag crowded longs and shorts.',
            'blurb' => 'What traders on futures exchanges are betting on Solana coins: whether most bet on a rise or a fall, and how crowded that bet is.',
            'every' => 120,
            'example' => 'JUP',
        ];
    }

    public static function title(array $T): string
    {
        $d = $T['data'];
        return ($d['mode'] === 'focus' ? Token::stripNums($d['focus']['sym']) . ' futures bets, ' : 'Futures bets, ') . gmdate('M j, H:i') . ' UTC';
    }

    public static function collect(Ctx $ctx, array $opt): array
    {
        $L = $ctx->L;
        $f = [];
        $arg = trim(isset($opt['arg']) ? (string) $opt['arg'] : '');
        $mint = !empty($opt['mint']) ? $opt['mint'] : (is_sol_address($arg) ? $arg : null);
        $term = $mint ? '' : self::term($arg);

        $s = $ctx->begin('fetch', 'Reading the largest perpetual contracts and the Solana ecosystem coins on CoinGecko');
        $specs = ['eco' => ['path' => '/coins/markets', 'params' => ['vs_currency' => 'usd', 'category' => 'solana-ecosystem', 'order' => 'market_cap_desc', 'per_page' => 250, 'page' => 1], 'ttl' => 600, 'label' => 'Solana ecosystem coins by market cap', 'docs' => 'coins-markets']];
        for ($p = 1; $p <= self::PAGES; $p++) {
            $specs['d' . $p] = ['path' => '/derivatives', 'params' => ['per_page' => 250, 'page' => $p], 'ttl' => 300, 'label' => 'Perpetual contracts by open interest, page ' . $p, 'docs' => 'derivatives-tickers'];
        }
        $r = $ctx->cg->batch($specs);
        $pagesOk = 0;
        for ($p = 1; $p <= self::PAGES; $p++) {
            $pagesOk += $r['d' . $p]['ok'] ? 1 : 0;
        }
        if (!$r['eco']['ok'] || !$r['d1']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko did not answer');
            return ['ok' => false, 'error' => 'CoinGecko did not return ' . (!$r['eco']['ok'] ? 'the Solana ecosystem coins: ' . $r['eco']['error'] : 'the derivatives tickers: ' . $r['d1']['error'])];
        }
        $ctx->end($s, $pagesOk === self::PAGES ? 'ok' : 'warn', $pagesOk . ' of ' . self::PAGES . ' pages of contracts read');

        // The universe: category coins minus stablecoins and tokenized stocks, SOL always in.
        $s = $ctx->begin('analyze', 'Matching contracts to Solana-ecosystem coins and weighting funding by open interest');
        $first = self::firstPlatforms($ctx);
        $eco = [];
        $left = [];
        foreach ((array) $r['eco']['json'] as $i => $c) {
            $id = (string) $c['id'];
            $sym = strtoupper((string) $c['symbol']);
            if (isset($eco[$id])) {
                continue;
            }
            if (in_array($id, Wallet::STABLE_IDS, true) || in_array($sym, Wallet::STABLE_SYMS, true) || preg_match('/USD|EUR/', $sym) || preg_match('/xstock|tokenized|securities|staked|wrapped|bridged|wormhole|portal/i', (string) $c['name'])) {
                $left[$sym] = true;
                $left[$id] = true;
                continue;
            }
            $eco[$id] = ['id' => $id, 'sym' => $sym, 'name' => (string) $c['name'], 'image' => isset($c['image']) ? $c['image'] : null, 'px' => num(isset($c['current_price']) ? $c['current_price'] : null), 'native' => $id === 'solana' || ($first === null || (isset($first[$id]) && $first[$id] === 'solana'))];
        }
        if (!isset($eco['solana'])) {
            $eco['solana'] = ['id' => 'solana', 'sym' => 'SOL', 'name' => 'Solana', 'image' => null, 'px' => null, 'native' => true];
        }
        $bySym = [];
        foreach ($eco as $id => $c) {
            if (!isset($bySym[$c['sym']])) {
                $bySym[$c['sym']] = $id;
            }
        }

        // Valid perpetual rows per coin.
        $rows = [];
        $read = 0;
        $firstCall = $r['d1']['call'];
        for ($p = 1; $p <= self::PAGES; $p++) {
            $x = $r['d' . $p];
            if (!$x['ok']) {
                continue;
            }
            foreach ((array) $x['json'] as $i => $t) {
                $read++;
                if (!is_array($t) || (isset($t['contract_type']) && $t['contract_type'] !== 'perpetual')) {
                    continue;
                }
                $ix = num(isset($t['index']) ? $t['index'] : null);
                $id = self::coinFor($t, $ix, $eco, $bySym);
                if ($id === null) {
                    continue;
                }
                $fr = num(isset($t['funding_rate']) ? $t['funding_rate'] : null);
                $oi = num(isset($t['open_interest']) ? $t['open_interest'] : null);
                if ($fr === null || !$oi || $oi <= 0) {
                    continue;
                }
                $rows[$id][] = [
                    'call' => $x['call'], 'i' => $i, 'ex' => (string) $t['exchange_id'], 'market' => (string) $t['market'], 'contract' => (string) $t['symbol'],
                    'fr' => (float) $fr, 'oi' => (float) $oi, 'vol' => (float) num(isset($t['volume_24h']) ? $t['volume_24h'] : 0), 'basis' => num(isset($t['basis']) ? $t['basis'] : null),
                ];
            }
        }

        // Aggregate per asset.
        $assets = [];
        foreach ($rows as $id => $list) {
            usort($list, function ($a, $b) {
                return $b['oi'] <=> $a['oi'];
            });
            $oi = 0.0;
            $wsum = 0.0;
            $vol = 0.0;
            $bases = [];
            $byEx = [];
            foreach ($list as $x) {
                $oi += $x['oi'];
                $wsum += $x['fr'] * $x['oi'];
                $vol += $x['vol'];
                if ($x['basis'] !== null) {
                    $bases[] = (float) $x['basis'];
                }
                if (!isset($byEx[$x['ex']])) {
                    $byEx[$x['ex']] = ['market' => $x['market'], 'oi' => 0.0];
                }
                $byEx[$x['ex']]['oi'] += $x['oi'];
            }
            uasort($byEx, function ($a, $b) {
                return $b['oi'] <=> $a['oi'];
            });
            $top = reset($byEx);
            $w = $wsum / $oi;
            $venues = count($byEx);
            $assets[$id] = $eco[$id] + [
                'rows' => $list, 'oi' => $oi, 'w' => $w, 'vol' => $vol, 'basis' => $bases ? self::median($bases) : null, 'venues' => $venues,
                'top' => self::venueName($top['market']), 'share' => $top['oi'] / $oi * 100,
                'crowd' => $venues < 2 ? 'thin' : ($w > self::CROWD ? 'long' : ($w < -self::CROWD ? 'short' : 'neutral')),
            ];
        }
        uasort($assets, function ($a, $b) {
            return $b['oi'] <=> $a['oi'];
        });
        $board = array_filter($assets, function ($a) {
            return $a['native'];
        });
        $ctx->end($s, $board ? 'ok' : 'warn', count($board) . ' Solana-ecosystem assets with perpetuals, ' . count($assets) . ' in the wider category');
        if (!$board) {
            return ['ok' => false, 'error' => 'CoinGecko lists no perpetual contract on a Solana-ecosystem coin right now.'];
        }

        // Focus mode: resolve the argument to one asset.
        $focus = null;
        if ($mint || $term !== '') {
            $fid = null;
            if ($mint) {
                $cid = CoinIndex::coin($mint, $ctx);
                $fid = $cid !== null && isset($eco[$cid]) ? $cid : null;
            } else {
                $u = strtoupper($term);
                foreach ([$assets, $eco] as $pool) {
                    foreach ($pool as $id => $c) {
                        if ($c['sym'] === $u || $id === strtolower($term) || strtolower($c['name']) === strtolower($term)) {
                            $fid = $id;
                            break 2;
                        }
                    }
                }
            }
            $tops = array_slice(array_map(function ($a) {
                return $a['sym'];
            }, array_values($board)), 0, 3);
            $try = 'Try a ticker such as ' . (count($tops) > 1 ? implode(', ', array_slice($tops, 0, -1)) . ' or ' . $tops[count($tops) - 1] : $tops[0]) . ', or leave it empty for the whole board.';
            if ($fid === null && (isset($left[strtoupper($term)]) || isset($left[$term]))) {
                return ['ok' => false, 'error' => strtoupper($term) . ' is a stablecoin, or a wrapped, staked or tokenized asset, so its perpetuals (if any) track something else. ' . $try];
            }
            if ($fid === null) {
                return ['ok' => false, 'error' => 'No Solana-ecosystem coin on CoinGecko matches "' . mb_substr($mint ?: $arg, 0, 44) . '". ' . $try];
            }
            if (!isset($assets[$fid])) {
                return ['ok' => false, 'error' => $eco[$fid]['sym'] . ' has no perpetual contract among the largest ones CoinGecko lists, so there is no funding to read. Assets with perpetuals include ' . Token::listJoin($tops) . '.'];
            }
            $focus = $fid;
        }

        // Evidence: the board leaders, SOL, the crowded assets and the focused asset.
        $f['read'] = $L->derive('Perpetual contracts read', $read, 'count', 'Rows returned by CoinGecko /derivatives across the pages read, largest open interest first', [], ['call' => $firstCall, 'path' => '[*]']);
        $f['assets'] = $L->derive('Solana-ecosystem assets with perpetuals', count($board), 'count', 'Coins native to Solana in CoinGecko\'s Solana ecosystem category (plus SOL), stablecoins left out, with at least one valid perpetual contract', [], ['call' => $r['eco']['call'], 'path' => '[*].id']);
        $ecoOi = 0.0;
        foreach ($board as $a) {
            $ecoOi += $a['oi'];
        }
        $f['eco_oi'] = $L->derive('Open interest across Solana-ecosystem perpetuals', round($ecoOi), 'usd_c', 'Sum of open_interest over every valid perpetual contract on the assets above', [], ['call' => $firstCall, 'path' => '[*].open_interest']);
        $longs = array_values(array_filter($board, function ($a) {
            return $a['crowd'] === 'long';
        }));
        $shorts = array_values(array_filter($board, function ($a) {
            return $a['crowd'] === 'short';
        }));
        usort($longs, function ($a, $b) {
            return $b['w'] <=> $a['w'];
        });
        usort($shorts, function ($a, $b) {
            return $a['w'] <=> $b['w'];
        });
        // The most extreme funding on either side among assets with two or more venues.
        $multi = array_values(array_filter($board, function ($a) {
            return $a['venues'] >= 2;
        }));
        $hi = null;
        $lo = null;
        foreach ($multi as $a) {
            $hi = $hi === null || $a['w'] > $hi['w'] ? $a : $hi;
            $lo = $lo === null || $a['w'] < $lo['w'] ? $a : $lo;
        }
        $want = array_slice(array_keys($board), 0, self::ROWS);
        foreach (array_merge(array_slice($longs, 0, 4), array_slice($shorts, 0, 4), array_filter([$hi, $lo])) as $a) {
            $want[] = $a['id'];
        }
        $want[] = 'solana';
        if ($focus) {
            $want[] = $focus;
        }
        $rec = [];
        foreach (array_unique($want) as $id) {
            if (isset($assets[$id])) {
                $rec[$id] = self::record($L, $assets[$id]);
            }
        }
        if (isset($rec['solana']) && $ecoOi > 0) {
            $f['sol_share'] = $L->derive('SOL share of Solana-ecosystem open interest', round($assets['solana']['oi'] / $ecoOi * 100, 2), 'pct_abs', 'SOL open interest divided by the open interest across Solana-ecosystem perpetuals', [$rec['solana']['e']['oi'], $f['eco_oi']]);
        }

        // Venue rows of the focused asset.
        $venueRows = [];
        if ($focus) {
            $a = $assets[$focus];
            $L->prefix = self::label($a['sym']) . ': ';
            foreach (array_slice($a['rows'], 0, self::ROWS) as $x) {
                $v = self::venueName($x['market']) . ' ' . $x['contract'];
                $venueRows[] = $x + [
                    'e_fr' => $L->add($x['call'], $v . ' funding rate', round($x['fr'], 4), 'pct', $x['i'] . '.funding_rate', ['display' => self::sp($x['fr'], 4)]),
                    'e_oi' => $L->add($x['call'], $v . ' open interest', round($x['oi']), 'usd_c', $x['i'] . '.open_interest'),
                    'e_vol' => $L->add($x['call'], $v . ' 24h volume', round($x['vol']), 'usd_c', $x['i'] . '.volume_24h'),
                    'e_basis' => $x['basis'] !== null ? $L->add($x['call'], $v . ' basis', round($x['basis'], 3), 'pct', $x['i'] . '.basis', ['display' => self::sp($x['basis'], 3)]) : null,
                ];
            }
            $L->prefix = '';
        }

        // Compact state for the other agents, read before it is overwritten.
        $prev = json_decode((string) Db::kvGet('derivs_state', ''), true);
        $state = [];
        foreach ($board as $a) {
            if (!isset($state[$a['sym']])) {
                $state[$a['sym']] = ['f' => round($a['w'], 5), 'oi' => round($a['oi']), 'v' => $a['venues'], 'c' => $a['crowd']];
            }
        }
        $top10 = array_slice(array_keys($board), 0, 10);
        $turned = [];
        if (is_array($prev) && !empty($prev['at'])) {
            foreach ($board as $id => $a) {
                if (($id !== 'solana' && !in_array($id, $top10, true)) || !in_array($a['crowd'], ['long', 'short'], true)) {
                    continue;
                }
                $was = isset($prev[$a['sym']]['c']) ? $prev[$a['sym']]['c'] : null;
                if ($was !== $a['crowd']) {
                    $turned[] = ['sym' => $a['sym'], 'side' => $a['crowd'], 'f' => self::sp($a['w'], 4), 'oi' => Format::usd($a['oi'], true)];
                }
            }
        }
        Db::kvSet('derivs_state', json_enc($state + ['at' => time(), 'run' => $ctx->runId]));

        // Tables.
        $badge = function ($a) {
            $m = ['long' => ['warn', 'Crowded long'], 'short' => ['warn', 'Crowded short'], 'neutral' => ['pass', 'Neutral'], 'thin' => ['unknown', 'One venue']];
            return ['badge' => $m[$a['crowd']][0], 't' => $m[$a['crowd']][1]];
        };
        $tables = [];
        if ($focus) {
            $vr = [];
            foreach ($venueRows as $x) {
                $vr[] = [['t' => self::venueName($x['market']), 'sub' => $x['contract']], ['e' => $x['e_fr']], ['e' => $x['e_oi']], ['e' => $x['e_vol']], $x['e_basis'] ? ['e' => $x['e_basis']] : 'n/a'];
            }
            $tables[] = ['title' => $assets[$focus]['sym'] . ' perpetuals by venue', 'sub' => 'Largest open interest first. Funding is each venue\'s current rate per its own funding interval.', 'call' => $venueRows ? $venueRows[0]['call'] : null, 'cols' => ['Venue', ['t' => 'Funding', 'num' => true], ['t' => 'Open interest', 'num' => true], ['t' => '24h volume', 'num' => true, 'hide' => true], ['t' => 'Basis', 'num' => true, 'hide' => true]], 'rows' => $vr];
        }
        $br = [];
        foreach (array_slice($board, 0, self::ROWS, true) as $id => $a) {
            $e = $rec[$id]['e'];
            $br[] = [['tok' => ['symbol' => $a['sym'], 'name' => $a['name'], 'image' => $a['image']]], ['e' => $e['w']], ['e' => $e['oi']], ['e' => $e['vol']], $e['basis'] ? ['e' => $e['basis']] : 'n/a', ['e' => $e['venues']], $badge($a)];
        }
        $tables[] = ['title' => 'Solana-ecosystem perpetuals by open interest', 'sub' => 'Funding is weighted by each venue\'s open interest. Crowded means beyond ±' . self::CROWD . '% per interval with two or more venues.', 'call' => $firstCall, 'cols' => ['Asset', ['t' => 'Funding', 'num' => true], ['t' => 'Open interest', 'num' => true], ['t' => '24h volume', 'num' => true, 'hide' => true], ['t' => 'Basis', 'num' => true, 'hide' => true], ['t' => 'Venues', 'num' => true, 'hide' => true], 'Positioning'], 'rows' => $br];

        // Checks.
        $checks = [];
        $chk = function ($key, $label, $a, $named = false) use ($rec, $L) {
            $e = $rec[$a['id']]['e'];
            $st = in_array($a['crowd'], ['long', 'short'], true) ? 'warn' : ($a['crowd'] === 'thin' ? 'unknown' : 'pass');
            $txt = ($named ? '**' . self::label($a['sym']) . '**: the' : 'The') . ' funding rate (a fee between futures traders, weighted by bet size) is ' . $L->t($e['w']) . ' across ' . $L->t($e['venues']) . ' exchange' . ($a['venues'] === 1 ? '' : 's') . ', with ' . $L->t($e['oi']) . ' in open bets (open interest)';
            if ($a['crowd'] === 'long') {
                $txt .= '. That is above the ⟦+' . self::CROWD . '%⟧ line: traders betting on a rise are paying those betting on a fall to keep their bets open, so a sudden drop would hit a crowd of them at once.';
            } elseif ($a['crowd'] === 'short') {
                $txt .= '. That is below the ⟦' . Format::MINUS . self::CROWD . '%⟧ line: traders betting on a fall are the ones paying, which leaves room for a sharp jump up if they rush to close their bets (a squeeze).';
            } elseif ($a['crowd'] === 'thin') {
                $txt .= '. With only one exchange, there is too little to tell whether traders crowd one side.';
            } else {
                $txt .= '. That is inside the normal ⟦±' . self::CROWD . '%⟧ range: bets on a rise and bets on a fall are balanced.';
            }
            return Risk::check($key, $label, $st, $txt, [$e['w'], $e['venues'], $e['oi']]);
        };
        if ($focus) {
            $a = $assets[$focus];
            $e = $rec[$focus]['e'];
            $checks[] = $chk('funding', 'Futures bets on ' . $a['sym'], $a);
            $conc = $a['share'] > self::TOP_SHARE;
            $checks[] = Risk::check('venue_share', 'Biggest exchange\'s share', $conc ? 'warn' : 'pass', Token::stripNums($a['top']) . ' holds ' . $L->t($e['share']) . ' of all open futures bets on ' . self::label($a['sym']) . ($conc ? ', over ⟦' . (int) self::TOP_SHARE . '%⟧. That exchange\'s funding rate and its forced closing of losing bets (liquidations) set the tone for everyone.' : ', under ⟦' . (int) self::TOP_SHARE . '%⟧. The bets are spread across several exchanges.'), [$e['share']]);
            if ($focus !== 'solana' && isset($assets['solana'])) {
                $checks[] = $chk('sol_funding', 'Futures bets on SOL', $assets['solana']);
            }
        } else {
            if (isset($assets['solana'])) {
                $checks[] = $chk('sol_funding', 'Futures bets on SOL', $assets['solana']);
            }
            if ($hi) {
                $checks[] = $hi['crowd'] === 'long' ? $chk('crowded_long', 'Most crowded bet on a rise', $hi, true)
                    : Risk::check('crowded_long', 'Most crowded bet on a rise', 'pass', 'No coin traded on two or more exchanges has a funding rate (a fee between futures traders) above ⟦+' . self::CROWD . '%⟧. The highest rate, weighted by bet size, is on ' . self::label($hi['sym']) . ' at ' . $L->t($rec[$hi['id']]['e']['w']) . '.', [$rec[$hi['id']]['e']['w']]);
            }
            if ($lo) {
                $checks[] = $lo['crowd'] === 'short' ? $chk('crowded_short', 'Most crowded bet on a fall', $lo, true)
                    : Risk::check('crowded_short', 'Most crowded bet on a fall', 'pass', 'No coin traded on two or more exchanges has a funding rate (a fee between futures traders) below ⟦' . Format::MINUS . self::CROWD . '%⟧. The lowest rate, weighted by bet size, is on ' . self::label($lo['sym']) . ' at ' . $L->t($rec[$lo['id']]['e']['w']) . '.', [$rec[$lo['id']]['e']['w']]);
            }
        }

        $subject = $focus
            ? ['name' => $assets[$focus]['name'], 'symbol' => $assets[$focus]['sym'], 'image' => $assets[$focus]['image'], 'mint' => $focus === 'solana' ? null : CoinIndex::mint($focus, $ctx)]
            : ['name' => 'Solana futures bets', 'symbol' => 'PERPS', 'image' => null, 'mint' => null];
        $pick = function ($list) {
            return array_map(function ($a) {
                return $a['id'];
            }, $list);
        };
        $data = [
            'mode' => $focus ? 'focus' : 'board',
            'focus' => $focus ? ['id' => $focus, 'sym' => $assets[$focus]['sym']] : null,
            'rec' => $rec,
            'board' => array_slice(array_keys($board), 0, self::ROWS),
            'longs' => $pick($longs), 'shorts' => $pick($shorts),
            'hi' => $hi ? $hi['id'] : null, 'lo' => $lo ? $lo['id'] : null,
            'venues' => array_map(function ($x) {
                return ['venue' => self::venueName($x['market']), 'contract' => $x['contract'], 'e_fr' => $x['e_fr'], 'e_oi' => $x['e_oi'], 'fr' => $x['fr']];
            }, $venueRows),
            'turned' => $turned,
            'crowd' => self::CROWD,
            'tables' => $tables,
            'charts' => [],
        ];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => $checks, 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $d = $T['data'];
        $f = $T['f'];
        $R = $d['rec'];
        $c = $d['crowd'];
        $band = '⟦±' . $c . '%⟧';
        $line = function ($id, $why = true) use ($R, $L) {
            $a = $R[$id];
            $e = $a['e'];
            return '**' . self::label($a['sym']) . '**: funding ' . $L->t($e['w']) . ' on ' . $L->t($e['oi']) . ' of open interest across ' . $L->t($e['venues']) . ' venue' . ($a['venues'] === 1 ? '' : 's') . ($why ? ', ' . Token::stripNums($a['top']) . ' holding ' . $L->t($e['share']) . ' of it' : '');
        };
        $names = function ($ids) use ($R) {
            return Token::listJoin(array_map(function ($id) use ($R) {
                return '**' . self::label($R[$id]['sym']) . '**';
            }, array_slice($ids, 0, 4)));
        };
        $side = function ($a) {
            return ['long' => 'crowded long', 'short' => 'crowded short', 'neutral' => 'balanced', 'thin' => 'listed on one venue only'][$a['crowd']];
        };
        $sections = [];
        $method = implode("\n", [
            '- Funding is CoinGecko\'s current rate for each perpetual contract, in percent per that venue\'s funding interval (eight hours on most large venues, four on many newer listings, one on Hyperliquid). Each asset\'s rate is weighted by open interest, so the venues where the positions sit count most.',
            '- **Crowded long:** OI-weighted funding above ⟦+' . $c . '%⟧, three times the standard ⟦+0.01%⟧ eight-hour baseline, with at least two venues. Longs pay heavily to hold, and a drop can cascade through their liquidations.',
            '- **Crowded short:** below ⟦' . Format::MINUS . $c . '%⟧, shorts paying at the same magnitude, which leaves room for a squeeze.',
            '- Basis is CoinGecko\'s basis field, the median across contracts; it is context and does not drive the flags.',
            '- A contract counts for a coin only when its index sits within ⟦' . (int) self::MATCH_GAP . '%⟧ of the coin\'s CoinGecko spot price (or a thousand times it, for contracts such as ⟪1000BONK⟫). That screens out mislabeled rows and other assets that share a ticker.',
            '- The board keeps coins native to Solana from CoinGecko\'s Solana ecosystem category; multi-chain tokens can still be focused one at a time.',
        ]);

        if ($d['mode'] === 'focus') {
            $id = $d['focus']['id'];
            $a = $R[$id];
            $e = $a['e'];
            $sym = self::label($a['sym']);
            $verdict = $a['crowd'] === 'long' ? $sym . ' longs look crowded.' : ($a['crowd'] === 'short' ? $sym . ' shorts look crowded.' : ($a['crowd'] === 'thin' ? $sym . ' trades as a perpetual on one venue only, too thin to call crowding.' : $sym . ' positioning is balanced.'));
            $sum = $verdict . ' OI-weighted funding is ' . $L->t($e['w']) . ' per interval across ' . $L->t($e['venues']) . ' venue' . ($a['venues'] === 1 ? '' : 's') . ', on ' . $L->t($e['oi']) . ' of open interest and ' . $L->t($e['vol']) . ' of 24h perpetual volume.';
            if ($e['basis']) {
                $sum .= ' The median basis is ' . $L->t($e['basis']) . '.';
            }
            if ($id !== 'solana' && isset($R['solana'])) {
                $sum .= ' For comparison, SOL funding is ' . $L->t($R['solana']['e']['w']) . '.';
            }
            $v = $d['venues'];
            if ($v) {
                $hiV = $v[0];
                $loV = $v[0];
                foreach ($v as $x) {
                    $hiV = $x['fr'] > $hiV['fr'] ? $x : $hiV;
                    $loV = $x['fr'] < $loV['fr'] ? $x : $loV;
                }
                $lines = ['- Largest venue: **' . Token::stripNums($a['top']) . '**, with ' . $L->t($e['share']) . ' of all ' . $sym . ' perpetual open interest. Its biggest contract, ' . Token::stripNums($v[0]['contract']) . ' on ' . Token::stripNums($v[0]['venue']) . ', carries ' . $L->t($v[0]['e_oi']) . ' at ' . $L->t($v[0]['e_fr']) . ' funding.'];
                if ($hiV !== $loV) {
                    $lines[] = '- Funding runs from ' . $L->t($loV['e_fr']) . ' on ' . Token::stripNums($loV['venue']) . ' to ' . $L->t($hiV['e_fr']) . ' on ' . Token::stripNums($hiV['venue']) . ' among the largest contracts. ' . ($hiV['fr'] - $loV['fr'] > $c
                        ? 'A gap wider than ⟦' . $c . '%⟧ between venues is a carry trade for someone and a sign positioning is not uniform.'
                        : 'The venues broadly agree, inside a ⟦' . $c . '%⟧ range.');
                }
                $sections[] = ['title' => 'Funding by venue', 'md' => implode("\n", $lines)];
            }
            if (isset($R['solana']) && $id !== 'solana') {
                $sections[] = ['title' => 'Against the Solana board', 'md' => implode("\n", [
                    '- ' . $line('solana', false) . '; ' . $side($R['solana']) . '.',
                    '- Crowded longs on the board right now: ' . ($d['longs'] ? $names($d['longs']) : 'none') . '. Crowded shorts: ' . ($d['shorts'] ? $names($d['shorts']) : 'none') . '.',
                ])];
            }
            $sections[] = ['title' => 'How to read this', 'md' => $method];
            return ['summary' => $sum, 'sections' => $sections];
        }

        $nL = count($d['longs']);
        $nS = count($d['shorts']);
        if ($nL || $nS) {
            $parts = [];
            if ($nL) {
                $parts[] = 'crowded long' . ($nL === 1 ? '' : 's') . ': ' . $names($d['longs']);
            }
            if ($nS) {
                $parts[] = 'crowded short' . ($nS === 1 ? '' : 's') . ': ' . $names($d['shorts']);
            }
            $sum = ucfirst(implode('; ', $parts)) . '.';
        } else {
            $sum = 'No Solana-ecosystem perpetual is crowded right now: every asset with two or more venues has OI-weighted funding inside ' . $band . ' per interval.';
        }
        if (isset($R['solana'])) {
            $s = $R['solana'];
            $sum .= ' SOL positioning is ' . $side($s) . ': OI-weighted funding ' . $L->t($s['e']['w']) . ' across ' . $L->t($s['e']['venues']) . ' venues on ' . $L->t($s['e']['oi']) . ' of open interest' . (isset($f['sol_share']) ? ', ' . $L->t($f['sol_share']) . ' of the Solana-ecosystem total.' : '.');
        }
        $sum .= ' The radar read ' . $L->t($f['read']) . ' perpetual contracts and found ' . $L->t($f['assets']) . ' Solana-ecosystem assets among them.';

        $lines = [];
        foreach (array_slice($d['longs'], 0, 4) as $id) {
            $lines[] = '- ' . $line($id) . '. Crowded long.';
        }
        foreach (array_slice($d['shorts'], 0, 4) as $id) {
            $lines[] = '- ' . $line($id) . '. Crowded short.';
        }
        if (!$lines) {
            foreach (array_unique(array_filter([$d['hi'], $d['lo']])) as $id) {
                $lines[] = '- ' . $line($id) . ($id === $d['hi'] ? '. Highest funding on the board, still inside ' . $band . '.' : '. Lowest funding on the board, still inside ' . $band . '.');
            }
        }
        if ($lines) {
            $sections[] = ['title' => $nL || $nS ? 'Crowded positioning' : 'Closest to crowded', 'md' => implode("\n", $lines)];
        }
        $lines = [];
        foreach (array_slice($d['board'], 0, 5) as $id) {
            if ($id !== 'solana') {
                $lines[] = '- ' . $line($id) . '; ' . $side($R[$id]) . '.';
            }
        }
        if ($lines) {
            $sections[] = ['title' => 'Where the open interest sits', 'md' => implode("\n", array_slice($lines, 0, 4))];
        }
        $sections[] = ['title' => 'How to read this', 'md' => $method];
        return ['summary' => $sum, 'sections' => $sections];
    }

    public static function alert(array $rep)
    {
        $t = isset($rep['data']['turned']) ? $rep['data']['turned'] : [];
        if (!$t || (isset($rep['data']['mode']) && $rep['data']['mode'] !== 'board')) {
            return null;
        }
        $bits = [];
        foreach (array_slice($t, 0, 4) as $x) {
            $bits[] = $x['sym'] . ' became a crowded bet on a ' . ($x['side'] === 'short' ? 'fall' : 'rise') . ' (funding ' . $x['f'] . ' per interval, ' . $x['oi'] . ' in open bets)';
        }
        return 'Futures bets: ' . implode('; ', $bits) . '.';
    }

    // ---------- Helpers ----------

    // Figures of one asset, under its symbol.
    private static function record(Ledger $L, array $a): array
    {
        $L->prefix = self::label($a['sym']) . ': ';
        $o = ['call' => $a['rows'][0]['call'], 'path' => '[*] where coin_id is ' . $a['id']];
        $e = [
            'w' => $L->derive('OI-weighted funding', round($a['w'], 4), 'pct', 'Sum of each perpetual contract\'s funding_rate times its open_interest, divided by the total open interest. Percent per each venue\'s funding interval', [], $o + ['display' => self::sp($a['w'], 4)]),
            'oi' => $L->derive('Perpetual open interest', round($a['oi']), 'usd_c', 'Sum of open_interest in USD over the asset\'s perpetual contracts', [], $o),
            'vol' => $L->derive('24h perpetual volume', round($a['vol']), 'usd_c', 'Sum of volume_24h in USD over the asset\'s perpetual contracts', [], $o),
            'basis' => $a['basis'] !== null ? $L->derive('Median basis', round($a['basis'], 3), 'pct', 'Median of CoinGecko\'s basis field across the asset\'s perpetual contracts', [], $o + ['display' => self::sp($a['basis'], 3)]) : null,
            'venues' => $L->derive('Perpetual venues', $a['venues'], 'count', 'Distinct exchanges listing a valid perpetual contract on the asset', [], $o),
            'share' => $L->derive('Largest venue share of open interest', round($a['share'], 2), 'pct_abs', 'Open interest on ' . $a['top'] . ' divided by the asset\'s total open interest', [], $o),
        ];
        $L->prefix = '';
        return ['id' => $a['id'], 'sym' => $a['sym'], 'name' => $a['name'], 'crowd' => $a['crowd'], 'venues' => $a['venues'], 'top' => $a['top'], 'e' => $e];
    }

    // The category coin a contract trades, or null. CoinGecko's coin_id is tried first, then the
    // index symbol with scale prefixes removed (1000BONK, kPEPE, KuCoin's KSOLUSDT). Either way the
    // contract's index must sit within MATCH_GAP of the coin's spot price, at a scale of one or
    // a thousand, which rejects mislabeled coin_ids and other assets that share a ticker.
    private static function coinFor(array $t, $ix, array $eco, array $bySym)
    {
        $cands = [];
        if (!empty($t['coin_id']) && isset($eco[(string) $t['coin_id']])) {
            $cands[] = (string) $t['coin_id'];
        }
        $s = strtoupper((string) (isset($t['index_id']) ? $t['index_id'] : ''));
        foreach (array_unique([$s, preg_replace('/^(1000000|1000|1M|K)/', '', $s), preg_replace('/(USDT|USDC|USD)M?$/', '', preg_replace('/^K/', '', $s))]) as $sym) {
            if ($sym !== '' && isset($bySym[$sym])) {
                $cands[] = $bySym[$sym];
            }
        }
        foreach (array_unique($cands) as $id) {
            $px = $eco[$id]['px'];
            if ($px === null || $px <= 0) {
                if (!empty($t['coin_id']) && $t['coin_id'] === $id) {
                    return $id;
                }
                continue;
            }
            if (!$ix || $ix <= 0) {
                continue;
            }
            foreach ([1, 1000, 1000000] as $k) {
                if (abs($ix / ($px * $k) - 1) * 100 <= self::MATCH_GAP) {
                    return $id;
                }
            }
        }
        return null;
    }

    // Signed percent with fixed decimals, minus sign as in Format.
    private static function sp($v, int $dec): string
    {
        $v = (float) $v;
        $r = round($v, $dec);
        if ($r == 0.0) {
            return number_format(0, $dec) . '%';
        }
        return ($r < 0 ? Format::MINUS : '+') . number_format(abs($r), $dec) . '%';
    }

    private static function median(array $a)
    {
        sort($a);
        $n = count($a);
        return $n % 2 ? $a[intdiv($n, 2)] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    }

    private static function venueName(string $m): string
    {
        return trim(preg_replace('/\s*\((Futures|Derivatives)\)$|\s+(Futures|Derivatives)$/i', '', $m)) ?: $m;
    }

    private static function label(string $sym): string
    {
        return Token::stripNums($sym);
    }

    // The ticker in a free-text argument such as "funding for JUP".
    private static function term(string $arg): string
    {
        $a = trim(strtolower(str_replace(['$', '?', ',', '.'], ' ', $arg)));
        if (strpos($a, ' ') === false) {
            return $a;
        }
        $a = preg_replace('/\b(funding|rates?|basis|open interest|oi|perps?|perpetuals?|derivatives?|radar|for|on|of|in|the|and|show|me|what|whats|is|check)\b/', ' ', $a);
        $a = trim(preg_replace('/\s+/', ' ', $a));
        return $a;
    }

    // Each coin's first CoinGecko platform ('' for a chain's own coin), or null when the list is unavailable.
    private static function firstPlatforms(Ctx $ctx)
    {
        $r = $ctx->cg->get(['path' => '/coins/list', 'params' => ['include_platform' => 'true'], 'ttl' => 86400, 'label' => 'CoinGecko coin list with platforms', 'docs' => 'coins-list', 'record' => false]);
        if (!$r['ok']) {
            return null;
        }
        $out = [];
        foreach ((array) $r['json'] as $c) {
            $p = '';
            foreach ((array) (isset($c['platforms']) ? $c['platforms'] : []) as $k => $v) {
                if ($k !== '' && $v !== null && $v !== '') {
                    $p = (string) $k;
                    break;
                }
            }
            $out[$c['id']] = $p;
        }
        return $out;
    }
}
