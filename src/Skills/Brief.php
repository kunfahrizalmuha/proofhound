<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Ledger;
use Proofhound\Solana;

// Solana market brief, written on a schedule: movers among the largest Solana
// coins, sector moves, trending pools screened on Solana, and Solana news.
class Brief
{
    public static function collect(Ctx $ctx): array
    {
        $L = $ctx->L;
        $f = [];
        $data = ['gainers' => [], 'losers' => [], 'sectors' => [], 'trending' => [], 'news' => []];

        $s = $ctx->begin('fetch', 'Pulling Solana markets, sectors, trending pools and insights from CoinGecko');
        $r = $ctx->cg->batch([
            'markets' => CoinGecko::sMarkets('solana-ecosystem', 100),
            'sol' => CoinGecko::sSimplePrice(['solana']),
            'cats' => CoinGecko::sCategories(),
            'trending' => CoinGecko::sTrendingPools('24h'),
            'insights' => CoinGecko::sInsights(null, 20),
            'global' => CoinGecko::sGlobal(),
        ]);
        if (!$r['markets']['ok']) {
            $ctx->end($s, 'error', 'CoinGecko did not return Solana markets');
            return ['ok' => false, 'error' => 'CoinGecko did not return Solana markets: ' . $r['markets']['error']];
        }
        $ctx->end($s, 'ok', count((array) $r['markets']['json']) . ' Solana coins, ' . count((array) dig($r['trending']['json'], 'data', [])) . ' trending pools');

        if ($r['sol']['ok']) {
            $f['sol'] = $L->add($r['sol']['call'], 'SOL price', num(dig($r['sol']['json'], 'solana.usd')), 'usd', 'solana.usd');
            $f['sol24'] = $L->add($r['sol']['call'], 'SOL 24h change', num(dig($r['sol']['json'], 'solana.usd_24h_change')), 'pct', 'solana.usd_24h_change');
        }
        if ($r['global']['ok']) {
            $f['global24'] = $L->add($r['global']['call'], 'Total crypto market cap change, 24h', num(dig($r['global']['json'], 'data.market_cap_change_percentage_24h_usd')), 'pct', 'data.market_cap_change_percentage_24h_usd');
        }

        // Movers among the 100 largest Solana coins (at least 25M market cap).
        $mc = $r['markets']['call'];
        $rows = [];
        $ids = [];
        foreach ((array) $r['markets']['json'] as $i => $c) {
            $ids[$c['id']] = true;
            $chg = num(isset($c['price_change_percentage_24h']) ? $c['price_change_percentage_24h'] : null);
            if ($chg === null || (float) num($c['market_cap']) < 25000000) {
                continue;
            }
            $rows[] = ['i' => $i, 'id' => $c['id'], 'name' => $c['name'], 'symbol' => strtoupper($c['symbol']), 'image' => $c['image'], 'chg' => $chg, 'price' => num($c['current_price']), 'mcap' => num($c['market_cap'])];
        }
        usort($rows, function ($a, $b) {
            return $b['chg'] <=> $a['chg'];
        });
        $f['universe'] = $L->derive('Solana coins in the mover screen', count($rows), 'count', 'Coins in the Solana Ecosystem category with at least 25M USD market cap and a 24h change', [], ['call' => $mc, 'path' => '[*]']);
        $up = 0;
        foreach ($rows as $x) {
            $up += $x['chg'] > 0 ? 1 : 0;
        }
        $f['up'] = $L->derive('Solana coins up on the day', $up, 'count', 'Coins in the screen with a positive 24h change', [], ['call' => $mc, 'path' => '[*].price_change_percentage_24h']);
        foreach (array_slice($rows, 0, 3) as $x) {
            $x['e'] = $L->add($mc, $x['symbol'] . ' 24h change', $x['chg'], 'pct', $x['i'] . '.price_change_percentage_24h');
            $data['gainers'][] = $x;
        }
        foreach (array_slice(array_reverse($rows), 0, 3) as $x) {
            $x['e'] = $L->add($mc, $x['symbol'] . ' 24h change', $x['chg'], 'pct', $x['i'] . '.price_change_percentage_24h');
            $data['losers'][] = $x;
        }

        if ($r['cats']['ok']) {
            foreach ((array) $r['cats']['json'] as $i => $c) {
                if (in_array($c['id'], ['solana-meme-coins', 'solana-ecosystem', 'token-2022'], true) && num($c['market_cap_change_24h']) !== null && num($c['market_cap'])) {
                    $data['sectors'][] = ['name' => $c['name'], 'e' => $L->add($r['cats']['call'], $c['name'] . ' market cap change, 24h', num($c['market_cap_change_24h']), 'pct', $i . '.market_cap_change_24h'), 'e_mcap' => $L->add($r['cats']['call'], $c['name'] . ' market cap', num($c['market_cap']), 'usd_c', $i . '.market_cap')];
                }
            }
        }

        // Trending pools, with their base mints read on Solana in one call.
        if ($r['trending']['ok']) {
            $tc = $r['trending']['call'];
            $meta = [];
            foreach ((array) dig($r['trending']['json'], 'included', []) as $inc) {
                $meta[$inc['type'] . ':' . $inc['id']] = $inc['attributes'];
            }
            $mints = [];
            foreach (array_slice((array) dig($r['trending']['json'], 'data', []), 0, 6) as $i => $p) {
                $bid = (string) dig($p, 'relationships.base_token.data.id');
                if (strpos($bid, 'solana_') !== 0) {
                    continue;
                }
                $m = substr($bid, 7);
                $bm = isset($meta['token:' . $bid]) ? $meta['token:' . $bid] : [];
                $data['trending'][] = [
                    'i' => $i, 'mint' => $m, 'name' => $p['attributes']['name'],
                    'symbol' => isset($bm['symbol']) ? $bm['symbol'] : explode(' / ', $p['attributes']['name'])[0],
                    'image' => isset($bm['image_url']) && strpos((string) $bm['image_url'], 'missing') === false ? $bm['image_url'] : null,
                    'e_liq' => $L->add($tc, 'Trending pool liquidity (' . $p['attributes']['name'] . ')', num($p['attributes']['reserve_in_usd']), 'usd_c', 'data.' . $i . '.attributes.reserve_in_usd'),
                    'e_chg' => $L->add($tc, 'Trending pool 24h change (' . $p['attributes']['name'] . ')', num(dig($p, 'attributes.price_change_percentage.h24')), 'pct', 'data.' . $i . '.attributes.price_change_percentage.h24'),
                ];
                $mints[] = $m;
            }
            if ($mints) {
                $s = $ctx->begin('chain', 'Reading the trending tokens\' mint accounts on Solana');
                $acc = $ctx->sol->rpc('getMultipleAccounts', [$mints, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint accounts of trending tokens', 120);
                $risky = 0;
                foreach ($data['trending'] as $k => $t) {
                    $idx = array_search($t['mint'], $mints, true);
                    $mi = $acc['ok'] ? Solana::analyzeMint(dig($acc, 'result.value.' . $idx)) : null;
                    if ($mi && $mi['is_mint']) {
                        $live = [];
                        if ($mi['mint_authority']) {
                            $live[] = 'mint';
                        }
                        if ($mi['freeze_authority']) {
                            $live[] = 'freeze';
                        }
                        $data['trending'][$k]['live'] = $live;
                        $data['trending'][$k]['e_auth'] = $L->add($acc['call'], $t['symbol'] . ' authorities', $live ? implode(' and ', $live) . ' active' : 'revoked', 'text', 'value.' . $idx . '.data.parsed.info', ['display' => $live ? ucfirst(implode(' and ', $live)) . ' authority active' : 'Mint and freeze revoked']);
                        $risky += $live ? 1 : 0;
                    }
                }
                $f['trend_n'] = $L->derive('Trending tokens screened', count($data['trending']), 'count', 'Base tokens of the top trending Solana pools', [], ['call' => $tc, 'path' => 'data[0..5]']);
                $f['trend_risky'] = $L->derive('Trending tokens with a live authority', $risky, 'count', 'Screened tokens whose mint or freeze authority is still active on Solana', [], ['call' => $acc['call'], 'path' => 'value[*].data.parsed.info']);
                $ctx->end($s, $acc['ok'] ? 'ok' : 'warn', $risky . ' of ' . count($data['trending']) . ' still have a live authority');
            }
        }

        // Solana-related insights.
        if ($r['insights']['ok']) {
            $ic = $r['insights']['call'];
            foreach ((array) $r['insights']['json'] as $i => $in) {
                $rel = isset($in['related_coin_ids']) ? (array) $in['related_coin_ids'] : [];
                $hit = false;
                foreach ($rel as $id) {
                    if (isset($ids[$id]) || $id === 'solana' || $id === 'wrapped-solana') {
                        $hit = true;
                    }
                }
                if ($hit && count($data['news']) < 3) {
                    $data['news'][] = ['title' => $in['title'], 'description' => $in['description'], 'posted_at' => strtotime((string) $in['posted_at']), 'e' => $L->add($ic, 'CoinGecko insight', $in['title'], 'text', $i . '.title', ['display' => $in['title']])];
                }
            }
        }
        return ['ok' => true, 'subject' => ['name' => 'Solana market brief', 'symbol' => 'BRIEF', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $B, Ledger $L): array
    {
        $f = $B['f'];
        $d = $B['data'];
        $has = function ($k) use ($L, $f) {
            return isset($f[$k]) && $L->has($f[$k]);
        };
        $p = [];
        if ($has('sol')) {
            $p[] = 'SOL trades at ' . $L->t($f['sol']) . ' (' . $L->t($f['sol24']) . ' in 24h)' . ($has('global24') ? ' while the whole crypto market moved ' . $L->t($f['global24']) : '') . '.';
        }
        if ($has('up')) {
            $p[] = $L->t($f['up']) . ' of ' . $L->t($f['universe']) . ' large Solana coins are up on the day.';
        }
        if ($has('trend_risky')) {
            $p[] = $L->t($f['trend_risky']) . ' of the ' . $L->t($f['trend_n']) . ' trending tokens still have a live mint or freeze authority.';
        }
        $sections = [];
        $mv = [];
        if ($d['gainers']) {
            $mv[] = '- Up most: ' . implode(', ', array_map(function ($x) use ($L) {
                return Token::stripNums($x['symbol']) . ' ' . $L->t($x['e']);
            }, $d['gainers'])) . '.';
        }
        if ($d['losers']) {
            $mv[] = '- Down most: ' . implode(', ', array_map(function ($x) use ($L) {
                return Token::stripNums($x['symbol']) . ' ' . $L->t($x['e']);
            }, $d['losers'])) . '.';
        }
        foreach ($d['sectors'] as $sx) {
            $mv[] = '- ' . $sx['name'] . ' sector: ' . $L->t($sx['e']) . ', now ' . $L->t($sx['e_mcap']) . '.';
        }
        if ($mv) {
            $sections[] = ['title' => 'Movers among large Solana coins', 'md' => implode("\n", $mv)];
        }
        $tr = [];
        foreach ($d['trending'] as $t) {
            $tr[] = '- **' . Token::stripNums((string) $t['symbol']) . '** (' . Token::stripNums((string) $t['name']) . '): ' . $L->t($t['e_chg']) . ' in 24h with ' . $L->t($t['e_liq']) . ' of liquidity. ' . (isset($t['e_auth']) ? $L->t($t['e_auth']) . '.' : 'Mint not read.');
        }
        if ($tr) {
            $sections[] = ['title' => 'Trending Solana pools, screened', 'md' => implode("\n", $tr) . "\n- Trending is not safe. Run a full report before trading any of them."];
        }
        $nw = [];
        foreach ($d['news'] as $n) {
            $nw[] = '- ' . gmdate('M j', $n['posted_at']) . ': "' . Token::stripNums($n['title']) . '" [' . $n['e'] . ']';
        }
        if ($nw) {
            $sections[] = ['title' => 'Solana news from CoinGecko Insights', 'md' => implode("\n", $nw)];
        }
        return ['summary' => implode(' ', $p), 'sections' => $sections];
    }
}
