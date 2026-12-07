<?php
namespace Proofhound;

// Rug alarm for the wallets people follow. After each scheduled wallet scan, the largest holdings that are not SOL,
// stablecoins or liquid staking tokens get a quick look at their main trading pool: how much of its money was taken
// out in the last 24 hours (Rug pull watch logic, a few CoinGecko calls per wallet). When half or more left, the full
// Rug pull watch runs for that token, and if its report confirms the pull the wallet's owner gets an alert on the
// website and in Telegram, with a Sell link and the report. One alarm per wallet and token per day.
class RugAlarm
{
    const MAX_TOKENS = 5;     // largest holdings looked at per wallet
    const MIN_VALUE = 5.0;    // US dollars: smaller holdings are skipped
    const QUIET = 86400;      // seconds before the same wallet and token can alarm again
    // Liquid staking tokens: SOL in another form, never a rug candidate.
    const LSTS = [
        'J1toso1uCk3RLmjorhTtrVwY9HJ7X8V9yYac6Y7kGCPn', // JitoSOL
        'mSoLzYCxHdYgdzU16g5QSh3i5K3z3KZK7ytfqcJm7So',  // mSOL
        'bSo13r4TkiE4KumL71LsHTPpL2euBYLFx6h9HP3piy1',  // bSOL
        'jupSoLaHXQiZZTSfEWMTRRgpnyFm8f6sZdosWBjx93v',  // JupSOL
        '5oVNBeEEQvYi1cX3ir8Dx5n1P7pdxydbGF2X4TxVusJm', // INF
        'jucy5XJ76pHVvtPZb5TKRcGQExkwit2P5s4vY8UzmpC',  // jucySOL
        'he1iusmfkpAdwvxLNGV8Y1iSbj4rUy6yMhEA3fotn9A',  // hSOL
        'vSoLxydx6akxyMD9XEcPvGYNGq6Nn66oqVb3UkGkei7',  // vSOL
    ];

    // The holdings worth a look: largest first, not native SOL, wrapped SOL, stablecoins or staking tokens.
    public static function candidates(array $holdings): array
    {
        $out = [];
        foreach ($holdings as $h) {
            $mint = isset($h['mint']) ? (string) $h['mint'] : '';
            if (!is_sol_address($mint) || $mint === Solana::WSOL || in_array($mint, self::LSTS, true) || !empty($h['stable'])
                || (float) (isset($h['value']) ? $h['value'] : 0) < self::MIN_VALUE) {
                continue;
            }
            $id = isset($h['coin_id']) ? (string) $h['coin_id'] : '';
            if (preg_match('/staked-sol|liquid-staking|^solana$|^wrapped-solana$/', $id)) {
                continue;
            }
            $out[] = $h;
        }
        usort($out, function ($a, $b) {
            return (float) $b['value'] <=> (float) $a['value'];
        });
        return array_slice($out, 0, self::MAX_TOKENS);
    }

    // $w: a wallet_watch row. $scan: the wallet scan report just made for it. Returns the number of alarms sent.
    public static function check(array $w, array $scan, $cg = null): int
    {
        $hold = self::candidates((array) dig($scan, 'data.holdings', []));
        if (!$hold) {
            return 0;
        }
        $pulls = Skills\Liquidity::quickPull(array_column($hold, 'mint'), $cg);
        $byId = [];
        foreach (isset($scan['evidence']) ? $scan['evidence'] : [] as $e) {
            $byId[$e['id']] = $e;
        }
        $sent = 0;
        foreach ($hold as $h) {
            $p = isset($pulls[$h['mint']]) ? $pulls[$h['mint']] : null;
            if (!$p || $p['share'] === null || $p['share'] < Skills\Liquidity::PULL_FAIL) {
                continue;
            }
            $key = 'rug_alarm:' . $w['id'] . ':' . $h['mint'];
            if ((int) Db::kvGet($key, 0) > time() - self::QUIET) {
                continue;
            }
            // The full Rug pull watch confirms the pull before anyone is alarmed; a fresh report on the token is reused.
            $row = Db::one("SELECT id FROM runs WHERE kind = 'liquidity' AND mint = ? AND created_at > ? ORDER BY created_at DESC LIMIT 1", [$h['mint'], time() - 1800]);
            $rep = $row ? Store::report($row['id']) : null;
            if (!$rep) {
                $res = Agent::run('rug pull watch ' . $h['mint'], null, ['kind' => 'liquidity', 'mint' => $h['mint'], 'arg' => $h['mint'], 'source' => 'watch', 'no_llm' => true]);
                $rep = $res['ok'] ? $res['report'] : null;
            }
            $chk = null;
            foreach ($rep ? $rep['checks'] : [] as $c) {
                if ($c['key'] === 'rug_pull') {
                    $chk = $c;
                }
            }
            if (!$chk || $chk['status'] !== 'fail') {
                continue;
            }
            Db::kvSet($key, time());
            $sym = isset($rep['subject']['symbol']) && $rep['subject']['symbol'] !== '' ? (string) $rep['subject']['symbol'] : (string) $h['symbol'];
            $held = !empty($h['e_value']) && isset($byId[$h['e_value']]) ? $byId[$h['e_value']]['display'] : null;
            $exit = Agent::publicUrl('/exit?mint=' . $h['mint']);
            $blink = 'https://dial.to/?action=solana-action:' . rawurlencode(Agent::publicUrl('/api/actions/exit?mint=' . $h['mint']));
            $msg = 'Rug alarm for wallet ' . short_addr($w['address']) . ', which holds ' . ($held ? $held . ' of ' : '') . $sym . '. '
                . Markdown::plain((string) $chk['detail']) . ' Sell in one tap: ' . $exit . ' or with the Sell Blink: ' . $blink;
            Db::exec('INSERT INTO alerts (client, watch_id, mint, symbol, kind, message, run_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $w['client'], null, $h['mint'], $sym, 'rug', $msg, $rep['id'],
                json_enc(['wallet' => $w['address'], 'scan' => isset($scan['id']) ? $scan['id'] : null, 'quick' => $p]), time(),
            ]);
            Watcher::toChat($w['client'], $msg, $h['mint'], $rep['id'], 'Rug alarm: ' . $sym);
            $sent++;
        }
        return $sent;
    }
}
