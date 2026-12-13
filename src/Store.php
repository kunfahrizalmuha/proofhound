<?php
namespace Proofhound;

class Store
{
    const RAW_LIMIT = 300000;

    public static function save(array $rep, array $raw, array $meta = []): void
    {
        $subject = isset($rep['subject']) ? $rep['subject'] : [];
        Db::exec('INSERT OR REPLACE INTO runs (id, kind, query, title, symbol, mint, image, status, risk_level, risk_score, figures, grounded, llm, source, ip, created_at, finished_at, ms, report, hash)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $rep['id'],
            $rep['kind'],
            mb_substr((string) $rep['query'], 0, 300),
            $rep['title'],
            isset($subject['symbol']) ? $subject['symbol'] : null,
            isset($subject['mint']) ? $subject['mint'] : (isset($subject['address']) ? $subject['address'] : null),
            isset($subject['image']) ? $subject['image'] : null,
            'done',
            isset($rep['risk']['level']) ? $rep['risk']['level'] : null,
            isset($rep['risk']['score']) ? $rep['risk']['score'] : null,
            $rep['grounding']['total'],
            $rep['grounding']['grounded'],
            isset($rep['note_model']) ? $rep['note_model'] : null,
            isset($meta['source']) ? $meta['source'] : 'web',
            isset($meta['ip']) ? $meta['ip'] : null,
            $rep['created_at'],
            time(),
            $rep['ms'],
            json_enc($rep),
            $rep['hash'],
        ]);
        $pdo = Db::pdo();
        $st = $pdo->prepare('INSERT OR REPLACE INTO calls (run_id, call_id, body) VALUES (?, ?, ?)');
        foreach ($raw as $cid => $body) {
            $json = json_enc($body);
            if (strlen($json) > self::RAW_LIMIT && is_array($body) && isset($body['data']) && is_array($body['data'])) {
                $body['data'] = array_slice($body['data'], 0, 40);
                $body['proofhound_note'] = 'Response trimmed to the first 40 items for storage.';
                $json = json_enc($body);
            }
            if (strlen($json) > self::RAW_LIMIT) {
                $json = json_enc(['proofhound_note' => 'Response too large to store.', 'bytes' => strlen($json)]);
            }
            $st->bindValue(1, $rep['id']);
            $st->bindValue(2, $cid);
            $st->bindValue(3, gzcompress($json, 6), \PDO::PARAM_LOB);
            $st->execute();
        }
    }

    public static function report(string $id)
    {
        if (!preg_match('/^[a-z0-9]{6,16}$/', $id)) {
            return null;
        }
        $row = Db::one('SELECT report, anchor_sig, anchor_cluster, anchor_status, anchor_at FROM runs WHERE id = ?', [$id]);
        if (!$row) {
            return null;
        }
        $rep = self::decode($row['report']);
        if (!is_array($rep)) {
            return null;
        }
        $rep['anchor'] = [
            'signature' => $row['anchor_sig'],
            'cluster' => $row['anchor_cluster'],
            'status' => $row['anchor_status'],
            'at' => $row['anchor_at'],
        ];
        return $rep;
    }

    public static function setAnchor(string $id, array $res): void
    {
        Db::exec('UPDATE runs SET anchor_sig = ?, anchor_cluster = ?, anchor_status = ?, anchor_at = ? WHERE id = ?', [
            isset($res['signature']) ? $res['signature'] : null,
            isset($res['cluster']) ? $res['cluster'] : Solana::anchorCluster(),
            $res['status'],
            time(),
            $id,
        ]);
    }

    // Sources of reports the agent made on its own. Their raw API responses are pruned after a few days.
    const AUTO_SOURCES = ['cron', 'trader', 'watch', 'test'];

    // Keeps a small disk small: automatic reports older than $days give up their raw API responses.
    // The report keeps every figure, its formula, the call URL, status and time; reports a person asked for keep everything.
    public static function prune(int $days = 5, bool $release = true): int
    {
        $in = implode(', ', array_fill(0, count(self::AUTO_SOURCES), '?'));
        $n = Db::exec('DELETE FROM calls WHERE run_id IN (SELECT id FROM runs WHERE created_at < ? AND source IN (' . $in . '))', array_merge([time() - max(1, $days) * 86400], self::AUTO_SOURCES));
        Db::kvSet('raw_pruned', json_enc(['at' => time(), 'days' => max(1, $days), 'rows' => $n]));
        if ($release) {
            // Reports older than two days are stored compressed, and freed pages go back to the disk. Without
            // this, deleting rows never shrinks the file, and a small volume fills up.
            self::compressOld(2, 2000);
            Db::pdo()->exec('PRAGMA incremental_vacuum');
            Db::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        }
        return $n;
    }

    // A stored report: JSON, or JSON compressed with zlib for reports older than a few days. Compression changes
    // how a report is stored, never what it says, so its receipt hash (taken from the content) still matches.
    public static function decode($raw)
    {
        $raw = (string) $raw;
        if ($raw !== '' && $raw[0] !== '{') {
            $raw = (string) @gzuncompress($raw);
        }
        $rep = json_decode($raw, true);
        return is_array($rep) ? $rep : null;
    }

    // Stores reports older than $days compressed, at most $limit of them per call.
    public static function compressOld(int $days, int $limit): int
    {
        $rows = Db::all("SELECT id, report FROM runs WHERE created_at < ? AND substr(report, 1, 1) = '{' LIMIT " . (int) $limit, [time() - $days * 86400]);
        $n = 0;
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            $z = gzcompress((string) $r['report'], 6);
            $back = json_decode((string) gzuncompress($z), true);
            if (is_array($back) && Anchor::hash($back) === Anchor::hash((array) json_decode((string) $r['report'], true))) {
                $st = $pdo->prepare('UPDATE runs SET report = ? WHERE id = ?');
                $st->bindValue(1, $z, \PDO::PARAM_LOB);
                $st->bindValue(2, $r['id']);
                $st->execute();
                $n++;
            }
        }
        $pdo->commit();
        return $n;
    }

    public static function raw(string $runId, string $callId)
    {
        $row = Db::one('SELECT body FROM calls WHERE run_id = ? AND call_id = ?', [$runId, $callId]);
        if (!$row) {
            return null;
        }
        $json = @gzuncompress($row['body']);
        return $json === false ? null : $json;
    }

    /** SQL condition that keeps chat runs (which can hold a shared wallet) out of public lists. */
    public const NOT_CHAT = "COALESCE(source, '') != 'chat'";

    /** Report kinds about one wallet: reachable by link, never listed or indexed. */
    const WALLET_KINDS = ['wallet', 'coach', 'trail', 'trades'];

    public static function recent(int $limit = 12, $kind = null): array
    {
        $sql = 'SELECT id, kind, query, title, symbol, mint, image, risk_level, risk_score, figures, grounded, created_at, anchor_sig, anchor_status, anchor_cluster, source FROM runs';
        $args = [];
        // Chat answers are private to the person chatting: reachable by link, never in public lists.
        if ($kind) {
            $sql .= ' WHERE kind = ? AND ' . self::NOT_CHAT;
            $args[] = $kind;
        } else {
            // Reports about one wallet (scans, coach, money trail, trades) are unlisted too.
            $sql .= " WHERE kind NOT IN ('wallet', 'guard', 'coach', 'trail', 'trades') AND " . self::NOT_CHAT;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . (int) $limit;
        return Db::all($sql, $args);
    }

    public static function anchored(int $limit = 30): array
    {
        return Db::all("SELECT id, kind, title, symbol, created_at, anchor_sig, anchor_cluster, anchor_status, anchor_at, hash FROM runs WHERE anchor_status IS NOT NULL AND kind != 'wallet' AND " . self::NOT_CHAT . " ORDER BY created_at DESC LIMIT " . (int) $limit);
    }

    public static function stats(): array
    {
        $r = Db::one('SELECT COUNT(*) AS n, COALESCE(SUM(figures), 0) AS figures, COALESCE(SUM(grounded), 0) AS grounded, SUM(CASE WHEN anchor_status = \'sent\' THEN 1 ELSE 0 END) AS anchored FROM runs');
        $p = Db::one('SELECT COUNT(*) AS n FROM scout_seen');
        return [
            'reports' => (int) $r['n'],
            'figures' => (int) $r['figures'],
            'grounded' => (int) $r['grounded'],
            'anchored' => (int) $r['anchored'],
            'pools' => (int) $p['n'],
        ];
    }
}
