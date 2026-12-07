<?php
namespace Proofhound;

// Suggestions while someone types a token: listed coins from CoinGecko search that live on
// Solana, plus Solana tokens found in CoinGecko's onchain pool search (listed or not), ranked
// with an exact ticker first, then CoinGecko rank, then pool liquidity. A pasted address is
// looked up as a token, and offered as a wallet scan when it is not one.
// GET /api/suggest?q=ju&for=token|coin&fast=1 (fast: CoinGecko search only, for the first paint)
final class Suggest
{
    const MAX = 8;

    public static function handle(): void
    {
        $q = trim(mb_substr((string) (isset($_GET['q']) ? $_GET['q'] : ''), 0, 60));
        $for = isset($_GET['for']) && $_GET['for'] === 'coin' ? 'coin' : 'token';
        header('Cache-Control: no-store');
        if ($q === '') {
            Web::json(['ok' => true, 'q' => $q, 'items' => []]);
            return;
        }
        if (!Db::allow('suggest', 60, 60)) {
            Web::json(['ok' => false, 'error' => 'Too many searches from your network. Wait a moment.'], 429);
            return;
        }
        $fast = !empty($_GET['fast']);
        Web::json(['ok' => true, 'q' => $q, 'fast' => $fast, 'items' => self::items($q, $for, $fast)]);
    }

