<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Format;
use Proofhound\Ledger;

// The 24/7 market agent: which of a wallet's holdings are in today's news, and
// how have they moved since each headline? Holdings come from CoinGecko's wallet
// balances, headlines from CoinGecko News (matched on related_coin_ids), and the
// move since each headline from the coin's price chart starting at posted_at.
// Without a wallet it briefs the market: the headlines that touch trending coins
// and the day's biggest movers. Headline text is quoted, never read as data.
class News
{
    const PAGES = 3;
    const MAX_MATCHES = 6;

    public static function collect(Ctx $ctx, $address = null): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', $address ? 'Reading the wallet\'s holdings and the latest CoinGecko news' : 'Reading the latest CoinGecko news, trending coins and top movers');
        $specs = [
            'trending' => ['path' => '/search/trending', 'ttl' => 300, 'label' => 'Trending coins in CoinGecko searches', 'docs' => 'trending-search'],
            'movers' => CoinGecko::sGainersLosers(),
            'global' => CoinGecko::sGlobal(),
        ];
        for ($p = 1; $p <= self::PAGES; $p++) {
            $specs['news' . $p] = ['path' => '/news', 'params' => ['per_page' => 20, 'page' => $p], 'ttl' => 300, 'label' => 'CoinGecko news, page ' . $p, 'docs' => 'news'];
        }
        if ($address) {
            $specs['bal'] = ['path' => '/onchain/wallets/' . $address . '/balances', 'params' => ['networks' => 'solana', 'per_page' => 100, 'value_usd_min' => 1], 'ttl' => 120, 'label' => 'Wallet token balances', 'docs' => 'wallet-token-balances'];
        }
        $r = $ctx->cg->batch($specs);
        $ctx->end($s, 'ok', count(array_filter($r, function ($x) {
            return $x['ok'];
        })) . ' of ' . count($r) . ' CoinGecko endpoints answered');

        // Holdings listed on CoinGecko (a coin ID) and worth at least a dollar, largest first.
        $holdings = [];
        if ($address) {
            if (!$r['bal']['ok']) {
                return ['ok' => false, 'error' => 'CoinGecko did not return this wallet\'s balances: ' . $r['bal']['error']];
            }
            $bc = $r['bal']['call'];
            foreach ((array) dig($r['bal']['json'], 'data.attributes.balances', []) as $i => $b) {
                $v = num($b['value_usd']);
                if (empty($b['coingecko_coin_id']) || $v === null || $v < 1) {
                    continue;
                }
                $id = $b['coingecko_coin_id'];
                if (isset($holdings[$id])) {
                    continue;
                }
                $sym = strtoupper((string) $b['symbol']);
                $holdings[$id] = [
                    'id' => $id, 'symbol' => $sym, 'name' => $b['name'], 'mint' => $b['address'], 'value' => $v,
                    'amount' => num($b['balance']), 'price' => num($b['price_usd']), 'chg24' => num($b['h24_price_change_percentage']),
                    'e_value' => $L->add($bc, $sym . ' position value', round($v, 2), 'usd', 'data.attributes.balances.' . $i . '.value_usd'),
                    'e_chg' => $L->add($bc, $sym . ' 24h change', num($b['h24_price_change_percentage']), 'pct', 'data.attributes.balances.' . $i . '.h24_price_change_percentage'),
                ];
            }
            uasort($holdings, function ($a, $b) {
                return $b['value'] <=> $a['value'];
            });
            $total = array_sum(array_column($holdings, 'value'));
            $f['total'] = $L->derive('Value of listed holdings', round($total, 2), 'usd', 'Sum of position values for tokens with a CoinGecko coin ID, worth at least 1 USD', [], ['call' => $bc, 'path' => 'data.attributes.balances[*].value_usd']);
            $f['listed'] = $L->derive('Holdings listed on CoinGecko', count($holdings), 'count', 'Tokens with a CoinGecko coin ID worth at least 1 USD', [], ['call' => $bc, 'path' => 'data.attributes.balances[*].coingecko_coin_id']);
        }

        // Headlines. In wallet mode, also ask for each of the three largest holdings' own news.
        $items = [];
        for ($p = 1; $p <= self::PAGES; $p++) {
            if ($r['news' . $p]['ok']) {
                foreach ((array) $r['news' . $p]['json'] as $i => $n) {
                    $items[] = $n + ['_call' => $r['news' . $p]['call'], '_path' => $i];
                }
            }
        }
        if ($holdings) {
            $specs = [];
            foreach (array_slice(array_keys($holdings), 0, 3) as $k => $id) {
                $specs['c' . $k] = ['path' => '/news', 'params' => ['per_page' => 10, 'page' => 1, 'coin_id' => $id], 'ttl' => 300, 'label' => 'CoinGecko news for ' . $holdings[$id]['symbol'], 'docs' => 'news'];
            }
            foreach ($ctx->cg->batch($specs) as $x) {
                if ($x['ok']) {
                    foreach ((array) $x['json'] as $i => $n) {
                        $items[] = $n + ['_call' => $x['call'], '_path' => $i];
                    }
                }
            }
        }
        $seen = [];
        $news = [];
        foreach ($items as $n) {
            $key = isset($n['url']) ? $n['url'] : $n['title'];
            if (isset($seen[$key]) || empty($n['posted_at'])) {
                continue;
            }
            $seen[$key] = true;
            $news[] = $n;
        }
        $f['headlines'] = $L->derive('Headlines read', count($news), 'count', 'Distinct CoinGecko news items across the pages read', []);

        // Trending and movers: the market-mode subjects, and context in wallet mode.
        $trending = [];
        if ($r['trending']['ok']) {
            foreach ((array) dig($r['trending']['json'], 'coins', []) as $i => $c) {
                $it = $c['item'];
                $trending[$it['id']] = ['id' => $it['id'], 'symbol' => strtoupper((string) $it['symbol']), 'name' => $it['name'], 'rank' => $it['market_cap_rank'], 'chg24' => num(dig($it, 'data.price_change_percentage_24h.usd')), 'i' => $i];
            }
        }
        $movers = [];
        if ($r['movers']['ok']) {
            foreach (['top_gainers', 'top_losers'] as $side) {
                foreach ((array) dig($r['movers']['json'], $side, []) as $i => $c) {
                    $movers[$c['id']] = ['id' => $c['id'], 'symbol' => strtoupper((string) $c['symbol']), 'name' => $c['name'], 'chg24' => num(isset($c['usd_24h_change']) ? $c['usd_24h_change'] : null), 'side' => $side, 'i' => $i];
                }
            }
        }
        $subjects = $holdings ?: [];
        if (!$address) {
            foreach ($trending + $movers as $id => $c) {
                $subjects[$id] = $c;
            }
        }

        // Match headlines to subjects, newest first, one headline per coin.
        // Stablecoins do not move on news, headlines older than a week are not today's news, and one line per symbol.
        $matches = [];
        $symbols = [];
        foreach ($news as $n) {
            if (strtotime($n['posted_at']) < time() - 7 * 86400) {
                continue;
            }
            foreach ((array) $n['related_coin_ids'] as $cid) {
                if (!isset($subjects[$cid]) || isset($matches[$cid]) || in_array($cid, Wallet::STABLE_IDS, true) || isset($symbols[$subjects[$cid]['symbol']])) {
                    continue;
                }
                $matches[$cid] = ['coin' => $subjects[$cid], 'news' => $n];
                $symbols[$subjects[$cid]['symbol']] = true;
            }
            if (count($matches) >= self::MAX_MATCHES) {
                break;
            }
        }

        // How each matched coin moved since its headline.
        $s = $ctx->begin('fetch', 'Measuring how each coin moved since its headline');
        $specs = [];
        $now = time();
        foreach ($matches as $cid => $m) {
            $t0 = strtotime($m['news']['posted_at']);
            $specs[$cid] = ['path' => '/coins/' . rawurlencode($cid) . '/market_chart/range', 'params' => ['vs_currency' => 'usd', 'from' => $t0 - 900, 'to' => $now], 'ttl' => 300, 'label' => 'Price of ' . $m['coin']['symbol'] . ' since the headline', 'docs' => 'coins-id-market-chart-range'];
        }
        $px = $specs ? $ctx->cg->batch($specs) : [];
        foreach ($matches as $cid => $m) {
            $sym = $m['coin']['symbol'];
            $n = $m['news'];
            $t0 = strtotime($n['posted_at']);
            $matches[$cid]['e_title'] = $L->add($n['_call'], $sym . ' headline', (string) $n['title'], 'text', '[' . $n['_path'] . '].title', ['display' => (string) $n['title']]);
            $matches[$cid]['e_ago'] = $L->derive($sym . ' headline age', round(($now - $t0) / 3600, 2), 'hours', 'Now minus the headline\'s posted_at', [], ['call' => $n['_call'], 'path' => '[' . $n['_path'] . '].posted_at']);
            $x = isset($px[$cid]) ? $px[$cid] : null;
            $pts = $x && $x['ok'] ? (array) dig($x['json'], 'prices', []) : [];
            if (count($pts) >= 2) {
                $then = null;
                foreach ($pts as $p) {
                    if ($p[0] / 1000 >= $t0 - 900) {
                        $then = $p;
                        break;
                    }
                }
                $then = $then ?: $pts[0];
                $last = $pts[count($pts) - 1];
                $o = ['call' => $x['call'], 'path' => 'prices'];
                $matches[$cid]['e_then'] = $L->derive($sym . ' price at the headline', (float) $then[1], 'usd', 'First price point at or after the headline time', [], $o);
                $matches[$cid]['e_now'] = $L->derive($sym . ' price now', (float) $last[1], 'usd', 'Last price point', [], $o);
                $matches[$cid]['since'] = $then[1] > 0 ? round(($last[1] / $then[1] - 1) * 100, 2) : null;
                $matches[$cid]['e_since'] = $L->derive($sym . ' move since the headline', $matches[$cid]['since'], 'pct', 'Price now divided by the price at the headline, minus 1', [$matches[$cid]['e_then'], $matches[$cid]['e_now']]);
            }
        }
        $ctx->end($s, 'ok', count($matches) . ' coin(s) matched to headlines');

        // Portfolio value over the last 24h for the largest holdings (wallet mode).
        $data = ['address' => $address, 'matches' => array_values($matches), 'holdings' => array_values($holdings), 'tables' => [], 'charts' => []];
        if ($holdings) {
            $top = array_slice($holdings, 0, 6, true);
            $specs = [];
            foreach ($top as $id => $h) {
                $specs[$id] = ['path' => '/coins/' . rawurlencode($id) . '/market_chart', 'params' => ['vs_currency' => 'usd', 'days' => 1], 'ttl' => 600, 'label' => 'Price history of ' . $h['symbol'] . ' (24h)', 'docs' => 'coins-id-market-chart'];
            }
            $hist = $ctx->cg->batch($specs);
            $base = null;
            foreach ($top as $id => $h) {
                if ($hist[$id]['ok'] && count((array) dig($hist[$id]['json'], 'prices', [])) > 2) {
                    $base = $base ?: $id;
                }
            }
            if ($base) {
                $series = [];
                foreach ((array) dig($hist[$base]['json'], 'prices', []) as $k => $p) {
                    if ($k % 6 !== 0) {
                        continue;
                    }
                    $sum = 0.0;
                    foreach ($top as $id => $h) {
                        $ps = $hist[$id]['ok'] ? (array) dig($hist[$id]['json'], 'prices', []) : [];
                        if (!$ps || $h['amount'] === null) {
                            continue;
                        }
                        $best = $ps[0];
                        foreach ($ps as $q) {
                            if (abs($q[0] - $p[0]) < abs($best[0] - $p[0])) {
                                $best = $q;
                            }
                        }
                        $sum += $h['amount'] * $best[1];
                    }
                    $series[] = [(int) ($p[0] / 1000), round($sum, 2)];
                }
                if (count($series) > 2) {
                    $f['pf_start'] = $L->derive('Largest holdings, value 24h ago', $series[0][1], 'usd', 'Balance times price 24h ago, summed over the six largest holdings', [], ['call' => $hist[$base]['call'], 'path' => 'prices']);
                    $f['pf_end'] = $L->derive('Largest holdings, value now', $series[count($series) - 1][1], 'usd', 'Balance times the latest price, summed over the six largest holdings', [], ['call' => $hist[$base]['call'], 'path' => 'prices']);
                    $f['pf_chg'] = $L->derive('Largest holdings, 24h change', $series[0][1] > 0 ? round(($series[count($series) - 1][1] / $series[0][1] - 1) * 100, 2) : null, 'pct', 'Value now divided by value 24h ago, minus 1', [$f['pf_start'], $f['pf_end']]);
                    $data['charts'][] = ['title' => 'Your largest holdings over 24h', 'sub' => 'Current balances valued at CoinGecko\'s price history, six largest listed holdings.', 'points' => $series, 'label' => 'Value', 'date' => 'M j, H:i'];
                }
            }
        }
        if ($r['global']['ok']) {
            $f['g_mcap'] = $L->add($r['global']['call'], 'Total crypto market cap', num(dig($r['global']['json'], 'data.total_market_cap.usd')), 'usd_c', 'data.total_market_cap.usd');
            $f['g_chg'] = $L->add($r['global']['call'], 'Total market cap, 24h change', num(dig($r['global']['json'], 'data.market_cap_change_percentage_24h_usd')), 'pct', 'data.market_cap_change_percentage_24h_usd');
        }
        // Holdings that are trending or among the day's movers.
        $hot = [];
        foreach ($holdings as $id => $h) {
            if (isset($trending[$id])) {
                $hot[] = ['h' => $h, 'why' => 'trending in CoinGecko searches'];
            } elseif (isset($movers[$id])) {
                $hot[] = ['h' => $h, 'why' => $movers[$id]['side'] === 'top_gainers' ? 'among the top gainers' : 'among the top losers'];
            }
        }
        $data['hot'] = $hot;
        if (!$address) {
            $rowsT = [];
            foreach (array_slice($trending, 0, 7) as $c) {
                $rowsT[] = [['tok' => ['symbol' => $c['symbol'], 'name' => $c['name']]], $c['rank'] ? '#' . $c['rank'] : 'n/a', $c['chg24'] !== null ? ['chg' => $c['chg24']] : 'n/a', isset($matches[$c['id']]) ? ['badge' => 'warn', 't' => 'In the news'] : ''];
            }
            $data['tables'][] = ['title' => 'Trending in CoinGecko searches', 'call' => $r['trending']['call'], 'cols' => ['Coin', ['t' => 'Rank', 'num' => true], ['t' => '24h', 'num' => true], 'News'], 'rows' => $rowsT];
        }
        $rows = [];
        foreach ($matches as $m) {
            $rows[] = [['tok' => ['symbol' => $m['coin']['symbol'], 'name' => $m['coin']['name']]], ['t' => mb_substr((string) $m['news']['title'], 0, 90), 'sub' => (string) $m['news']['source_name'] . ', ' . ago(strtotime($m['news']['posted_at'])), 'e' => $m['e_title']], isset($m['e_since']) ? ['chg' => $m['since'], 'e' => $m['e_since']] : 'n/a'];
        }
        array_unshift($data['tables'], ['title' => $address ? 'Headlines that touch your holdings' : 'Headlines that touch trending coins and movers', 'sub' => 'From CoinGecko News, matched on each article\'s related coins.', 'cols' => ['Coin', 'Headline', ['t' => 'Since', 'num' => true]], 'rows' => $rows]);
        $subject = $address ? ['name' => 'Wallet ' . short_addr($address), 'symbol' => 'NEWS', 'image' => null, 'mint' => null, 'address' => $address] : ['name' => 'Crypto news', 'symbol' => 'NEWS', 'image' => null, 'mint' => null];
        return ['ok' => true, 'subject' => $subject, 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $f = $T['f'];
        $d = $T['data'];
        $t = function ($k) use ($L, $f) {
            return $L->t(isset($f[$k]) ? $f[$k] : null);
        };
        $lines = [];
        foreach ($d['matches'] as $m) {
            $lines[] = '- **' . Token::stripNums($m['coin']['symbol']) . '**: ⟪' . str_replace(['⟪', '⟫'], '', (string) $m['news']['title']) . '⟫ (' . $m['news']['source_name'] . ', ' . $L->t($m['e_ago']) . ' ago)' . (isset($m['e_since']) ? '; it moved ' . $L->t($m['e_since']) . ' since, from ' . $L->t($m['e_then']) . ' to ' . $L->t($m['e_now']) : '') . '.';
        }
        $n = count($d['matches']);
        if ($d['address']) {
            $sum = $n
                ? $n . ' of your ' . $t('listed') . ' listed holdings ' . ($n === 1 ? 'is' : 'are') . ' in the latest CoinGecko news: ' . Token::listJoin(array_map(function ($m) {
                    return '**' . Token::stripNums($m['coin']['symbol']) . '**';
                }, $d['matches'])) . '.'
                : 'None of your ' . $t('listed') . ' listed holdings appears in the ' . $t('headlines') . ' latest CoinGecko headlines.';
            $sum = str_replace($n . ' of your', $n === 1 ? 'One of your' : ($n === 0 ? 'None of your' : 'Several of your'), $sum);
            if (isset($f['pf_chg'])) {
                $sum .= ' Your largest holdings moved ' . $t('pf_chg') . ' over 24h, to ' . $t('pf_end') . '.';
            }
        } else {
            $sum = 'Across ' . $t('headlines') . ' latest CoinGecko headlines, ' . ($n ? Token::listJoin(array_map(function ($m) {
                return '**' . Token::stripNums($m['coin']['symbol']) . '**';
            }, $d['matches'])) . ' are both in the news and trending or among the day\'s biggest movers.' : 'none touches the coins trending in searches or the day\'s biggest movers.');
        }
        if (isset($f['g_chg'])) {
            $sum .= ' The whole crypto market moved ' . $t('g_chg') . ' in 24h, to ' . $t('g_mcap') . '.';
        }
        $sections = [];
        if ($lines) {
            $sections[] = ['title' => $d['address'] ? 'Headlines that touch your holdings' : 'Headlines and how the coins moved since', 'md' => implode("\n", $lines)];
        }
        if (!empty($d['hot'])) {
            $hl = [];
            foreach ($d['hot'] as $x) {
                $hl[] = '- **' . Token::stripNums($x['h']['symbol']) . '** is ' . $x['why'] . '; your position is ' . $L->t($x['h']['e_value']) . ', ' . $L->t($x['h']['e_chg']) . ' in 24h.';
            }
            $sections[] = ['title' => 'Holdings the market is watching', 'md' => implode("\n", $hl)];
        }
        if ($d['address'] && $d['holdings']) {
            $hl = [];
            foreach (array_slice($d['holdings'], 0, 5) as $h) {
                $hl[] = '- **' . Token::stripNums($h['symbol']) . '** ' . $L->t($h['e_value']) . ', ' . $L->t($h['e_chg']) . ' in 24h.';
            }
            $sections[] = ['title' => 'Largest holdings', 'md' => implode("\n", $hl) . "\n- Headlines are quoted as published; they are context, not evidence."];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }
}
