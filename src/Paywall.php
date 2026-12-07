<?php
namespace Proofhound;

// Pay per report, for other agents. An unpaid request gets HTTP 402 with
// x402-style payment requirements and a Solana Pay reference key. The caller
// sends the transfer on Solana (devnet by default) with the reference in it,
// then repeats the request with an X-PAYMENT header naming the reference.
// Proofhound finds the transfer by its reference, checks the amount and the
// recipient, marks it spent, runs the report and answers with X-PAYMENT-RESPONSE.
class Paywall
{
    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS payments (reference TEXT PRIMARY KEY, q TEXT, lamports INTEGER, pay_to TEXT, created_at INTEGER, status TEXT, signature TEXT, payer TEXT, run_id TEXT, paid_at INTEGER)');
    }

    public static function price(): int
    {
        return (int) env('PAID_REPORT_LAMPORTS', 1000000);
    }

    public static function payTo()
    {
        $kp = Anchor::keypair();
        return env('PAID_REPORT_PAY_TO') ?: ($kp ? $kp['pubkey'] : null);
    }

    public static function network(): string
    {
        return Solana::anchorCluster() === 'mainnet-beta' ? 'solana' : 'solana-' . Solana::anchorCluster();
    }

    public static function requirements(string $q, string $resource): array
    {
        $ref = b58_encode(random_bytes(32));
        $payTo = self::payTo();
        $lam = self::price();
        Db::exec('INSERT INTO payments (reference, q, lamports, pay_to, created_at, status) VALUES (?, ?, ?, ?, ?, ?)', [$ref, mb_substr($q, 0, 200), $lam, $payTo, time(), 'pending']);
        $sol = rtrim(rtrim(number_format($lam / 1e9, 9, '.', ''), '0'), '.');
        return [
            'x402Version' => 1,
            'error' => 'Payment required',
            'accepts' => [[
                'scheme' => 'exact',
                'network' => self::network(),
                'maxAmountRequired' => (string) $lam,
                'asset' => 'SOL',
                'payTo' => $payTo,
                'resource' => $resource,
                'description' => 'One Proofhound report with its evidence ledger: ' . mb_substr($q, 0, 80),
                'mimeType' => 'application/json',
                'maxTimeoutSeconds' => 900,
                'extra' => [
                    'reference' => $ref,
                    'how' => 'Send a system transfer of maxAmountRequired lamports to payTo with the reference as an extra read-only account (Solana Pay), then repeat this request with the header X-PAYMENT: base64 of {"reference":"<reference>"}.',
                    'solanaPay' => 'solana:' . $payTo . '?amount=' . $sol . '&reference=' . $ref . '&label=Proofhound&message=' . rawurlencode('Proofhound report'),
                ],
            ]],
        ];
    }

    // Claims a paid payment for one report, in one statement: two requests with the same proof cannot both get a
    // report out of it. True for the request that won the claim.
    public static function claim(string $ref): bool
    {
        return Db::exec("UPDATE payments SET status = 'running', run_id = ? WHERE reference = ? AND status = 'paid'", ['claim:' . time(), $ref]) === 1;
    }

    // Gives a claimed payment back when its report failed, so the same proof can retry.
    public static function release(string $ref): void
    {
        Db::exec("UPDATE payments SET status = 'paid', run_id = NULL WHERE reference = ? AND status = 'running'", [$ref]);
    }

    // Looks for a confirmed transfer that carries the reference; returns the payment row when it checks out.
    public static function settle(string $ref): array
    {
        $p = Db::one('SELECT * FROM payments WHERE reference = ?', [$ref]);
        if (!$p) {
            return ['ok' => false, 'error' => 'Unknown payment reference. Request the resource without X-PAYMENT to get a new one.'];
        }
        if ($p['status'] === 'paid' && $p['signature']) {
            return ['ok' => true, 'payment' => $p];
        }
        if ($p['status'] === 'spent') {
            return ['ok' => false, 'error' => 'This payment was already used for report ' . $p['run_id'] . '.', 'run_id' => $p['run_id']];
        }
        if ($p['status'] === 'running') {
            // A claim older than fifteen minutes belongs to a run that died: the payment is usable again.
            if (preg_match('/^claim:(\d+)$/', (string) $p['run_id'], $cm) && (int) $cm[1] < time() - 900) {
                Db::exec("UPDATE payments SET status = 'paid', run_id = NULL WHERE reference = ? AND status = 'running'", [$ref]);
                $p['status'] = 'paid';
            } else {
                return ['ok' => false, 'error' => 'This payment is being used for a report right now. Repeat the request in a minute to get it.'];
            }
        }
        if ($p['status'] === 'paid' && $p['signature']) {
            return ['ok' => true, 'payment' => $p];
        }
        if ($p['created_at'] < time() - 3600) {
            return ['ok' => false, 'error' => 'This payment request expired. Request a new one.'];
        }
        $sol = Anchor::client();
        $sigs = $sol->rpc('getSignaturesForAddress', [$ref, ['limit' => 5, 'commitment' => 'confirmed']]);
        if (!$sigs['ok'] || !$sigs['result']) {
            return ['ok' => false, 'error' => 'No transfer with this reference is confirmed on Solana ' . Solana::anchorCluster() . ' yet.'];
        }
        foreach ((array) $sigs['result'] as $s) {
            if (!empty($s['err'])) {
                continue;
            }
            $t = $sol->rpc('getTransaction', [$s['signature'], ['encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 1, 'commitment' => 'confirmed']]);
            $check = $t['ok'] ? self::checkTransfer((array) $t['result'], $p['pay_to'], (int) $p['lamports'], $ref) : ['ok' => false];
            if ($check['ok']) {
                $used = Db::one('SELECT reference FROM payments WHERE signature = ? AND reference != ?', [$s['signature'], $ref]);
                if ($used) {
                    continue;
                }
                Db::exec("UPDATE payments SET status = 'paid', signature = ?, payer = ?, paid_at = ? WHERE reference = ?", [$s['signature'], $check['payer'], time(), $ref]);
                $p['signature'] = $s['signature'];
                $p['payer'] = $check['payer'];
                return ['ok' => true, 'payment' => $p];
            }
        }
        return ['ok' => false, 'error' => 'A transaction carries the reference but it is not a transfer of at least ' . $p['lamports'] . ' lamports to ' . $p['pay_to'] . '.'];
    }

    // A parsed transaction pays: a system transfer to $payTo of at least $lamports, with the reference among its accounts.
    public static function checkTransfer(array $tx, string $payTo, int $lamports, string $ref): array
    {
        $keys = [];
        foreach ((array) dig($tx, 'transaction.message.accountKeys', []) as $k) {
            $keys[] = is_array($k) ? $k['pubkey'] : $k;
        }
        if (!in_array($ref, $keys, true) || dig($tx, 'meta.err') !== null) {
            return ['ok' => false];
        }
        foreach ((array) dig($tx, 'transaction.message.instructions', []) as $ix) {
            if (($ix['program'] ?? '') === 'system' && dig($ix, 'parsed.type') === 'transfer'
                && dig($ix, 'parsed.info.destination') === $payTo && (int) dig($ix, 'parsed.info.lamports', 0) >= $lamports) {
                return ['ok' => true, 'payer' => (string) dig($ix, 'parsed.info.source')];
            }
        }
        return ['ok' => false];
    }

    public static function handle(string $method): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, X-PAYMENT');
        header('Access-Control-Expose-Headers: X-PAYMENT-RESPONSE');
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }
        $q = trim(mb_substr((string) (isset($_GET['q']) ? $_GET['q'] : ''), 0, 200));
        if ($q === '') {
            Web::json(['error' => 'Add ?q= with a token, for example ?q=BONK.'], 400);
            return;
        }
        if (!self::payTo()) {
            Web::json(['error' => 'Paid reports are not configured on this server.'], 503);
            return;
        }
        $hdr = isset($_SERVER['HTTP_X_PAYMENT']) ? (string) $_SERVER['HTTP_X_PAYMENT'] : '';
        if ($hdr === '') {
            if (!Db::allow('pay402', 30, 600)) {
                Web::json(['error' => 'Too many payment requests. Wait a few minutes.'], 429);
                return;
            }
            Web::json(self::requirements($q, base_url() . '/api/paid/report?q=' . rawurlencode($q)), 402);
            return;
        }
        // Each payment proof is checked on Solana, so proofs share a limit per visitor too.
        if (!Db::allow('pay402-proof', 30, 600)) {
            Web::json(['error' => 'Too many payment checks. Wait a few minutes.'], 429);
            return;
        }
        $j = json_decode((string) base64_decode($hdr, true), true);
        $ref = is_array($j) && isset($j['reference']) ? (string) $j['reference'] : '';
        if (!is_sol_address($ref)) {
            Web::json(['error' => 'X-PAYMENT must be base64 of {"reference":"<reference>"}.'], 400);
            return;
        }
        @set_time_limit(120);
        $s = self::settle($ref);
        if (!$s['ok']) {
            Web::json(['error' => $s['error'], 'report' => isset($s['run_id']) ? base_url() . '/r/' . $s['run_id'] : null], 402);
            return;
        }
        if (!self::claim($ref)) {
            Web::json(['error' => 'This payment is being used for a report right now. Repeat the request in a minute to get it.'], 409);
            return;
        }
        $res = Agent::run($s['payment']['q'], null, ['source' => 'paid', 'no_llm' => true]);
        if (!$res['ok']) {
            // The payment goes back to 'paid', so repeating the request with the same header retries the report, one at a time.
            self::release($ref);
            Web::json(['error' => 'Payment received but the report failed: ' . (isset($res['error']) ? $res['error'] : 'unknown') . '. Repeat the request with the same X-PAYMENT to retry.'], 500);
            return;
        }
        Db::exec("UPDATE payments SET status = 'spent', run_id = ? WHERE reference = ?", [$res['id'], $ref]);
        header('X-PAYMENT-RESPONSE: ' . base64_encode(json_enc(['success' => true, 'transaction' => $s['payment']['signature'], 'network' => self::network(), 'payer' => $s['payment']['payer']])));
        Web::json(Api::toolResult($res['report']));
    }
}
