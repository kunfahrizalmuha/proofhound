<?php
namespace Proofhound;

// CoinGecko coin IDs and their Solana mints, from /coins/list?include_platform=true (cached a day).
// Used to move between CoinGecko's coin endpoints (tickers, markets, history) and Solana's onchain ones.
class CoinIndex
{
    private static $map = null;
    private static $flip = null;

    public static function solana($ctx = null): array
    {
        if (self::$map !== null) {
            return self::$map;
        }
        $cg = $ctx ? $ctx->cg : new CoinGecko(null);
        $r = $cg->get(['path' => '/coins/list', 'params' => ['include_platform' => 'true'], 'ttl' => 86400, 'label' => 'CoinGecko coin list with platforms', 'docs' => 'coins-list', 'record' => false]);
        $map = [];
        if ($r['ok']) {
            foreach ((array) $r['json'] as $c) {
                $m = isset($c['platforms']['solana']) ? trim((string) $c['platforms']['solana']) : '';
                if ($m !== '' && is_sol_address($m)) {
                    $map[$c['id']] = $m;
                }
            }
        }
        self::$flip = null;
        return self::$map = $map;
    }

    // The Solana mint of a CoinGecko coin ID, or null.
    public static function mint(string $coinId, $ctx = null)
    {
        $m = self::solana($ctx);
        return isset($m[$coinId]) ? $m[$coinId] : null;
    }

    // The CoinGecko coin ID of a Solana mint, or null.
    public static function coin(string $mint, $ctx = null)
    {
        if (self::$flip === null) {
            self::$flip = array_flip(self::solana($ctx));
        }
        return isset(self::$flip[$mint]) ? self::$flip[$mint] : null;
    }
}
