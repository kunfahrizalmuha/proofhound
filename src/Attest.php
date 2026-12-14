<?php
namespace Proofhound;

// Onchain attestations through the Solana Attestation Service (SAS).
// The agent owns a credential ("proofhound") and a schema ("token-risk", v1).
// For every due-diligence report it writes one attestation per token per day
// that any program or bot can read without trusting this server:
//   mint (string), level (string), score (u8), figures (u16), traced (u16), report (string), hash (string)
class Attest
{
    const PROGRAM = '22zoJMtdu4tQc2PzL74ZUT7FrwgB1Udec8DdW4yw4BdG';
    const CREDENTIAL = 'proofhound';
    const SCHEMA = 'token-risk';
    const DESCRIPTION = 'Proofhound token risk verdict. Every figure in the linked report is traced to CoinGecko or Solana data.';
    // SAS data types: 12 String, 0 U8, 1 U16.
    const LAYOUT = [12, 12, 0, 1, 1, 12, 12];
    const FIELDS = ['mint', 'level', 'score', 'figures', 'traced', 'report', 'hash'];

    private static function str(string $s): string
    {
        return pack('V', strlen($s)) . $s;
    }

    public static function credentialPda(string $authority): string
    {
        return Pda::find(['credential', b58_decode($authority), self::CREDENTIAL], self::PROGRAM)[0];
    }

    public static function schemaPda(string $credential): string
    {
        return Pda::find(['schema', b58_decode($credential), self::SCHEMA, chr(1)], self::PROGRAM)[0];
    }

    public static function nonce(string $mint, string $date): string
    {
        return substr(hash('sha256', 'proofhound-verdict:' . $mint . ':' . $date, true), 0, 32);
    }

    public static function attestationPda(string $credential, string $schema, string $nonceRaw): string
    {
        return Pda::find(['attestation', b58_decode($credential), b58_decode($schema), $nonceRaw], self::PROGRAM)[0];
    }

    public static function ixCredential(string $payer, string $authority): array
    {
        return ['program' => self::PROGRAM, 'keys' => [[$payer, true, true], [self::credentialPda($authority), false, true], [$authority, true, false], [Solana::SYSTEM, false, false]],
            'data' => chr(0) . self::str(self::CREDENTIAL) . pack('V', 1) . b58_decode($authority)];
    }

    public static function ixSchema(string $payer, string $authority): array
    {
        $cred = self::credentialPda($authority);
        $fields = '';
        foreach (self::FIELDS as $f) {
            $fields .= self::str($f);
        }
        $layout = implode('', array_map('chr', self::LAYOUT));
        return ['program' => self::PROGRAM, 'keys' => [[$payer, true, true], [$authority, true, false], [$cred, false, false], [self::schemaPda($cred), false, true], [Solana::SYSTEM, false, false]],
            'data' => chr(1) . self::str(self::SCHEMA) . self::str(self::DESCRIPTION) . pack('V', strlen($layout)) . $layout . pack('V', count(self::FIELDS)) . $fields];
    }

    public static function encode(array $v): string
    {
        return self::str($v['mint']) . self::str($v['level']) . chr((int) clamp($v['score'], 0, 255))
            . pack('v', (int) clamp($v['figures'], 0, 65535)) . pack('v', (int) clamp($v['traced'], 0, 65535))
            . self::str($v['report']) . self::str($v['hash']);
    }

    public static function decode(string $d): array
    {
        $o = 0;
        $rs = function () use ($d, &$o) {
            $n = unpack('V', substr($d, $o, 4))[1];
            $s = substr($d, $o + 4, $n);
            $o += 4 + $n;
            return $s;
        };
        $mint = $rs();
        $level = $rs();
        $score = ord($d[$o]);
        $o += 1;
        $figures = unpack('v', substr($d, $o, 2))[1];
        $o += 2;
        $traced = unpack('v', substr($d, $o, 2))[1];
        $o += 2;
        return ['mint' => $mint, 'level' => $level, 'score' => $score, 'figures' => $figures, 'traced' => $traced, 'report' => $rs(), 'hash' => $rs()];
    }

    public static function ixAttestation(string $payer, string $authority, array $v, string $date): array
    {
        $cred = self::credentialPda($authority);
        $schema = self::schemaPda($cred);
        $nonce = self::nonce($v['mint'], $date);
        $expiry = strtotime($date . ' 00:00:00 UTC') + 8 * 86400;
        return ['program' => self::PROGRAM, 'keys' => [[$payer, true, true], [$authority, true, false], [$cred, false, false], [$schema, false, false], [self::attestationPda($cred, $schema, $nonce), false, true], [Solana::SYSTEM, false, false]],
            'data' => chr(6) . $nonce . pack('V', strlen($d = self::encode($v))) . $d . Pda::u64le($expiry)];
    }

    public static function verdictFrom(array $rep): array
    {
        return [
            'mint' => $rep['subject']['mint'],
            'level' => $rep['risk']['level'],
            'score' => (int) $rep['risk']['score'],
            'figures' => (int) $rep['grounding']['total'],
            'traced' => (int) $rep['grounding']['grounded'],
            'report' => $rep['id'],
            'hash' => $rep['hash'],
        ];
    }

