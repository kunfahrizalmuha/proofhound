<?php
namespace Proofhound;

// Onchain receipts. After a report is saved, the agent signs a Solana Memo
// transaction carrying the report ID and the SHA-256 of its canonical content.
// Anyone can later fetch the transaction and recompute the hash.
class Anchor
{
    const PREFIX = 'proofhound:v1:';

    // The agent's own keypair: AGENT_SOLANA_SECRET, or a key generated once into data/.
    public static function keypair()
    {
        $secret = Solana::parseSecret(env('AGENT_SOLANA_SECRET'));
        if (!$secret) {
            $file = PH_DATA . '/agent-key.json';
            if (is_file($file)) {
                $secret = Solana::parseSecret(trim((string) file_get_contents($file)));
            } elseif (function_exists('sodium_crypto_sign_keypair')) {
                $kp = sodium_crypto_sign_keypair();
                $secret = sodium_crypto_sign_secretkey($kp);
                $bytes = [];
                for ($i = 0; $i < 64; $i++) {
                    $bytes[] = ord($secret[$i]);
                }
                @file_put_contents($file, json_encode($bytes));
            }
        }
        if (!$secret || strlen($secret) !== 64) {
            return null;
        }
        $pub = b58_encode(substr($secret, 32, 32));
        self::remember($pub);
        return ['secret' => $secret, 'pubkey' => $pub];
    }

    private static $remembered = null;

    // Every key the agent has signed with, oldest first (public addresses only). A receipt signed by an earlier
    // agent key, such as the devnet key used before receipts moved to mainnet, is still the agent's own.
    public static function knownSigners(): array
    {
        $l = json_decode((string) Db::kvGet('agent_signers', '[]'), true);
        return is_array($l) ? $l : [];
    }

    private static function remember(string $pub): void
    {
        if (self::$remembered === $pub) {
            return;
        }
        self::$remembered = $pub;
        try {
            $l = self::knownSigners();
            foreach ($l as $x) {
                if (isset($x['pubkey']) && $x['pubkey'] === $pub) {
                    return;
                }
            }
            $l[] = ['pubkey' => $pub, 'cluster' => Solana::anchorCluster(), 'since' => time()];
            Db::kvSet('agent_signers', json_enc($l));
        } catch (\Throwable $e) {
            // The list is a convenience for old receipts; signing never waits on it.
        }
    }

    public static function client(): Solana
    {
        return new Solana(null, Solana::anchorUrl(), Solana::anchorCluster());
    }

    public static function status(): array
    {
        $kp = self::keypair();
        if (!$kp) {
            return ['ok' => false, 'reason' => 'No agent key and libsodium is unavailable.'];
        }
        $r = self::client()->rpc('getBalance', [$kp['pubkey'], ['commitment' => 'confirmed']], 'balance', 0);
        $lamports = (int) dig($r, 'result.value', 0);
        return [
            'ok' => true,
            'address' => $kp['pubkey'],
            'cluster' => Solana::anchorCluster(),
            'sol' => $lamports / 1e9,
            'funded' => $lamports >= 10000,
            'rpc_ok' => $r['ok'],
            'signers' => self::knownSigners(),
            'explorer' => Solana::explorerAddr($kp['pubkey'], Solana::anchorCluster()),
        ];
    }

    // Canonical content: what the receipt commits to.
    public static function canonical(array $rep): string
    {
        $ev = [];
        foreach ($rep['evidence'] as $e) {
            $ev[] = [$e['id'], $e['label'], is_scalar($e['value']) ? (string) $e['value'] : json_enc($e['value']), $e['unit'], $e['call'], $e['path'], $e['formula']];
        }
        $calls = [];
        foreach ($rep['calls'] as $c) {
            $calls[] = [$c['id'], $c['source'], $c['url'], $c['status'], $c['fetched_at']];
        }
        $checks = [];
        foreach ($rep['checks'] as $c) {
            $checks[] = [$c['key'], $c['status'], $c['detail']];
        }
        $secs = [];
        foreach ($rep['sections'] as $s) {
            $secs[] = [$s['title'], $s['md']];
        }
        $subject = isset($rep['subject']['mint']) && $rep['subject']['mint'] ? $rep['subject']['mint'] : (isset($rep['subject']['address']) ? $rep['subject']['address'] : '');
        return json_enc([
            'v' => 1,
            'id' => $rep['id'],
            'kind' => $rep['kind'],
            'created_at' => $rep['created_at'],
            'subject' => $subject,
            'summary' => $rep['summary'],
            'note' => isset($rep['note']) ? $rep['note'] : null,
            'sections' => $secs,
            'checks' => $checks,
            'evidence' => $ev,
            'calls' => $calls,
        ]);
    }

    public static function hash(array $rep): string
    {
        return hash('sha256', self::canonical($rep));
    }

    public static function memo(string $id, string $hash): string
    {
        return self::PREFIX . $id . ':' . $hash;
    }

