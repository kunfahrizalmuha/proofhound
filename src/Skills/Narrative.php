<?php
namespace Proofhound\Skills;

use Proofhound\CoinGecko;
use Proofhound\Ctx;
use Proofhound\Db;
use Proofhound\Format;
use Proofhound\Ledger;
use Proofhound\Solana;

// Narrative radar: which themes are heating up on Solana DEXs. Ranks
// GeckoTerminal categories (via the CoinGecko API) by their 24h volume change,
// adds CoinGecko's coin categories for the wider market, then screens the top
// Solana pools of the hottest narratives on Solana. The leaders feed the trader.
class Narrative
{
    public static function collect(Ctx $ctx): array
    {
        $L = $ctx->L;
        $f = [];
        $s = $ctx->begin('fetch', 'Ranking onchain categories and CoinGecko sectors');
        $r = $ctx->cg->batch([
            'onchain' => ['path' => '/onchain/categories', 'params' => ['sort' => 'h24_volume_usd_desc', 'page' => 1], 'ttl' => 600, 'label' => 'Onchain categories (GeckoTerminal)', 'docs' => 'categories-list'],
            'sectors' => CoinGecko::sCategories(),
        ]);
        if (!$r['onchain']['ok']) {
            $ctx->end($s, 'error', 'No categories');
            return ['ok' => false, 'error' => 'CoinGecko did not return onchain categories: ' . $r['onchain']['error']];
        }
        $oc = $r['onchain']['call'];
        $cats = [];
        foreach ((array) dig($r['onchain']['json'], 'data', []) as $i => $c) {
            $a = $c['attributes'];
            $res = (float) num($a['reserve_in_usd']);
            $vol = (float) num($a['h24_volume_usd']);
            $chg = num(dig($a, 'volume_change_percentage.h24'));
            if ($res < 1000000 || $vol < 250000 || $chg === null) {
                continue;
            }
            $cats[] = ['i' => $i, 'id' => $c['id'], 'name' => $a['name'], 'res' => $res, 'vol' => $vol, 'chg' => (float) $chg, 'chg6' => num(dig($a, 'volume_change_percentage.h6'))];
        }
        $ctx->end($s, 'ok', count($cats) . ' categories with real liquidity');
        usort($cats, function ($a, $b) {
            return $b['chg'] <=> $a['chg'];
        });
        $hot = array_slice($cats, 0, 5);
        $cold = array_slice(array_reverse($cats), 0, 3);
        foreach (array_merge($hot, $cold) as $k => $c) {
            $p = 'data.' . $c['i'] . '.attributes';
            $e = [
                'chg' => $L->add($oc, $c['name'] . ': 24h volume change', $c['chg'], 'pct', $p . '.volume_change_percentage.h24'),
                'vol' => $L->add($oc, $c['name'] . ': 24h volume', $c['vol'], 'usd_c', $p . '.h24_volume_usd'),
                'res' => $L->add($oc, $c['name'] . ': liquidity', $c['res'], 'usd_c', $p . '.reserve_in_usd'),
            ];
            if ($k < count($hot)) {
                $hot[$k]['e'] = $e;
            } else {
                $cold[$k - count($hot)]['e'] = $e;
            }
        }
        $f['cats'] = $L->derive('Categories ranked', count($cats), 'count', 'Onchain categories with at least 1M USD of liquidity and 250K USD of 24h volume', [], ['call' => $oc, 'path' => 'data[*]']);

        // Wider market: CoinGecko sectors with the biggest 24h market-cap moves.
        $sectors = [];
        if ($r['sectors']['ok']) {
            $sc = $r['sectors']['call'];
            foreach ((array) $r['sectors']['json'] as $i => $c) {
                if ((float) num($c['market_cap']) >= 200000000 && num($c['market_cap_change_24h']) !== null) {
                    $sectors[] = ['i' => $i, 'name' => $c['name'], 'chg' => (float) $c['market_cap_change_24h'], 'mcap' => (float) $c['market_cap']];
                }
            }
            usort($sectors, function ($a, $b) {
                return $b['chg'] <=> $a['chg'];
            });
            $sectors = array_merge(array_slice($sectors, 0, 3), array_slice(array_reverse($sectors), 0, 2));
            foreach ($sectors as $k => $c) {
                $sectors[$k]['e'] = $L->add($sc, $c['name'] . ': 24h market cap change', $c['chg'], 'pct', $c['i'] . '.market_cap_change_24h');
            }
        }

        // The top Solana pools of the three hottest narratives.
        $s = $ctx->begin('fetch', 'Pulling the top Solana pools of the hottest narratives');
        $specs = [];
        foreach (array_slice($hot, 0, 3) as $k => $c) {
            $specs['p' . $k] = ['path' => '/onchain/categories/' . rawurlencode($c['id']) . '/pools', 'params' => ['network' => 'solana', 'sort' => 'h24_volume_usd_desc', 'page' => 1, 'include' => 'base_token'], 'ttl' => 300, 'label' => 'Solana pools in ' . $c['name'], 'docs' => 'pools-category'];
        }
        $pr = $specs ? $ctx->cg->batch($specs) : [];
        $leaders = [];
        foreach (array_slice($hot, 0, 3) as $k => $c) {
            $x = isset($pr['p' . $k]) ? $pr['p' . $k] : null;
            if (!$x || !$x['ok']) {
                continue;
            }
            $meta = [];
            foreach ((array) dig($x['json'], 'included', []) as $inc) {
                $meta[$inc['id']] = $inc['attributes'];
            }
            $n = 0;
            foreach ((array) dig($x['json'], 'data', []) as $i => $p) {
                $bid = (string) dig($p, 'relationships.base_token.data.id');
                if (strpos($bid, 'solana_') !== 0) {
                    continue;
                }
                $mint = substr($bid, 7);
                if (in_array($mint, [Solana::WSOL, Solana::USDC, Solana::USDT], true) || isset($leaders[$mint])) {
                    continue;
                }
                $a = $p['attributes'];
                $liq = (float) num($a['reserve_in_usd']);
                if ($liq < 50000) {
                    continue;
                }
                $m = isset($meta[$bid]) ? $meta[$bid] : [];
                $leaders[$mint] = [
                    'mint' => $mint, 'cat' => $c['name'], 'symbol' => isset($m['symbol']) ? $m['symbol'] : explode(' / ', $a['name'])[0], 'name' => isset($m['name']) ? $m['name'] : '',
                    'image' => isset($m['image_url']) && strpos((string) $m['image_url'], 'missing') === false ? $m['image_url'] : null,
                    'e_liq' => $L->add($x['call'], Token::stripNums((string) (isset($m['symbol']) ? $m['symbol'] : $mint)) . ' pool liquidity', $liq, 'usd_c', 'data.' . $i . '.attributes.reserve_in_usd'),
                    'e_chg' => $L->add($x['call'], Token::stripNums((string) (isset($m['symbol']) ? $m['symbol'] : $mint)) . ' 24h change', num(dig($a, 'price_change_percentage.h24')), 'pct', 'data.' . $i . '.attributes.price_change_percentage.h24'),
                    'e_vol' => $L->add($x['call'], Token::stripNums((string) (isset($m['symbol']) ? $m['symbol'] : $mint)) . ' 24h volume', num(isset($a['h24_volume_usd']) ? $a['h24_volume_usd'] : dig($a, 'volume_usd.h24')), 'usd_c', 'data.' . $i . '.attributes.h24_volume_usd'),
                ];
                if (++$n >= 3) {
                    break;
                }
            }
        }
        $ctx->end($s, 'ok', count($leaders) . ' leading tokens found');
        // Screen the leaders' mints on Solana in one call.
        if ($leaders) {
            $s = $ctx->begin('chain', 'Reading the leaders\' mint accounts on Solana');
            $mints = array_keys($leaders);
            $acc = $ctx->sol->rpc('getMultipleAccounts', [$mints, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint accounts of narrative leaders', 120);
            foreach ($mints as $i => $m) {
                $mi = $acc['ok'] ? Solana::analyzeMint(dig($acc, 'result.value.' . $i)) : null;
                if ($mi && $mi['is_mint']) {
                    $live = array_filter(['mint' => $mi['mint_authority'], 'freeze' => $mi['freeze_authority']]);
                    $leaders[$m]['live'] = array_keys($live);
                }
            }
            $ctx->end($s, $acc['ok'] ? 'ok' : 'warn', $acc['ok'] ? count($mints) . ' mints read' : 'RPC error');
            $clean = [];
            foreach ($leaders as $m => $x) {
                if (isset($x['live']) && !$x['live']) {
                    $clean[] = $m;
                }
            }
            Db::kvSet('narrative_leaders', json_enc(array_slice($clean, 0, 9)));
        }
        $rowsH = [];
        foreach ($hot as $c) {
            $rowsH[] = [$c['name'], ['chg' => $c['chg'], 'e' => $c['e']['chg']], ['e' => $c['e']['vol']], ['e' => $c['e']['res']]];
        }
        $rowsL = [];
        foreach ($leaders as $x) {
            $rowsL[] = [['tok' => ['symbol' => $x['symbol'], 'name' => $x['cat'], 'image' => $x['image']]], ['chg' => $L->v($x['e_chg']), 'e' => $x['e_chg']], ['e' => $x['e_liq']], isset($x['live']) ? ($x['live'] ? ['badge' => 'fail', 't' => ucfirst(implode(' and ', $x['live'])) . ' live'] : ['badge' => 'pass', 't' => 'Revoked']) : 'Not read', ['run' => $x['mint']]];
        }
        $data = [
            'hot' => $hot, 'cold' => $cold, 'sectors' => $sectors, 'leaders' => array_values($leaders),
            'tables' => [
                ['title' => 'Heating up on DEXs', 'sub' => 'Onchain categories ranked by the change in their 24h volume.', 'call' => $oc, 'cols' => ['Narrative', ['t' => 'Volume change', 'num' => true], ['t' => '24h volume', 'num' => true], ['t' => 'Liquidity', 'num' => true, 'hide' => true]], 'rows' => $rowsH],
                ['title' => 'Leading Solana tokens in the hottest narratives', 'sub' => 'The busiest Solana pools of the top three narratives, with mint and freeze authority read on Solana.', 'cols' => ['Token', ['t' => '24h', 'num' => true], ['t' => 'Liquidity', 'num' => true], 'Authorities', ['t' => 'Action']], 'rows' => $rowsL],
            ],
        ];
        return ['ok' => true, 'subject' => ['name' => 'Solana narratives', 'symbol' => 'RADAR', 'image' => null, 'mint' => null], 'f' => $f, 'data' => $data, 'checks' => [], 'risk' => null];
    }

    public static function memo(array $T, Ledger $L): array
    {
        $d = $T['data'];
        $f = $T['f'];
        $hot = [];
        foreach (array_slice($d['hot'], 0, 3) as $c) {
            $hot[] = $c['name'] . ' (' . $L->t($c['e']['chg']) . ' to ' . $L->t($c['e']['vol']) . ')';
        }
        $cold = [];
        foreach ($d['cold'] as $c) {
            $cold[] = $c['name'] . ' (' . $L->t($c['e']['chg']) . ')';
        }
        $sum = 'Across ' . $L->t($f['cats']) . ' onchain categories with real liquidity, the narratives heating up fastest by 24h volume are ' . Token::listJoin($hot) . '.' . ($cold ? ' Cooling the most: ' . Token::listJoin($cold) . '.' : '');
        $sections = [];
        if ($d['sectors']) {
            $lines = [];
            foreach ($d['sectors'] as $c) {
                $lines[] = '- ' . $c['name'] . ': market cap ' . $L->t($c['e']) . ' in 24h.';
            }
            $sections[] = ['title' => 'Wider market, CoinGecko sectors', 'md' => implode("\n", $lines)];
        }
        if ($d['leaders']) {
            $lines = [];
            $symCount = array_count_values(array_map(function ($x) {
                return strtoupper((string) $x['symbol']);
            }, $d['leaders']));
            foreach ($d['leaders'] as $x) {
                $lines[] = '- **' . Token::stripNums((string) $x['symbol']) . '**' . ($symCount[strtoupper((string) $x['symbol'])] > 1 ? ' (' . short_addr($x['mint']) . ')' : '') . ' in ' . $x['cat'] . ': ' . $L->t($x['e_chg']) . ' in 24h on ' . $L->t($x['e_vol']) . ' of volume, ' . $L->t($x['e_liq']) . ' of liquidity' . (isset($x['live']) ? ($x['live'] ? '; ' . implode(' and ', $x['live']) . ' authority still live.' : '; authorities revoked.') : '.');
            }
            $lines[] = '- Leaders with revoked authorities become candidates for the rule robot. A hot narrative is not a buy signal by itself.';
            $sections[] = ['title' => 'Leaders on Solana', 'md' => implode("\n", $lines)];
        }
        return ['summary' => $sum, 'sections' => $sections];
    }
}
