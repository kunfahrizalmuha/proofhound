<?php
namespace Proofhound;

// CoinGecko API client (Pro or Demo plan). Endpoint helpers return request
// specs so a skill can batch several of them into one concurrent round.
class CoinGecko
{
    const NET = 'solana';

    private $ledger;

    public function __construct($ledger = null)
    {
        $this->ledger = $ledger;
    }

    public static function plan(): string
    {
        return env('CG_API_PLAN', 'pro') === 'demo' ? 'demo' : 'pro';
    }

    public static function base(): string
    {
        $default = self::plan() === 'demo' ? 'https://api.coingecko.com/api/v3' : 'https://pro-api.coingecko.com/api/v3';
        return rtrim(env('CG_API_BASE', $default), '/');
    }

    public static function configured(): bool
    {
        return (bool) env('CG_API_KEY');
    }

    private static function headers(): array
    {
        $h = ['Accept: application/json'];
        $key = env('CG_API_KEY');
        if ($key) {
            $h[] = (self::plan() === 'demo' ? 'x-cg-demo-api-key: ' : 'x-cg-pro-api-key: ') . $key;
        }
        return $h;
    }

    public static function url(string $path, array $params = []): string
    {
        $params = array_filter($params, function ($v) {
            return $v !== null && $v !== '';
        });
        ksort($params);
        $q = $params ? '?' . http_build_query($params) : '';
        return self::base() . $path . $q;
    }

    public static function docs($slug)
    {
        return $slug ? 'https://docs.coingecko.com/reference/' . $slug : null;
    }

    // $specs: key => spec (see helpers below). Returns key => result with
    // ok, status, json, call (ledger id), cached.
    public function batch(array $specs): array
    {
        $results = [];
        $pending = [];
        foreach ($specs as $k => $s) {
            $url = self::url($s['path'], isset($s['params']) ? $s['params'] : []);
            $hit = Cache::get('cg:' . $url);
            if ($hit) {
                $results[$k] = $this->finish($s, $url, $hit['status'], $hit['body'], 0, $hit['fetched_at'], true, null);
            } else {
                $pending[$k] = ['method' => 'GET', 'url' => $url, 'headers' => self::headers(), 'timeout' => isset($s['timeout']) ? $s['timeout'] : 20];
            }
        }
        if ($pending) {
            $resp = Http::multi($pending);
            $retry = [];
            foreach ($resp as $k => $r) {
                if ($r['status'] === 429 || $r['status'] === 0 || $r['status'] >= 500) {
                    $retry[$k] = $pending[$k];
                }
            }
            if ($retry) {
                usleep(700000);
                foreach (Http::multi($retry) as $k => $r) {
                    $resp[$k] = $r;
                }
            }
            foreach ($resp as $k => $r) {
                $s = $specs[$k];
                $url = $pending[$k]['url'];
                $ttl = isset($s['ttl']) ? (int) $s['ttl'] : 60;
                if ($r['status'] >= 200 && $r['status'] < 300) {
                    Cache::put('cg:' . $url, $r['status'], $r['body'], $ttl);
                } elseif ($r['status'] === 404) {
                    Cache::put('cg:' . $url, 404, $r['body'], min($ttl, 120));
                }
                $results[$k] = $this->finish($s, $url, $r['status'], $r['body'], $r['ms'], microtime(true), false, $r['error']);
            }
        }
        $ordered = [];
        foreach ($specs as $k => $s) {
            $ordered[$k] = $results[$k];
        }
        return $ordered;
    }

    public function get(array $spec): array
    {
        $r = $this->batch(['x' => $spec]);
        return $r['x'];
    }