    public static function send(string $id, string $hash): array
    {
        $kp = self::keypair();
        if (!$kp) {
            return ['ok' => false, 'status' => 'disabled', 'error' => 'No agent key available.'];
        }
        $sol = self::client();
        $bh = $sol->rpc('getLatestBlockhash', [['commitment' => 'finalized']], 'blockhash');
        if (!$bh['ok']) {
            return ['ok' => false, 'status' => 'error', 'error' => 'Could not fetch a blockhash: ' . $bh['error']];
        }
        $tx = Solana::memoTx($kp['secret'], dig($bh, 'result.value.blockhash'), self::memo($id, $hash));
        $send = $sol->rpc('sendTransaction', [$tx['tx'], ['encoding' => 'base64', 'preflightCommitment' => 'confirmed']], 'sendTransaction');
        if (!$send['ok']) {
            $err = (string) $send['error'];
            $unfunded = stripos($err, 'no record of a prior credit') !== false || stripos($err, 'insufficient') !== false
                || stripos($err, 'InvalidAccountForFee') !== false || stripos($err, 'may not be used to pay') !== false;
            return ['ok' => false, 'status' => $unfunded ? 'unfunded' : 'error', 'error' => $unfunded ? 'The agent wallet ' . $kp['pubkey'] . ' has no SOL on ' . Solana::anchorCluster() . ' to pay the fee.' : $err];
        }
        return ['ok' => true, 'status' => 'sent', 'signature' => $send['result'], 'cluster' => Solana::anchorCluster(), 'signer' => $kp['pubkey']];
    }

    // Fetch a receipt from the chain and compare it with the stored report.
    public static function verify(string $sig): array
    {
        if (!preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $sig)) {
            return ['ok' => false, 'error' => 'That is not a Solana transaction signature.'];
        }
        $row = Db::one('SELECT id, anchor_cluster FROM runs WHERE anchor_sig = ?', [$sig]);
        $cluster = $row && $row['anchor_cluster'] ? $row['anchor_cluster'] : Solana::anchorCluster();
        $url = $cluster === Solana::anchorCluster() ? Solana::anchorUrl() : ($cluster === 'mainnet-beta' ? Solana::mainnetUrl() : 'https://api.' . $cluster . '.solana.com');
        $sol = new Solana(null, $url, $cluster);
        $tx = $sol->rpc('getTransaction', [$sig, ['encoding' => 'jsonParsed', 'maxSupportedTransactionVersion' => 0, 'commitment' => 'confirmed']], 'getTransaction');
        if (!$tx['ok']) {
            return ['ok' => false, 'error' => 'RPC error: ' . $tx['error'], 'cluster' => $cluster];
        }
        if ($tx['result'] === null) {
            return ['ok' => false, 'pending' => true, 'error' => 'The transaction is not confirmed on ' . $cluster . ' yet. Try again in a few seconds.', 'cluster' => $cluster];
        }
        $memo = null;
        foreach ((array) dig($tx['result'], 'transaction.message.instructions', []) as $ix) {
            if ((isset($ix['programId']) && $ix['programId'] === Solana::MEMO) || (isset($ix['program']) && $ix['program'] === 'spl-memo')) {
                $memo = is_string(isset($ix['parsed']) ? $ix['parsed'] : null) ? $ix['parsed'] : null;
            }
        }
        $signer = null;
        foreach ((array) dig($tx['result'], 'transaction.message.accountKeys', []) as $k) {
            if (!empty($k['signer'])) {
                $signer = $k['pubkey'];
                break;
            }
        }
        $out = [
            'ok' => true,
            'signature' => $sig,
            'cluster' => $cluster,
            'slot' => dig($tx['result'], 'slot'),
            'block_time' => dig($tx['result'], 'blockTime'),
            'signer' => $signer,
            'memo' => $memo,
            'explorer' => Solana::explorerTx($sig, $cluster),
            'match' => false,
        ];
        if (!$memo || strpos($memo, self::PREFIX) !== 0) {
            $out['reason'] = 'The transaction has no Proofhound memo.';
            return $out;
        }
        $parts = explode(':', substr($memo, strlen(self::PREFIX)));
        $out['report_id'] = $parts[0];
        $out['memo_hash'] = isset($parts[1]) ? $parts[1] : '';
        $rep = Store::report($parts[0]);
        if (!$rep) {
            $out['reason'] = 'No report with ID ' . $parts[0] . ' is stored on this server.';
            return $out;
        }
        $out['computed_hash'] = self::hash($rep);
        $out['match'] = hash_equals($out['computed_hash'], $out['memo_hash']);
        $kp = self::keypair();
        $out['agent_signer_current'] = $kp && $signer === $kp['pubkey'];
        $out['agent_signer'] = $out['agent_signer_current'] || in_array($signer, array_column(self::knownSigners(), 'pubkey'), true);
        $out['canonical'] = '/r/' . $parts[0] . '/canonical';
        $out['reason'] = $out['match'] ? 'The stored report hashes to the value written on chain. It has not been edited since.' : 'The stored report does not match the hash on chain. It changed after it was anchored.';
        return $out;
    }
}
