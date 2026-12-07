<?php
namespace Proofhound;

// Self-calibration from the track record. For every due-diligence rule, the
// tokens it flagged (fail or caution) are compared with the tokens it passed:
// how often did each group crash or vanish within 24 hours? A rule whose flags
// do not predict trouble loses weight; a rule whose flags predict it well gains
// weight. Changes are small, bounded, need enough samples, and are logged.
class Calibrate
{
    const MIN_N = 15;
    const STEP = 0.1;
    const LO = 0.6;
    const HI = 1.5;

    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS calibration_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at INTEGER, rule TEXT, old REAL, new REAL, n_flag INTEGER, n_pass INTEGER, bad_flag REAL, bad_pass REAL, horizon TEXT)');
    }

    public static function multipliers(): array
    {
        static $m = null;
        if ($m === null) {
            $m = (array) json_decode((string) Db::kvGet('risk_multipliers', '{}'), true);
        }
        return $m;
    }

    // Per rule: crash-or-gone rate among flagged and passed tokens at the 24h horizon.
    public static function measure(): array
    {
        $rows = Db::all("SELECT o.run_id, o.price0, o.p_24h, o.l_24h, r.report FROM outcomes o JOIN runs r ON r.id = o.run_id WHERE o.kind IN ('token', 'trade') AND o.t_24h IS NOT NULL");
        $stat = [];
        foreach ($rows as $row) {
            $rep = json_decode($row['report'], true);
            $checks = isset($rep['data']['dd_checks']) ? $rep['data']['dd_checks'] : (isset($rep['checks']) ? $rep['checks'] : []);
            $p = (float) $row['p_24h'];
            $bad = $p <= 0 || $p <= 0.5 * (float) $row['price0'] || (float) $row['l_24h'] < 1000;
            foreach ($checks as $c) {
                if (!isset(Risk::WEIGHTS[$c['key']]) || $c['status'] === 'unknown') {
                    continue;
                }
                $g = in_array($c['status'], ['fail', 'warn'], true) ? 'flag' : 'pass';
                $s = &$stat[$c['key']];
                if (!$s) {
                    $s = ['flag' => [0, 0], 'pass' => [0, 0], 'label' => $c['label']];
                }
                $s[$g][0]++;
                $s[$g][1] += $bad ? 1 : 0;
                unset($s);
            }
        }
        $out = [];
        foreach ($stat as $k => $s) {
            $nf = $s['flag'][0];
            $np = $s['pass'][0];
            $out[$k] = [
                'label' => $s['label'], 'n_flag' => $nf, 'n_pass' => $np,
                'bad_flag' => $nf ? round(100 * $s['flag'][1] / $nf, 1) : null,
                'bad_pass' => $np ? round(100 * $s['pass'][1] / $np, 1) : null,
            ];
        }
        ksort($out);
        return $out;
    }

    public static function run(): array
    {
        $m = (array) json_decode((string) Db::kvGet('risk_multipliers', '{}'), true);
        $changed = [];
        foreach (self::measure() as $k => $s) {
            if ($s['n_flag'] < self::MIN_N || $s['n_pass'] < self::MIN_N) {
                continue;
            }
            $old = isset($m[$k]) ? (float) $m[$k] : 1.0;
            $new = $old;
            if ($s['bad_flag'] <= $s['bad_pass']) {
                $new = max(self::LO, round($old - self::STEP, 2)); // flags did not predict trouble
            } elseif ($s['bad_flag'] >= 2 * max(1.0, $s['bad_pass'])) {
                $new = min(self::HI, round($old + self::STEP, 2)); // flags predicted trouble well
            }
            if ($new !== $old) {
                $m[$k] = $new;
                $changed[$k] = [$old, $new];
                Db::exec('INSERT INTO calibration_log (at, rule, old, new, n_flag, n_pass, bad_flag, bad_pass, horizon) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [time(), $k, $old, $new, $s['n_flag'], $s['n_pass'], $s['bad_flag'], $s['bad_pass'], '24h']);
            }
        }
        Db::kvSet('risk_multipliers', json_enc($m));
        Db::kvSet('calibrated_at', time());
        return ['changed' => $changed];
    }
}