    // Writes today's attestation for a due-diligence report, creating the credential and schema on first use.
    public static function attest(array $rep): array
    {
        if ($rep['kind'] !== 'token' || empty($rep['risk']['level']) || empty($rep['subject']['mint'])) {
            return ['ok' => false, 'status' => 'skipped'];
        }
        $kp = Anchor::keypair();
        if (!$kp || !function_exists('gmp_init')) {
            return ['ok' => false, 'status' => 'disabled', 'error' => 'Needs the agent key and the gmp extension.'];
        }
        $auth = $kp['pubkey'];
        $sol = Anchor::client();
        $date = gmdate('Y-m-d');
        $cred = self::credentialPda($auth);
        $schema = self::schemaPda($cred);
        $att = self::attestationPda($cred, $schema, self::nonce($rep['subject']['mint'], $date));
        $acc = $sol->rpc('getMultipleAccounts', [[$cred, $schema, $att], ['encoding' => 'base64', 'dataSlice' => ['offset' => 0, 'length' => 0]]], 'sas accounts');
        if (!$acc['ok']) {
            return ['ok' => false, 'status' => 'error', 'error' => $acc['error']];
        }
        $have = dig($acc, 'result.value', []);
        if (!empty($have[2])) {
            return ['ok' => true, 'status' => 'exists', 'attestation' => $att, 'cluster' => Solana::anchorCluster()];
        }
        // On mainnet each new attestation account costs rent in real SOL. A daily cap and a reserve keep the
        // agent wallet able to pay for receipts, which cost far less (one signature fee each).
        if (Solana::anchorCluster() === 'mainnet-beta') {
            $bal = $sol->rpc('getBalance', [$auth, ['commitment' => 'confirmed']], 'balance', 0);
            $reserve = (float) env('ANCHOR_RESERVE_SOL', 0.03);
            if (!$bal['ok'] || (int) dig($bal, 'result.value', 0) < ($reserve + 0.01) * 1e9) {
                return ['ok' => false, 'status' => 'skipped', 'error' => 'The agent wallet keeps ' . $reserve . ' SOL for receipts; no attestation today.'];
            }
            if (!Db::allowKey('attest-mainnet', (int) env('ATTEST_MAX_PER_DAY', 3), 86400)) {
                return ['ok' => false, 'status' => 'skipped', 'error' => 'Today\'s attestations on mainnet are done; the next one tomorrow.'];
            }
        }
        $ixs = [];
        if (empty($have[0])) {
            $ixs[] = self::ixCredential($auth, $auth);
        }
        if (empty($have[1])) {
            $ixs[] = self::ixSchema($auth, $auth);
        }
        $ixs[] = self::ixAttestation($auth, $auth, self::verdictFrom($rep), $date);
        $bh = $sol->rpc('getLatestBlockhash', [['commitment' => 'finalized']], 'blockhash');
        if (!$bh['ok']) {
            return ['ok' => false, 'status' => 'error', 'error' => $bh['error']];
        }
        $tx = Solana::wrapMessage(Solana::compileLegacy($ixs, $auth, dig($bh, 'result.value.blockhash')), [$kp['secret']]);
        $send = $sol->rpc('sendTransaction', [$tx, ['encoding' => 'base64', 'preflightCommitment' => 'confirmed']], 'sendTransaction');
        if (!$send['ok']) {
            $err = (string) $send['error'];
            $unfunded = stripos($err, 'prior credit') !== false || stripos($err, 'insufficient') !== false || stripos($err, 'may not be used to pay') !== false;
            return ['ok' => false, 'status' => $unfunded ? 'unfunded' : 'error', 'error' => $err];
        }
        return ['ok' => true, 'status' => 'sent', 'signature' => $send['result'], 'attestation' => $att, 'cluster' => Solana::anchorCluster()];
    }

    // Reads the latest attestation for a mint straight from the chain (today, then the previous 7 days).
    public static function read(string $mint): array
    {
        $kp = Anchor::keypair();
        if (!$kp || !function_exists('gmp_init')) {
            return ['ok' => false, 'error' => 'Attestations are not available on this server.'];
        }
        $cred = self::credentialPda($kp['pubkey']);
        $schema = self::schemaPda($cred);
        $addrs = [];
        for ($i = 0; $i < 8; $i++) {
            $date = gmdate('Y-m-d', time() - $i * 86400);
            $addrs[$date] = self::attestationPda($cred, $schema, self::nonce($mint, $date));
        }
        $acc = Anchor::client()->rpc('getMultipleAccounts', [array_values($addrs), ['encoding' => 'base64']], 'sas read');
        if (!$acc['ok']) {
            return ['ok' => false, 'error' => $acc['error']];
        }
        $i = 0;
        foreach ($addrs as $date => $a) {
            $v = dig($acc, 'result.value.' . $i++);
            if ($v) {
                $raw = base64_decode($v['data'][0]);
                // discriminator (1) + nonce (32) + credential (32) + schema (32) + data (u32 + bytes) + signer (32) + expiry (i64)
                $len = unpack('V', substr($raw, 97, 4))[1];
                $data = substr($raw, 101, $len);
                $signer = b58_encode(substr($raw, 101 + $len, 32));
                return ['ok' => true, 'found' => true, 'date' => $date, 'attestation' => $a, 'cluster' => Solana::anchorCluster(), 'signer' => $signer, 'credential' => $cred, 'schema' => $schema, 'verdict' => self::decode($data), 'explorer' => Solana::explorerAddr($a, Solana::anchorCluster())];
            }
        }
        return ['ok' => true, 'found' => false, 'credential' => $cred, 'schema' => $schema];
    }
}