    private function finish(array $s, string $url, int $status, string $body, int $ms, float $fetchedAt, bool $cached, $error): array
    {
        $json = json_decode($body, true);
        $ok = $status >= 200 && $status < 300 && is_array($json);
        $err = null;
        if (!$ok) {
            $err = $error ?: (is_array($json) ? (string) (dig($json, 'status.error_message') ?: dig($json, 'error') ?: ('HTTP ' . $status)) : ('HTTP ' . $status));
        }
        $call = null;
        if ($this->ledger && (!isset($s['record']) || $s['record'])) {
            $call = $this->ledger->addCall([
                'source' => 'coingecko',
                'label' => isset($s['label']) ? $s['label'] : $s['path'],
                'method' => 'GET',
                'endpoint' => $s['path'],
                'url' => $url,
                'docs' => self::docs(isset($s['docs']) ? $s['docs'] : null),
                'status' => $status,
                'ok' => $ok,
                'error' => $err,
                'ms' => $ms,
                'cached' => $cached,
                'fetched_at' => iso_time((int) $fetchedAt),
                'age' => $cached ? max(0, (int) (microtime(true) - $fetchedAt)) : 0,
            ], $ok ? $json : ['error' => $err]);
        }
        return ['ok' => $ok, 'status' => $status, 'json' => $ok ? $json : null, 'call' => $call, 'error' => $err, 'cached' => $cached];
    }

    // ---- Endpoint specs ----

