<?php
namespace Proofhound;

// Track record. Every decision the agent makes (scout keep/drop, guard
// allow/warn/block, due-diligence risk level) is stored with the token's price
// and liquidity at that moment, then re-priced from CoinGecko after 1 hour,
// 24 hours and 7 days. The /track page aggregates what happened next.
class Outcomes
{
    const HORIZONS = ['1h' => 3600, '24h' => 86400, '7d' => 604800];

    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS outcomes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id TEXT, kind TEXT, mint TEXT, symbol TEXT, label TEXT,
            price0 REAL, liq0 REAL, t0 INTEGER,
            p_1h REAL, l_1h REAL, t_1h INTEGER,
            p_24h REAL, l_24h REAL, t_24h INTEGER,
            p_7d REAL, l_7d REAL, t_7d INTEGER,
            UNIQUE (run_id, mint)
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS outcomes_kind ON outcomes(kind, label)');
    }

    private static function put(string $runId, string $kind, string $mint, string $symbol, string $label, $price, $liq, int $t0): void
    {
        $price = num($price);
        if (!$price || $price <= 0 || !is_sol_address($mint)) {
            return;
        }
        Db::exec('INSERT OR IGNORE INTO outcomes (run_id, kind, mint, symbol, label, price0, liq0, t0) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $runId, $kind, $mint, mb_substr($symbol, 0, 24), $label, $price, num($liq), $t0,
        ]);
    }

    private static function ev(array $rep, string $label)
    {
        foreach ($rep['evidence'] as $e) {
            if ($e['label'] === $label) {
                return num($e['value']);
            }
        }
        return null;
    }

    // Called once per saved report.
    public static function record(array $rep): void
    {
        $t0 = (int) $rep['created_at'];
        $d = $rep['data'];
        if ($rep['kind'] === 'scout' && !empty($d['pools'])) {
            foreach ($d['pools'] as $p) {
                if (isset($p['price'])) {
                    self::put($rep['id'], 'scout', $p['mint'], (string) $p['symbol'], $p['verdict'], $p['price'], $p['liq'], $t0);
                }
            }
        } elseif ($rep['kind'] === 'guard' && !empty($rep['subject']['mint'])) {
            $sym = (string) $rep['subject']['symbol'];
            self::put($rep['id'], 'guard', $rep['subject']['mint'], $sym, $d['decision'], self::ev($rep, $sym . ' price (onchain)'), self::ev($rep, 'DEX liquidity across all pools'), $t0);
        } elseif ($rep['kind'] === 'trade' && isset($d['action']) && $d['action'] === 'buy' && !empty($rep['subject']['mint'])) {
            self::put($rep['id'], isset($d['book']) && $d['book'] === 'ai' ? 'trade_ai' : 'trade', $rep['subject']['mint'], (string) $rep['subject']['symbol'], $d['decision'], self::ev($rep, 'Price'), self::ev($rep, 'DEX liquidity across all pools'), $t0);
        } elseif ($rep['kind'] === 'token' && !empty($rep['subject']['mint']) && !empty($rep['risk']['level'])) {
            self::put($rep['id'], 'token', $rep['subject']['mint'], (string) $rep['subject']['symbol'], $rep['risk']['level'], self::ev($rep, 'Price'), self::ev($rep, 'DEX liquidity across all pools'), $t0);
        }
    }

    // One-time: rebuild outcomes for reports saved before tracking existed.
    public static function backfill(): int
    {
        $n = 0;
        foreach (Db::all("SELECT id, kind FROM runs WHERE kind IN ('scout', 'guard', 'token') ORDER BY created_at") as $r) {
            $rep = Store::report($r['id']);
            if (!$rep) {
                continue;
            }
            if ($rep['kind'] === 'scout' && !empty($rep['data']['pools']) && !isset($rep['data']['pools'][0]['price'])) {
                // Older scout runs: read each pool's base token price from the stored megafilter response.
                $mc = isset($rep['data']['mega_call']) ? $rep['data']['mega_call'] : null;
                $raw = $mc ? json_decode((string) Store::raw($rep['id'], $mc), true) : null;
                $prices = [];
                foreach ((array) dig($raw, 'data', []) as $p) {
                    $prices[dig($p, 'attributes.address')] = num(dig($p, 'attributes.base_token_price_usd'));
                }
                foreach ($rep['data']['pools'] as $k => $p) {
                    $rep['data']['pools'][$k]['price'] = isset($prices[$p['pool']]) ? $prices[$p['pool']] : null;
                }
            }
            $before = (int) Db::one('SELECT COUNT(*) AS n FROM outcomes')['n'];
            self::record($rep);
            $n += (int) Db::one('SELECT COUNT(*) AS n FROM outcomes')['n'] - $before;
        }
        return $n;
    }

    // Re-price whatever has reached a horizon. Tokens with no price any more are recorded as 0.
    public static function tick(): array
    {
        $now = time();
        $due = [];
        foreach (self::HORIZONS as $h => $sec) {
            foreach (Db::all('SELECT id, mint FROM outcomes WHERE t_' . $h . ' IS NULL AND t0 <= ? ORDER BY t0 LIMIT 240', [$now - $sec]) as $row) {
                $due[] = [$row['id'], $row['mint'], $h];
            }
        }
        if (!$due) {
            return ['priced' => 0];
        }
        $mints = array_values(array_unique(array_column($due, 1)));
        $cg = new CoinGecko(null);
        $px = [];
        foreach (array_chunk($mints, 30) as $chunk) {
            $r = $cg->get(['path' => '/onchain/simple/networks/solana/token_price/' . implode(',', $chunk), 'params' => ['include_total_reserve_in_usd' => 'true'], 'ttl' => 120, 'label' => 'Outcome prices', 'docs' => 'onchain-simple-price', 'record' => false]);
            if (!$r['ok']) {
                continue;
            }
            foreach ($chunk as $m) {
                $px[$m] = [
                    'p' => num(dig($r['json'], 'data.attributes.token_prices.' . $m)),
                    'l' => num(dig($r['json'], 'data.attributes.total_reserve_in_usd.' . $m)),
                    'answered' => true,
                ];
            }
        }
        $n = 0;
        foreach ($due as $d) {
            if (!isset($px[$d[1]])) {
                continue; // CoinGecko call failed: try again next tick.
            }
            $p = $px[$d[1]]['p'];
            Db::exec('UPDATE outcomes SET p_' . $d[2] . ' = ?, l_' . $d[2] . ' = ?, t_' . $d[2] . ' = ? WHERE id = ?', [$p === null ? 0 : $p, $px[$d[1]]['l'] === null ? 0 : $px[$d[1]]['l'], $now, $d[0]]);
            $n++;
        }
        return ['priced' => $n];
    }

    private static function median(array $xs)
    {
        if (!$xs) {
            return null;
        }
        sort($xs);
        $m = (int) floor(count($xs) / 2);
        return count($xs) % 2 ? $xs[$m] : ($xs[$m - 1] + $xs[$m]) / 2;
    }

    // Aggregates per kind and label for each horizon.
    public static function stats(): array
    {
        $rows = Db::all('SELECT * FROM outcomes');
        $out = [];
        foreach ($rows as $r) {
            $g = &$out[$r['kind']][$r['label']];
            if (!isset($g['n'])) {
                $g = ['n' => 0];
            }
            $g['n']++;
            foreach (self::HORIZONS as $h => $sec) {
                if ($r['t_' . $h] === null) {
                    continue;
                }
                $p = (float) $r['p_' . $h];
                $chg = $p > 0 ? ($p / (float) $r['price0'] - 1) * 100 : -100.0;
                $g[$h]['chg'][] = $chg;
                $g[$h]['crash'] = (isset($g[$h]['crash']) ? $g[$h]['crash'] : 0) + ($chg <= -50 ? 1 : 0);
                $g[$h]['dead'] = (isset($g[$h]['dead']) ? $g[$h]['dead'] : 0) + (($p <= 0 || (float) $r['l_' . $h] < 1000) ? 1 : 0);
            }
            unset($g);
        }
        foreach ($out as $kind => $labels) {
            foreach ($labels as $label => $g) {
                foreach (self::HORIZONS as $h => $sec) {
                    if (!empty($g[$h]['chg'])) {
                        $c = count($g[$h]['chg']);
                        $out[$kind][$label][$h] = [
                            'n' => $c,
                            'median' => self::median($g[$h]['chg']),
                            'crash' => round(100 * $g[$h]['crash'] / $c, 1),
                            'dead' => round(100 * $g[$h]['dead'] / $c, 1),
                        ];
                    }
                }
            }
        }
        return $out;
    }

    public static function pending(): array
    {
        $r = Db::one('SELECT COUNT(*) AS n, MIN(t0) AS first FROM outcomes');
        return ['n' => (int) $r['n'], 'first' => $r['first'] ? (int) $r['first'] : null];
    }
}
