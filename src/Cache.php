<?php
namespace Proofhound;

// Response cache in SQLite. Keeps CoinGecko and RPC usage low when the same
// token is investigated by several people within a minute.
class Cache
{
    public static function get(string $key)
    {
        try {
            $row = Db::one('SELECT status, body, fetched_at, expires_at FROM cache WHERE k = ?', [self::k($key)]);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row || (int) $row['expires_at'] < time()) {
            return null;
        }
        $body = @gzuncompress($row['body']);
        if ($body === false) {
            return null;
        }
        return ['status' => (int) $row['status'], 'body' => $body, 'fetched_at' => (float) $row['fetched_at']];
    }

    public static function put(string $key, int $status, string $body, int $ttl): void
    {
        if ($ttl <= 0) {
            return;
        }
        try {
            Db::exec('INSERT OR REPLACE INTO cache (k, status, body, fetched_at, expires_at) VALUES (?, ?, ?, ?, ?)', [
                self::k($key), $status, gzcompress($body, 6), microtime(true), time() + $ttl,
            ]);
            if (mt_rand(1, 200) === 1) {
                Db::exec('DELETE FROM cache WHERE expires_at < ?', [time() - 60]);
            }
        } catch (\Throwable $e) {
            error_log('cache put failed: ' . $e->getMessage());
        }
    }

    private static function k(string $key): string
    {
        return strlen($key) > 180 ? substr($key, 0, 100) . ':' . sha1($key) : $key;
    }
}