    public static function sToken(string $mint): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint, 'params' => ['include' => 'top_pools'], 'ttl' => 60, 'label' => 'Token market data', 'docs' => 'token-data-contract-address'];
    }

    public static function sTokenInfo(string $mint): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/info', 'ttl' => 600, 'label' => 'Token info and security flags', 'docs' => 'token-info-contract-address'];
    }

    public static function sHolders(string $mint): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/top_holders', 'params' => ['holders' => 20], 'ttl' => 600, 'label' => 'Top token holders', 'docs' => 'top-token-holders-token-address'];
    }

    public static function sPools(string $mint): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/pools', 'params' => ['page' => 1, 'include' => 'dex'], 'ttl' => 120, 'label' => 'Liquidity pools for the token', 'docs' => 'top-pools-contract-address'];
    }

    public static function sOhlcv(string $mint, string $tf, int $agg, int $limit): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/ohlcv/' . $tf, 'params' => ['aggregate' => $agg, 'limit' => $limit, 'currency' => 'usd'], 'ttl' => $tf === 'day' ? 600 : 120, 'label' => 'Token OHLCV (' . $tf . ')', 'docs' => 'token-ohlcv-token-address'];
    }

    public static function sTrades(string $mint, int $minUsd = 0): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/trades', 'params' => ['trade_volume_in_usd_greater_than' => $minUsd ?: null], 'ttl' => 60, 'label' => 'Recent trades across pools', 'docs' => 'token-trades-contract-address'];
    }

    public static function sHoldersChart(string $mint, string $days = '30'): array
    {
        return ['path' => '/onchain/networks/solana/tokens/' . $mint . '/holders_chart', 'params' => ['days' => $days], 'ttl' => 1800, 'label' => 'Holder count history', 'docs' => 'token-holders-chart-token-address'];
    }

    public static function sOnchainPrice(array $mints): array
    {
        return ['path' => '/onchain/simple/networks/solana/token_price/' . implode(',', $mints), 'params' => ['include_market_cap' => 'true', 'include_24hr_vol' => 'true', 'include_total_reserve_in_usd' => 'true'], 'ttl' => 30, 'label' => 'Onchain token prices', 'docs' => 'onchain-simple-price'];
    }

    public static function sCoin(string $id): array
    {
        return ['path' => '/coins/' . rawurlencode($id), 'params' => ['localization' => 'false', 'tickers' => 'false', 'market_data' => 'true', 'community_data' => 'false', 'developer_data' => 'false', 'sparkline' => 'false'], 'ttl' => 300, 'label' => 'Coin data', 'docs' => 'coins-id'];
    }

    public static function sInsights($coinId = null, int $per = 5): array
    {
        return ['path' => '/insights', 'params' => ['coin_id' => $coinId, 'per_page' => $per], 'ttl' => 900, 'label' => 'CoinGecko coin insights', 'docs' => 'insights'];
    }

    public static function sSimplePrice(array $ids): array
    {
        return ['path' => '/simple/price', 'params' => ['ids' => implode(',', $ids), 'vs_currencies' => 'usd', 'include_24hr_change' => 'true', 'include_market_cap' => 'true', 'include_24hr_vol' => 'true'], 'ttl' => 60, 'label' => 'Simple price', 'docs' => 'simple-price'];
    }

    public static function sCategories(): array
    {
        return ['path' => '/coins/categories', 'params' => ['order' => 'market_cap_desc'], 'ttl' => 600, 'label' => 'Categories with market data', 'docs' => 'coins-categories'];
    }

    public static function sCategoriesList(): array
    {
        return ['path' => '/coins/categories/list', 'ttl' => 86400, 'label' => 'Category ID map', 'docs' => 'coins-categories-list', 'record' => false];
    }

    public static function sMarkets(string $category, int $per = 8): array
    {
        return ['path' => '/coins/markets', 'params' => ['vs_currency' => 'usd', 'category' => $category, 'order' => 'market_cap_desc', 'per_page' => $per, 'page' => 1, 'price_change_percentage' => '24h,7d'], 'ttl' => 300, 'label' => 'Category peers', 'docs' => 'coins-markets'];
    }

    public static function sSearch(string $q): array
    {
        return ['path' => '/search', 'params' => ['query' => $q], 'ttl' => 600, 'label' => 'Search coins', 'docs' => 'search-data'];
    }

    public static function sSearchPools(string $q): array
    {
        return ['path' => '/onchain/search/pools', 'params' => ['query' => $q, 'network' => 'solana', 'include' => 'base_token,quote_token'], 'ttl' => 300, 'label' => 'Search Solana pools', 'docs' => 'search-pools'];
    }

    public static function sTrendingPools(string $duration = '24h'): array
    {
        return ['path' => '/onchain/networks/solana/trending_pools', 'params' => ['include' => 'base_token,quote_token,dex', 'duration' => $duration, 'page' => 1], 'ttl' => 120, 'label' => 'Trending Solana pools', 'docs' => 'trending-pools-network'];
    }

    public static function sMegafilter(array $params): array
    {
        $params = array_merge(['networks' => 'solana', 'include' => 'base_token,quote_token,dex', 'page' => 1], $params);
        return ['path' => '/onchain/pools/megafilter', 'params' => $params, 'ttl' => 60, 'label' => 'Pools megafilter (new Solana pools)', 'docs' => 'pools-megafilter'];
    }

    public static function sNewPools(): array
    {
        return ['path' => '/onchain/networks/solana/new_pools', 'params' => ['include' => 'base_token,quote_token,dex', 'page' => 1], 'ttl' => 60, 'label' => 'New Solana pools', 'docs' => 'latest-pools-network'];
    }

    public static function sTokensMulti(array $mints): array
    {
        return ['path' => '/onchain/networks/solana/tokens/multi/' . implode(',', $mints), 'params' => ['include' => 'top_pools'], 'ttl' => 60, 'label' => 'Token data (batch)', 'docs' => 'tokens-data-contract-addresses'];
    }

    public static function sWalletBalances(string $addr): array
    {
        return ['path' => '/onchain/wallets/' . $addr . '/balances', 'params' => ['networks' => 'solana', 'per_page' => 50], 'ttl' => 120, 'label' => 'Wallet token balances', 'docs' => 'wallet-token-balances'];
    }

    public static function sWalletPnl(string $addr): array
    {
        return ['path' => '/onchain/wallets/' . $addr . '/pnl', 'params' => ['networks' => 'solana'], 'ttl' => 300, 'label' => 'Wallet PnL', 'docs' => 'wallet-pnl'];
    }

    public static function sGlobal(): array
    {
        return ['path' => '/global', 'ttl' => 300, 'label' => 'Global market', 'docs' => 'crypto-global'];
    }

    public static function sGainersLosers(): array
    {
        return ['path' => '/coins/top_gainers_losers', 'params' => ['vs_currency' => 'usd', 'duration' => '24h', 'top_coins' => 1000], 'ttl' => 300, 'label' => 'Top gainers and losers', 'docs' => 'coins-top-gainers-losers'];
    }
}
