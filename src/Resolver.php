<?php
namespace Proofhound;

// Turns what a person typed (ticker, name, mint, wallet, pool, or a pasted
// explorer/DEX link) into one target. When a ticker is ambiguous it returns
// options instead of guessing.
class Resolver
{
    const STOP = ['is', 'the', 'a', 'an', 'of', 'on', 'for', 'to', 'and', 'or', 'about', 'check', 'checking', 'analyze', 'analyse',
        'investigate', 'research', 'dd', 'due', 'diligence', 'token', 'tokens', 'coin', 'coins', 'safe', 'safety', 'risk', 'risky',
        'rug', 'rugpull', 'scam', 'why', 'did', 'does', 'do', 'what', 'whats', "what's", 'how', 'move', 'moved', 'moving', 'pump',
        'pumped', 'pumping', 'dump', 'dumped', 'dumping', 'today', 'now', 'price', 'up', 'down', 'go', 'went', 'should', 'i', 'buy',
        'sell', 'it', 'this', 'that', 'with', 'in', 'at', 'my', 'me', 'tell', 'report', 'memo', 'vs', 'versus', 'compare', 'between',
        'against', 'scan', 'wallet', 'please', 'can', 'you', 'give', 'run', 'look', 'into', 'worth', 'legit', 'real', 'happening',
        'happened', 'going', 'on', 'solana', 'sol\'s', 'spl', 'crash', 'crashed', 'rally', 'rallied', 'spike', 'spiked', 'drop',
        'dropped', 'surge', 'surged', 'moon', 'mooning', 'tank', 'tanked', 'is it', 'hour', 'hours', 'day', 'week', 'last', 'past',
        'yesterday', 'so', 'much', 'big', 'hard', 'fast', 'again', 'still', 'any', 'good', 'bad', 'holders', 'holder', 'liquidity',
        'analysis', 'quick', 'full', 'deep', 'dive', 'news', 'chart', 'contract', 'address', 'mint', 'ca', 'pls', 'pool',
        'backtest', 'back-test', 'trader', 'trading', 'agent', 'rules', 'post-mortem', 'postmortem', 'mortem', 'replay', 'strategy',
        'machine', 'time', 'would', 'have', 'done', 'exit', 'guard', 'happen', 'heating'];

    public static function extractAddress(string $q)
    {
        if (preg_match_all('/[1-9A-HJ-NP-Za-km-z]{32,44}/', $q, $m)) {
            foreach ($m[0] as $cand) {
                if (is_sol_address($cand)) {
                    return $cand;
                }
            }
        }
        return null;
    }

