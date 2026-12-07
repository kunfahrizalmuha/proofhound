<?php
// Builds the seed database the container loads into an empty volume on first boot:
//   php deploy/railway/make-seed.php            writes deploy/railway/seed/proofhound.sqlite (then compress it with xz -9)
// It copies the live database with VACUUM INTO and leaves out what a new server should not inherit:
// the API cache, per-visitor rate limit counters, job progress events and local bot state.
// The seed is git-ignored: it holds reports and visitors' practice accounts, so it never reaches GitHub.
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use Proofhound\Db;

$dir = __DIR__ . '/seed';
@mkdir($dir, 0775, true);
$out = $dir . '/proofhound.sqlite';
@unlink($out);
Db::pdo()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
Db::pdo()->exec("VACUUM INTO '" . str_replace("'", "''", $out) . "'");
$p = new PDO('sqlite:' . $out);
$p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
foreach (['cache', 'job_events', 'hits'] as $t) {
    $p->exec('DELETE FROM ' . $t);
}
// Automatic and command-line reports travel without their raw API responses (the server prunes automatic ones after a
// few days anyway); every report keeps its figures, formulas and call URLs. Reports people asked for keep everything.
$p->exec("DELETE FROM calls WHERE run_id IN (SELECT id FROM runs WHERE source IN ('cron', 'trader', 'watch', 'test', 'cli'))");
// Local bot conversation state and the laptop's run lock do not move to the server.
$p->exec("DELETE FROM kv WHERE k LIKE 'tg_state:%' OR k IN ('cron_lock', 'tg_offset')");
$p->exec('VACUUM');
$p = null;
printf("%s %.1f MB\n", $out, filesize($out) / 1048576);
