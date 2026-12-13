<?php
namespace Proofhound;

class Db
{
    private static $pdo = null;

    public static function pdo(): \PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $file = env('DB_PATH', PH_DATA . '/proofhound.sqlite');
        $pdo = new \PDO('sqlite:' . $file);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA busy_timeout = 8000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        self::migrate($pdo);
        self::$pdo = $pdo;
        return $pdo;
    }

    // Closes the connection, so the file can be replaced (Db::compact) and reopened on the next call.
    public static function close(): void
    {
        self::$pdo = null;
    }

    // Shrinks the database file on a small volume, even a full one. Nothing is written to the volume until the
    // end: a copy is made on $tmpDir (a disk other than the volume; making it only reads the file), the copy gets
    // the cleanup (old reports stored compressed, old raw responses of automatic reports removed, freed pages
    // returned), it is checked, and then it replaces the file. Run it while nothing else has the database open:
    // the container's start script does, before the agent loop and Apache start.
    public static function compact(string $tmpDir, int $rawDays = 1): array
    {
        $file = env('DB_PATH', PH_DATA . '/proofhound.sqlite');
        $before = is_file($file) ? filesize($file) + (is_file($file . '-wal') ? filesize($file . '-wal') : 0) : 0;
        $src = new \PDO('sqlite:' . $file);
        $src->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $src->exec('PRAGMA busy_timeout = 8000');
        $runs = (int) $src->query('SELECT COUNT(*) FROM runs')->fetchColumn();
        $tmp = rtrim($tmpDir, '/\\') . '/proofhound-compact-' . getmypid() . '.sqlite';
        @unlink($tmp);
        $src->exec('VACUUM INTO ' . $src->quote($tmp));
        $src = null;
        self::close();
        // The cleanup runs on the copy, through the normal code, by pointing the connection at it for a moment.
        $old = getenv('DB_PATH');
        putenv('DB_PATH=' . $tmp);
        try {
            $raw = Store::prune($rawDays, false);
            $packed = Store::compressOld(1, 1000000);
            $pdo = self::pdo();
            $pdo->exec('PRAGMA journal_mode = DELETE');
            $pdo->exec('PRAGMA auto_vacuum = INCREMENTAL');
            $pdo->exec('VACUUM');
            $ok = $pdo->query('PRAGMA quick_check')->fetchColumn() === 'ok' && (int) $pdo->query('SELECT COUNT(*) FROM runs')->fetchColumn() === $runs;
            $mode = (int) $pdo->query('PRAGMA auto_vacuum')->fetchColumn();
        } finally {
            $pdo = null;
            self::close();
            putenv($old === false ? 'DB_PATH' : 'DB_PATH=' . $old);
        }
        if (!$ok) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'the compact copy did not pass its check; the database was left as it was', 'before_mb' => round($before / 1048576, 1)];
        }
        $after = filesize($tmp);
        // With room for a second file, swap in one rename; on a full disk, overwrite in place (the old file's
        // space is released first, and the compact copy is smaller, so the copy always fits).
        if (@disk_free_space(dirname($file)) > $after + 8 * 1048576 && @copy($tmp, $file . '.new') && filesize($file . '.new') === $after) {
            @unlink($file . '-wal');
            @unlink($file . '-shm');
            rename($file . '.new', $file);
        } else {
            @unlink($file . '.new');
            @unlink($file . '-wal');
            @unlink($file . '-shm');
            if (!@copy($tmp, $file) || filesize($file) !== $after) {
                return ['ok' => false, 'error' => 'could not copy the compact database back; it is kept at ' . $tmp];
            }
        }
        @unlink($tmp);
        return ['ok' => true, 'before_mb' => round($before / 1048576, 1), 'after_mb' => round($after / 1048576, 1), 'raw_removed' => $raw, 'reports_compressed' => $packed, 'runs' => $runs, 'auto_vacuum' => $mode === 2 ? 'incremental' : (string) $mode];
    }

    private static function migrate(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS runs (
            id TEXT PRIMARY KEY,
            kind TEXT NOT NULL,
            query TEXT,
            title TEXT,
            symbol TEXT,
            mint TEXT,
            image TEXT,
            status TEXT,
            risk_level TEXT,
            risk_score INTEGER,
            figures INTEGER,
            grounded INTEGER,
            llm TEXT,
            source TEXT,
            ip TEXT,
            created_at INTEGER,
            finished_at INTEGER,
            ms INTEGER,
            report TEXT,
            hash TEXT,
            anchor_sig TEXT,
            anchor_cluster TEXT,
            anchor_status TEXT,
            anchor_at INTEGER
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS runs_created ON runs(created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS runs_kind ON runs(kind, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS runs_anchor ON runs(anchor_sig)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS calls (run_id TEXT, call_id TEXT, body BLOB, PRIMARY KEY (run_id, call_id))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS cache (k TEXT PRIMARY KEY, status INTEGER, body BLOB, fetched_at REAL, expires_at INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS scout_seen (pool TEXT PRIMARY KEY, mint TEXT, verdict TEXT, run_id TEXT, first_seen INTEGER)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS watch (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client TEXT NOT NULL,
            mint TEXT NOT NULL,
            symbol TEXT,
            name TEXT,
            image TEXT,
            rules TEXT,
            baseline TEXT,
            last_state TEXT,
            last_check INTEGER,
            created_at INTEGER,
            UNIQUE (client, mint)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS alerts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client TEXT,
            watch_id INTEGER,
            mint TEXT,
            symbol TEXT,
            kind TEXT,
            message TEXT,
            run_id TEXT,
            data TEXT,
            created_at INTEGER
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS alerts_client ON alerts(client, created_at)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS activity (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, message TEXT, run_id TEXT, data TEXT, created_at INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS hits (k TEXT PRIMARY KEY, n INTEGER, reset_at INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kv (k TEXT PRIMARY KEY, v TEXT)');
        Outcomes::migrate($pdo);
        Trader::migrate($pdo);
        Smart::migrate($pdo);
        Orders::migrate($pdo);
        Calibrate::migrate($pdo);
        Paywall::migrate($pdo);
        Demo::migrate($pdo);
        Chat::migrate($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS tg_chats (client TEXT PRIMARY KEY, chat_id TEXT NOT NULL, created_at INTEGER)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS wallet_watch (id INTEGER PRIMARY KEY AUTOINCREMENT, client TEXT NOT NULL, address TEXT NOT NULL, policy TEXT, last_state TEXT, last_check INTEGER, created_at INTEGER, UNIQUE (client, address))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS job_events (token TEXT NOT NULL, seq INTEGER NOT NULL, type TEXT, data TEXT, created_at INTEGER, PRIMARY KEY (token, seq))');
    }

    public static function one(string $sql, array $args = [])
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $args = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }

    public static function exec(string $sql, array $args = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    public static function kvGet(string $k, $default = null)
    {
        $row = self::one('SELECT v FROM kv WHERE k = ?', [$k]);
        return $row ? $row['v'] : $default;
    }

    public static function kvSet(string $k, $v): void
    {
        self::exec('INSERT OR REPLACE INTO kv (k, v) VALUES (?, ?)', [$k, (string) $v]);
    }

    // Fixed-window rate limit. Returns true when the call is allowed.
    public static function allow(string $bucket, int $limit, int $windowSec): bool
    {
        return self::allowKey($bucket . ':' . ip_hash(), $limit, $windowSec);
    }

    // One atomic step per call, so parallel requests cannot all slip under the limit: a new window starts at 1,
    // otherwise the count goes up only while it is below the limit.
    public static function allowKey(string $k, int $limit, int $windowSec): bool
    {
        $now = time();
        if (self::exec('UPDATE hits SET n = 1, reset_at = ? WHERE k = ? AND reset_at <= ?', [$now + $windowSec, $k, $now]) === 1) {
            return true;
        }
        if (self::exec('INSERT OR IGNORE INTO hits (k, n, reset_at) VALUES (?, 1, ?)', [$k, $now + $windowSec]) === 1) {
            if (mt_rand(1, 200) === 1) {
                self::exec('DELETE FROM hits WHERE reset_at < ?', [$now - 86400]);
            }
            return true;
        }
        return self::exec('UPDATE hits SET n = n + 1 WHERE k = ? AND n < ? AND reset_at > ?', [$k, $limit, $now]) === 1;
    }

    public static function activity(string $kind, string $message, $runId = null, array $data = []): void
    {
        self::exec('INSERT INTO activity (kind, message, run_id, data, created_at) VALUES (?, ?, ?, ?, ?)', [
            $kind, $message, $runId, json_enc($data), time(),
        ]);
    }
}
