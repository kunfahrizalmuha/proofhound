<?php
namespace Proofhound;

// One-tap exits and guarded orders. Every transaction here is built for the
// user's own wallet to sign; Proofhound never holds funds.
//  - Exit: sell all or part of a token balance for SOL through Jupiter (also a Blink).
//  - Limit buy: a Jupiter Trigger order, created only if the Swap Guard allows the token.
//  - DCA: a Jupiter Recurring order from USDC, created only if the Swap Guard allows it.
// Orders made here are watched: if a newer report rates the token High or
// Critical, the owner is alerted with a link to cancel.
class Orders
{
    const TRIGGER = 'https://lite-api.jup.ag/trigger/v1';
    const RECURRING = 'https://lite-api.jup.ag/recurring/v1';

    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, account TEXT, mint TEXT, symbol TEXT, order_key TEXT, guard_run TEXT, params TEXT, status TEXT, created_at INTEGER, flagged_run TEXT)');
    }

    private static function headers(): array
    {
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if (env('JUPITER_API_KEY')) {
            $h[] = 'x-api-key: ' . env('JUPITER_API_KEY');
        }
        return $h;
    }

    public static function post(string $url, array $body): array
    {
        // Building an order signs and sends nothing, so a dropped connection, a busy answer (429) or a
        // server error gets one more try.
        for ($try = 0; $try < 2; $try++) {
            $r = Http::request('POST', $url, self::headers(), json_enc($body), 20);
            if ($r['status'] !== 0 && $r['status'] !== 429 && $r['status'] < 500) {
                break;
            }
            usleep($r['status'] === 429 ? 1500000 : 700000);
        }
        $j = json_decode($r['body'], true);
        $ok = $r['status'] === 200 && is_array($j) && !empty($j['transaction']);
        $err = $ok ? null : Jupiter::plainError((int) $r['status'], is_array($j) && isset($j['error']) ? (string) $j['error'] : '');
        // An order built for a person's wallet gets the same test run on Solana as a swap before the wallet sees it.
        if ($ok && ($why = Solana::preflight((string) $j['transaction'])) !== null) {
            return ['ok' => false, 'status' => $r['status'], 'json' => [], 'error' => rtrim($why, '.'), 'preflight' => true];
        }
        return ['ok' => $ok, 'status' => $r['status'], 'json' => is_array($j) ? $j : [], 'error' => $err];
    }

    // ---------- Exit ----------

    public static function balance(string $account, string $mint): array
    {
        $r = (new Solana(null))->rpc('getTokenAccountsByOwner', [$account, ['mint' => $mint], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']]);
        $raw = '0';
        $dec = 0;
        $ui = 0.0;
        foreach ((array) dig($r, 'result.value', []) as $a) {
            $ta = dig($a, 'account.data.parsed.info.tokenAmount', []);
            $raw = function_exists('gmp_add') ? gmp_strval(gmp_add($raw, (string) $ta['amount'])) : (string) ((int) $raw + (int) $ta['amount']);
            $dec = (int) $ta['decimals'];
            $ui += (float) $ta['uiAmountString'];
        }
        return ['ok' => $r['ok'], 'raw' => $raw, 'decimals' => $dec, 'ui' => $ui];
    }

    public static function exitTx(string $account, string $mint, int $pct): array
    {
        $b = self::balance($account, $mint);
        if (!$b['ok']) {
            return ['ok' => false, 'error' => 'The Solana RPC did not return your balance. Try again.'];
        }
        if ($b['raw'] === '0') {
            return ['ok' => false, 'error' => 'This wallet holds none of this token.'];
        }
        $amount = function_exists('gmp_div_q') ? gmp_strval(gmp_div_q(gmp_mul($b['raw'], $pct), 100)) : (string) floor((float) $b['raw'] * $pct / 100);
        $j = new Jupiter(null);
        $q = $j->quotes(['q' => ['in' => $mint, 'out' => Solana::WSOL, 'amount' => $amount, 'slippage' => 300]]);
        if (!$q['q']['ok']) {
            return ['ok' => false, 'error' => $q['q']['error'] . '. Nothing was sent.'];
        }
        $quote = $q['q']['json'];
        $js = Jupiter::swapFor($quote, $account);
        if (!$js['ok']) {
            return ['ok' => false, 'error' => !empty($js['preflight']) ? $js['error'] : 'Jupiter could not build the sale: ' . $js['error'] . '. Nothing was sent.'];
        }
        $sol = (float) $quote['outAmount'] / 1e9;
        $tokens = $b['ui'] * $pct / 100;
        $impact = round((float) num($quote['priceImpactPct']) * 100, 2);
        return ['ok' => true, 'tx' => $js['tx'], 'sol' => $sol, 'tokens' => $tokens, 'impact' => $impact,
            'message' => ($impact >= 10 ? 'Large sale: the price moves ' . $impact . '%. Selling in smaller parts would lose less. ' : '') . 'Selling ' . Format::amount($tokens) . ' (' . $pct . '% of your balance) returns about ' . rtrim(rtrim(number_format($sol, 4, '.', ','), '0'), '.') . ' SOL with ' . round((float) num($quote['priceImpactPct']) * 100, 2) . '% price impact on Jupiter.'];
    }

    // Latest Proofhound view of a token, for Blink descriptions and alerts.
    public static function verdict(string $mint)
    {
        return Db::one("SELECT id, kind, title, risk_level, risk_score, created_at FROM runs WHERE mint = ? AND kind IN ('token', 'guard', 'trade', 'postmortem', 'move') ORDER BY created_at DESC LIMIT 1", [$mint]);
    }

    // ---------- Guarded orders ----------

    private static function guard(string $mint, float $amountSol): array
    {
        $res = Agent::run('guard ' . $amountSol . ' SOL ' . $mint, null, ['kind' => 'guard', 'mint' => $mint, 'amount' => max(0.01, $amountSol), 'source' => 'api', 'no_llm' => true]);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => 'Proofhound could not check this token: ' . $res['error']];
        }
        $rep = $res['report'];
        if ($rep['data']['decision'] === 'BLOCK') {
            $why = [];
            foreach ($rep['checks'] as $c) {
                if ($c['status'] === 'fail') {
                    $why[] = label_lc($c['label']);
                }
            }
            return ['ok' => false, 'error' => 'Stopped by Check before you buy (' . implode(', ', $why) . '). No order was built. Report: ' . base_url() . '/r/' . $rep['id']];
        }
        return ['ok' => true, 'rep' => $rep];
    }

    public static function limit(string $account, string $mint, float $amountSol, float $price): array
    {
        if ($amountSol < 0.05 || $amountSol > 100 || $price <= 0) {
            return ['ok' => false, 'error' => 'Use between 0.05 and 100 SOL and a target price above zero.'];
        }
        // Jupiter's Trigger API refuses orders under 5 USD, so the floor in SOL moves with the SOL price.
        $sp = (new CoinGecko(null))->get(CoinGecko::sSimplePrice(['solana']));
        $solNow = $sp['ok'] ? (float) dig($sp['json'], 'solana.usd', 0) : 0;
        if ($solNow > 0 && $amountSol * $solNow < 5.1) {
            return ['ok' => false, 'error' => 'Jupiter needs at least 5 USD per limit order. At today\'s SOL price of ' . Format::usd($solNow) . ' that is at least ' . rtrim(rtrim(number_format(ceil(5.1 / $solNow * 1000) / 1000, 3, '.', ''), '0'), '.') . ' SOL.'];
        }
        $g = self::guard($mint, $amountSol);
        if (!$g['ok']) {
            return $g;
        }
        $rep = $g['rep'];
        $solUsd = null;
        $now = null;
        foreach ($rep['evidence'] as $e) {
            if ($e['label'] === 'SOL price (onchain)') {
                $solUsd = (float) $e['value'];
            }
            if (substr($e['label'], -16) === ' price (onchain)' && $e['label'] !== 'SOL price (onchain)') {
                $now = (float) $e['value'];
            }
        }
        $dec = (int) $rep['subject']['decimals'];
        if (!$solUsd) {
            return ['ok' => false, 'error' => 'No SOL price to size the order.'];
        }
        $taking = number_format(floor($amountSol * $solUsd / $price * pow(10, $dec)), 0, '.', '');
        $making = number_format(floor($amountSol * 1e9), 0, '.', '');
        $r = self::post(self::TRIGGER . '/createOrder', ['inputMint' => Solana::WSOL, 'outputMint' => $mint, 'maker' => $account, 'payer' => $account, 'params' => ['makingAmount' => $making, 'takingAmount' => $taking], 'computeUnitPrice' => 'auto', 'wrapAndUnwrapSol' => true]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => !empty($r['preflight']) ? $r['error'] . '.' : 'Jupiter could not create the limit order: ' . $r['error'] . '. Nothing was sent.'];
        }
        $sym = (string) $rep['subject']['symbol'];
        Db::exec('INSERT INTO orders (kind, account, mint, symbol, order_key, guard_run, params, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', ['limit', $account, $mint, $sym, isset($r['json']['order']) ? $r['json']['order'] : null, $rep['id'], json_enc(['sol' => $amountSol, 'price' => $price]), 'built', time()]);
        return ['ok' => true, 'tx' => $r['json']['transaction'], 'decision' => $rep['data']['decision'], 'report' => $rep['id'],
            'message' => 'Guard: ' . $rep['data']['decision'] . '. Limit buy of ' . $amountSol . ' SOL of ' . $sym . ' at ' . Format::usd($price) . ($now ? ' (now ' . Format::usd($now) . ')' : '') . '. Proofhound keeps checking the token; if a newer report flags it, your orders page says so.'];
    }

    public static function dca(string $account, string $mint, float $totalUsd, int $n, int $interval): array
    {
        if ($totalUsd < 100 || $n < 2 || $n > 30 || $totalUsd / $n < 50) {
            return ['ok' => false, 'error' => 'Jupiter needs at least 100 USDC in total, 2 to 30 orders, and at least 50 USDC per order.'];
        }
        $cg = new CoinGecko(null);
        $sp = $cg->get(CoinGecko::sSimplePrice(['solana']));
        $solUsd = $sp['ok'] ? (float) dig($sp['json'], 'solana.usd', 0) : 0;
        $g = self::guard($mint, $solUsd > 0 ? round($totalUsd / $n / $solUsd, 3) : 1);
        if (!$g['ok']) {
            return $g;
        }
        $rep = $g['rep'];
        $r = self::post(self::RECURRING . '/createOrder', ['user' => $account, 'inputMint' => Solana::USDC, 'outputMint' => $mint, 'params' => ['time' => ['inAmount' => (int) round($totalUsd * 1e6), 'numberOfOrders' => $n, 'interval' => $interval, 'minPrice' => null, 'maxPrice' => null, 'startAt' => null]]]);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => !empty($r['preflight']) ? $r['error'] . '.' : 'Jupiter could not create the DCA order: ' . $r['error'] . '. Nothing was sent.'];
        }
        $sym = (string) $rep['subject']['symbol'];
        Db::exec('INSERT INTO orders (kind, account, mint, symbol, order_key, guard_run, params, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', ['dca', $account, $mint, $sym, null, $rep['id'], json_enc(['usd' => $totalUsd, 'n' => $n, 'interval' => $interval]), 'built', time()]);
        return ['ok' => true, 'tx' => $r['json']['transaction'], 'decision' => $rep['data']['decision'], 'report' => $rep['id'],
            'message' => 'Guard: ' . $rep['data']['decision'] . '. DCA of ' . number_format($totalUsd) . ' USDC into ' . $sym . ' over ' . $n . ' orders, one every ' . Format::hours($interval / 3600) . '. Proofhound keeps checking the token; if a newer report flags it, your orders page says so.'];
    }

    public static function cancel(string $account, string $kind, string $order): array
    {
        $r = $kind === 'dca'
            ? self::post(self::RECURRING . '/cancelOrder', ['order' => $order, 'user' => $account, 'recurringType' => 'time'])
            : self::post(self::TRIGGER . '/cancelOrder', ['maker' => $account, 'order' => $order, 'computeUnitPrice' => 'auto']);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => !empty($r['preflight']) ? $r['error'] . '.' : 'Jupiter could not build the cancellation: ' . $r['error'] . '. Nothing was sent.'];
        }
        Db::exec("UPDATE orders SET status = 'cancel requested' WHERE order_key = ?", [$order]);
        return ['ok' => true, 'tx' => $r['json']['transaction'], 'message' => 'Cancelling the order returns the unspent funds to your wallet.'];
    }

    // Active Jupiter orders for a wallet, with Proofhound's latest view of each token.
    public static function list(string $account): array
    {
        $out = [];
        $t = Http::request('GET', self::TRIGGER . '/getTriggerOrders?' . http_build_query(['user' => $account, 'orderStatus' => 'active']), self::headers(), null, 15);
        foreach ((array) dig(json_decode($t['body'], true), 'orders', []) as $o) {
            $out[] = ['kind' => 'limit', 'order' => (string) dig($o, 'orderKey'), 'in' => (string) dig($o, 'inputMint'), 'out' => (string) dig($o, 'outputMint'), 'making' => dig($o, 'makingAmount'), 'taking' => dig($o, 'takingAmount'), 'created' => strtotime((string) dig($o, 'createdAt'))];
        }
        $d = Http::request('GET', self::RECURRING . '/getRecurringOrders?' . http_build_query(['user' => $account, 'orderStatus' => 'active', 'recurringType' => 'time', 'includeFailedTx' => 'false']), self::headers(), null, 15);
        foreach ((array) dig(json_decode($d['body'], true), 'time', []) as $o) {
            $out[] = ['kind' => 'dca', 'order' => (string) dig($o, 'orderKey'), 'in' => (string) dig($o, 'inputMint'), 'out' => (string) dig($o, 'outputMint'), 'making' => dig($o, 'inDeposited'), 'taking' => dig($o, 'outReceived'), 'created' => strtotime((string) dig($o, 'createdAt'))];
        }
        foreach ($out as $k => $o) {
            $out[$k]['verdict'] = self::verdict($o['out']);
        }
        return ['ok' => $t['status'] === 200, 'orders' => $out];
    }

    // Background check: orders built here whose token a newer report rates High or Critical.
    public static function monitor(): array
    {
        $n = 0;
        foreach (Db::all("SELECT * FROM orders WHERE status IN ('built', 'active') AND flagged_run IS NULL AND created_at > ?", [time() - 30 * 86400]) as $o) {
            $bad = Db::one("SELECT id, risk_level, title FROM runs WHERE mint = ? AND created_at > ? AND (risk_level IN ('High', 'Critical') OR (kind = 'guard' AND (title LIKE 'Swap guard: BLOCK%' OR title LIKE 'Check before you buy: do not buy%')) OR kind = 'postmortem') ORDER BY created_at DESC LIMIT 1", [$o['mint'], (int) $o['created_at']]);
            if (!$bad) {
                continue;
            }
            Db::exec('UPDATE orders SET flagged_run = ? WHERE id = ?', [$bad['id'], $o['id']]);
            Notify::send('Proofhound: your ' . ($o['kind'] === 'dca' ? 'DCA' : 'limit') . ' order in ' . strtoupper((string) $o['symbol']) . ' needs a look', 'A newer report flags the token: ' . $bad['title'] . '. Cancel the order from your orders page if you agree.', Agent::publicUrl('/orders?account=' . $o['account']));
            $n++;
        }
        return ['flagged' => $n];
    }
}