    public static function items(string $q, string $for = 'token', bool $fast = false): array
    {
        $cg = new CoinGecko(null);
        if (is_sol_address($q)) {
            $t = $cg->get(CoinGecko::sToken($q));
            $a = $t['ok'] ? dig($t['json'], 'data.attributes', []) : [];
            if ($a && !empty($a['symbol'])) {
                return [self::row($q, (string) $a['symbol'], (string) (isset($a['name']) ? $a['name'] : ''), isset($a['image_url']) ? $a['image_url'] : null, isset($a['coingecko_coin_id']) ? $a['coingecko_coin_id'] : null, null, num(isset($a['total_reserve_in_usd']) ? $a['total_reserve_in_usd'] : null))];
            }
            return [['kind' => 'wallet', 'address' => $q, 'symbol' => short_addr($q), 'name' => 'Scan this wallet', 'image' => null, 'listed' => false, 'rank' => null, 'liq' => null, 'arg' => $q]];
        }
        $term = ltrim($q, '$');
        $lt = strtolower($term);
        // Pool search answers slowly at times: it is skipped for the first paint and for a single letter, and capped.
        $specs = ['search' => CoinGecko::sSearch($term)];
        if (!$fast && mb_strlen($term) >= 2) {
            $specs['pools'] = CoinGecko::sSearchPools($term) + ['timeout' => 8];
        }
        $r = $cg->batch($specs);
        if (!isset($r['pools'])) {
            $r['pools'] = ['ok' => false];
        }
        $out = [];

        // Listed coins: CoinGecko's own search, kept when the coin has a Solana mint (or any coin, for coin agents).
        foreach (array_slice((array) ($r['search']['ok'] ? dig($r['search']['json'], 'coins', []) : []), 0, 25) as $c) {
            $id = (string) $c['id'];
            $mint = $id === 'solana' ? Solana::WSOL : CoinIndex::mint($id);
            if (!$mint && $for !== 'coin') {
                continue;
            }
            $key = $mint ?: 'cg:' . $id;
            $out[$key] = self::row($mint, (string) $c['symbol'], (string) $c['name'], isset($c['large']) ? $c['large'] : (isset($c['thumb']) ? $c['thumb'] : null), $id, isset($c['market_cap_rank']) ? $c['market_cap_rank'] : null, null);
        }

        // Solana tokens in pools whose ticker or name matches what was typed, with their pool money summed.
        if ($r['pools']['ok']) {
            $meta = [];
            foreach ((array) dig($r['pools']['json'], 'included', []) as $inc) {
                if (isset($inc['type']) && $inc['type'] === 'token') {
                    $meta[$inc['id']] = $inc['attributes'];
                }
            }
            foreach ((array) dig($r['pools']['json'], 'data', []) as $p) {
                $liq = (float) num(dig($p, 'attributes.reserve_in_usd'));
                foreach (['base_token', 'quote_token'] as $side) {
                    $tid = (string) dig($p, 'relationships.' . $side . '.data.id');
                    if (strpos($tid, 'solana_') !== 0 || !isset($meta[$tid])) {
                        continue;
                    }
                    $m = $meta[$tid];
                    $sym = (string) (isset($m['symbol']) ? $m['symbol'] : '');
                    $name = (string) (isset($m['name']) ? $m['name'] : '');
                    if (strpos(strtolower($sym), $lt) !== 0 && strpos(strtolower($name), $lt) !== 0) {
                        continue;
                    }
                    $mint = substr($tid, 7);
                    if (!isset($out[$mint])) {
                        $cid = isset($m['coingecko_coin_id']) ? $m['coingecko_coin_id'] : null;
                        $out[$mint] = self::row($mint, $sym, $name, isset($m['image_url']) ? $m['image_url'] : null, $cid, null, 0.0);
                    }
                    $out[$mint]['liq'] = (float) $out[$mint]['liq'] + $liq;
                }
            }
        }

        // Relevance first: the exact ticker, a ticker that starts with what was typed, a name or a word
        // of the name that does, then the rest. Within a tier: listed coins by CoinGecko rank, then pool money.
        $tier = function ($t) use ($lt) {
            $sym = strtolower($t['symbol']);
            if ($sym === $lt) {
                return 0;
            }
            if (strpos($sym, $lt) === 0) {
                return 1;
            }
            return preg_match('/(^|[\s\-_.])' . preg_quote($lt, '/') . '/u', strtolower($t['name'])) ? 2 : 3;
        };
        $items = array_values($out);
        usort($items, function ($a, $b) use ($tier) {
            // A token CoinGecko does not list sorts one tier lower, so a listed coin comes before its copies.
            $ta = $tier($a) + ($a['listed'] ? 0 : 1);
            $tb = $tier($b) + ($b['listed'] ? 0 : 1);
            if ($ta !== $tb) {
                return $ta <=> $tb;
            }
            if ($a['listed'] !== $b['listed']) {
                return $a['listed'] ? -1 : 1;
            }
            $ra = $a['rank'] !== null ? (int) $a['rank'] : PHP_INT_MAX;
            $rb = $b['rank'] !== null ? (int) $b['rank'] : PHP_INT_MAX;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return (float) $b['liq'] <=> (float) $a['liq'];
        });
        // Unlisted copies of the same ticker add noise: keep the two with the most pool money.
        $seen = [];
        $keep = [];
        foreach ($items as $t) {
            if (!$t['listed']) {
                $k = strtolower($t['symbol']);
                $seen[$k] = isset($seen[$k]) ? $seen[$k] + 1 : 1;
                if ($seen[$k] > 2) {
                    continue;
                }
            }
            $keep[] = $t;
        }
        return array_slice($keep, 0, self::MAX);
    }

    private static function row($mint, string $symbol, string $name, $image, $coinId, $rank, $liq): array
    {
        $img = is_string($image) && strpos($image, 'https://') === 0 && strpos($image, 'missing') === false ? $image : null;
        return [
            'kind' => 'token',
            'mint' => $mint ?: null,
            'coin_id' => $coinId ?: null,
            'symbol' => mb_strtoupper(trim($symbol)),
            'name' => $name,
            'image' => $img,
            'listed' => (bool) $coinId,
            'rank' => $rank !== null ? (int) $rank : null,
            'liq' => $liq !== null ? (float) $liq : null,
            'arg' => $mint ?: (string) $coinId,
        ];
    }
}