    // Candidate ticker/name terms in priority order.
    public static function terms(string $q): array
    {
        $q = preg_replace('#https?://\S+#', ' ', $q);
        $out = [];
        if (preg_match_all('/\$([A-Za-z][A-Za-z0-9]{0,14})/', $q, $m)) {
            foreach ($m[1] as $t) {
                $out[] = $t;
            }
        }
        $words = preg_split('/[^A-Za-z0-9\.\-]+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        $caps = [];
        $rest = [];
        foreach ($words as $w) {
            $w = trim($w, '.-');
            if ($w === '' || in_array(strtolower($w), self::STOP, true) || preg_match('/^\d+[hdmw]?$/i', $w)) {
                continue;
            }
            if (preg_match('/^[A-Z0-9]{2,12}$/', $w) && preg_match('/[A-Z]/', $w)) {
                $caps[] = $w;
            } else {
                $rest[] = $w;
            }
        }
        foreach (array_merge($caps, $rest) as $w) {
            if (!in_array($w, $out, true)) {
                $out[] = $w;
            }
        }
        return array_slice($out, 0, 4);
    }

    // Returns ['type' => token|wallet|choose|none, ...]
    public static function resolve(string $query, Ctx $ctx): array
    {
        $addr = self::extractAddress($query);
        if ($addr) {
            return self::resolveAddress($addr, $ctx);
        }
        $terms = self::terms($query);
        if (!$terms) {
            return ['type' => 'none', 'note' => 'No token name, ticker or address found in the request.'];
        }
        return self::resolveTerm($terms[0], $ctx);
    }

    public static function resolveAddress(string $addr, Ctx $ctx): array
    {
        if ($addr === Solana::WSOL) {
            return ['type' => 'token', 'mint' => $addr, 'note' => 'Wrapped SOL mint.'];
        }
        $r = $ctx->sol->rpc('getAccountInfo', [$addr, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Identify the address on Solana', 120);
        if (!$r['ok']) {
            // RPC unavailable: let CoinGecko decide.
            return ['type' => 'token', 'mint' => $addr, 'note' => 'Solana RPC did not answer; treating the address as a token mint.'];
        }
        $val = dig($r, 'result.value');
        if ($val === null) {
            return ['type' => 'wallet', 'address' => $addr, 'note' => 'The address has no account data on Solana, so it is treated as a wallet.'];
        }
        $owner = isset($val['owner']) ? $val['owner'] : '';
        $ptype = dig($val, 'data.parsed.type');
        if (in_array($owner, [Solana::TOKEN, Solana::TOKEN_2022], true)) {
            if ($ptype === 'mint') {
                return ['type' => 'token', 'mint' => $addr];
            }
            if ($ptype === 'account') {
                $mint = dig($val, 'data.parsed.info.mint');
                if ($mint) {
                    return ['type' => 'token', 'mint' => $mint, 'note' => 'That address is a token account. Proofhound used its mint instead.'];
                }
            }
        }
        if ($owner === Solana::SYSTEM) {
            return ['type' => 'wallet', 'address' => $addr];
        }
        // Possibly a pool address: ask CoinGecko for its base token.
        $pool = $ctx->cg->get(['path' => '/onchain/networks/solana/pools/' . $addr, 'ttl' => 300, 'label' => 'Look up the address as a pool', 'docs' => 'pool-address']);
        if ($pool['ok']) {
            $base = dig($pool['json'], 'data.relationships.base_token.data.id');
            if ($base && strpos($base, 'solana_') === 0) {
                return ['type' => 'token', 'mint' => substr($base, 7), 'note' => 'That address is a liquidity pool. Proofhound used its base token.'];
            }
        }
        return ['type' => 'none', 'note' => 'That address is a program-owned account, not a token mint or a wallet.'];
    }

    public static function resolveTerm(string $term, Ctx $ctx): array
    {
        $lt = strtolower($term);
        if (in_array($lt, ['sol', 'wsol', 'wrapped sol'], true)) {
            return ['type' => 'token', 'mint' => Solana::WSOL, 'note' => 'SOL is analyzed through its wrapped mint.'];
        }
        $r = $ctx->cg->batch([
            'search' => CoinGecko::sSearch($term),
            'pools' => CoinGecko::sSearchPools($term),
        ]);
        $topCoin = null;
        if ($r['search']['ok']) {
            $coins = dig($r['search']['json'], 'coins', []);
            foreach ($coins as $c) {
                if (strtolower($c['symbol']) === $lt || strtolower($c['name']) === $lt || strtolower($c['id']) === $lt) {
                    if ($topCoin === null || (isset($c['market_cap_rank']) && $c['market_cap_rank'] !== null
                        && ($topCoin['market_cap_rank'] === null || $c['market_cap_rank'] < $topCoin['market_cap_rank']))) {
                        $topCoin = $c;
                    }
                }
            }
        }
        $tokens = [];
        if ($r['pools']['ok']) {
            $meta = [];
            foreach (dig($r['pools']['json'], 'included', []) as $inc) {
                if (isset($inc['type']) && $inc['type'] === 'token') {
                    $meta[$inc['id']] = $inc['attributes'];
                }
            }
            foreach (dig($r['pools']['json'], 'data', []) as $p) {
                $liq = (float) num(dig($p, 'attributes.reserve_in_usd'));
                foreach (['base_token', 'quote_token'] as $side) {
                    $tid = dig($p, 'relationships.' . $side . '.data.id');
                    if (!$tid || strpos($tid, 'solana_') !== 0) {
                        continue;
                    }
                    $m = isset($meta[$tid]) ? $meta[$tid] : [];
                    $sym = isset($m['symbol']) ? $m['symbol'] : '';
                    $name = isset($m['name']) ? $m['name'] : '';
                    $cid = isset($m['coingecko_coin_id']) ? $m['coingecko_coin_id'] : null;
                    $match = strtolower($sym) === $lt || strtolower($name) === $lt || ($topCoin && $cid === $topCoin['id']);
                    if (!$match) {
                        continue;
                    }
                    $mint = substr($tid, 7);
                    if (!isset($tokens[$mint])) {
                        $tokens[$mint] = ['mint' => $mint, 'symbol' => $sym, 'name' => $name, 'coin_id' => $cid, 'image' => isset($m['image_url']) ? $m['image_url'] : null, 'liq' => 0.0];
                    }
                    $tokens[$mint]['liq'] += $liq;
                }
            }
        }
        if (!$tokens) {
            if ($topCoin) {
                return ['type' => 'none', 'note' => $topCoin['name'] . ' is listed on CoinGecko but has no Solana DEX pool, so there is no Solana mint to investigate.'];
            }
            return ['type' => 'none', 'note' => 'No Solana token matches "' . $term . '". Try the mint address.'];
        }
        // Score: a CoinGecko-listed match to the best-ranked coin wins outright; otherwise liquidity.
        foreach ($tokens as $mint => $t) {
            $tokens[$mint]['score'] = $t['liq'] + (($topCoin && $t['coin_id'] === $topCoin['id']) ? 1e15 : 0) + ($t['coin_id'] ? 1e9 : 0);
        }
        uasort($tokens, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        $list = array_values($tokens);
        $best = $list[0];
        $second = isset($list[1]) ? $list[1] : null;
        $clear = $second === null || $best['score'] >= 1e15 || ($best['coin_id'] && !$second['coin_id']) || $best['liq'] >= 20 * max(1.0, $second['liq']);
        if ($clear) {
            return ['type' => 'token', 'mint' => $best['mint'], 'symbol' => $best['symbol'], 'name' => $best['name']];
        }
        $opts = [];
        foreach (array_slice($list, 0, 5) as $t) {
            $opts[] = ['mint' => $t['mint'], 'symbol' => $t['symbol'], 'name' => $t['name'], 'liq' => $t['liq'], 'listed' => (bool) $t['coin_id'], 'image' => $t['image']];
        }
        return ['type' => 'choose', 'term' => $term, 'options' => $opts, 'note' => 'Several Solana tokens use the ticker ' . strtoupper($term) . '. Pick the one you mean.'];
    }
}
