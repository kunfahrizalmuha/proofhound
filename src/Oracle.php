<?php
namespace Proofhound;

// A signed price for other agents. Proofhound reads a price from CoinGecko, writes it as a canonical statement and
// signs the exact message bytes with its agent key (ed25519, the same key that signs report receipts). Anyone can
// check the signature against the agent's public key, offline or on Solana with the Ed25519 signature program.
//
// What it signs is only what it builds itself from CoinGecko's answer: the asset, the price, the endpoint and the
// times. Nothing a caller sends is ever signed. The message starts with the domain "proofhound:oracle:v1", so a
// signed price can never be mistaken for a receipt memo ("proofhound:v1:...") or the other way round.
class Oracle
{
    const DOMAIN = 'proofhound:oracle:v1';
    const TTL = 300; // seconds a statement is meant to be used for
    const ED25519_PROGRAM = 'Ed25519SigVerify111111111111111111111111111';
    // The statement's fields, in the order they are written into the signed message.
    const FIELDS = ['v', 'domain', 'asset_type', 'asset', 'price_usd', 'liquidity_usd', 'source', 'endpoint', 'fetched_at', 'expires_at'];
    // A token whose pools hold less than this (US dollars) has a price that is too easy to move to sign.
    const MIN_LIQ = 10000;

    // The exact bytes that are signed: the domain on its own line, then the fields in a fixed order as JSON.
    // A verifier rebuilds this from the statement, so key order or spacing in what a client sends does not matter.
    public static function message(array $st): string
    {
        $o = [];
        foreach (self::FIELDS as $k) {
            $v = isset($st[$k]) ? $st[$k] : null;
            $o[$k] = in_array($k, ['v', 'fetched_at', 'expires_at'], true) ? (int) $v : (string) $v;
        }
        return self::DOMAIN . "\n" . json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // A decimal string with no exponent, so every verifier reads the same digits.
    public static function priceString(float $p): string
    {
        $s = rtrim(rtrim(number_format($p, 18, '.', ''), '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    // Reads the price and signs it. $mint: a Solana mint; otherwise $coin: a CoinGecko coin ID or a ticker.
    public static function quote(string $mint = '', string $coin = ''): array
    {
        $kp = Anchor::keypair();
        if (!$kp) {
            return ['ok' => false, 'error' => 'This server has no agent key to sign with.'];
        }
        $cg = new CoinGecko(null);
        $mint = trim($mint);
        $coin = strtolower(trim(preg_replace('/^\$/', '', $coin)));
        if ($mint !== '') {
            if (!is_sol_address($mint)) {
                return ['ok' => false, 'error' => 'mint must be a Solana token address.'];
            }
            $spec = CoinGecko::sOnchainPrice([$mint]);
            $r = $cg->get($spec);
            $price = $r['ok'] ? num(dig($r['json'], 'data.attributes.token_prices.' . $mint)) : null;
            if ($price === null) {
                return ['ok' => false, 'error' => $r['ok'] ? 'CoinGecko has no onchain price for this token.' : 'CoinGecko did not answer: ' . $r['error']];
            }
            // A thin pool's price can be pushed anywhere with a small trade, so it is never signed.
            $liq = num(dig($r['json'], 'data.attributes.total_reserve_in_usd.' . $mint));
            if ($liq === null || $liq < self::MIN_LIQ) {
                return ['ok' => false, 'error' => 'This token\'s trading pools hold less than ' . number_format(self::MIN_LIQ) . ' USD (or CoinGecko reports none), so its price is too easy to move to sign.'];
            }
            $assetType = 'solana_mint';
            $asset = $mint;
            $endpoint = '/onchain/simple/networks/solana/token_price/' . $mint;
        } else {
            if ($coin === '' || !preg_match('/^[a-z0-9][a-z0-9.\-]{0,79}$/', $coin)) {
                return ['ok' => false, 'error' => 'Pass mint=<Solana token address> or coin=<CoinGecko coin ID or ticker>.'];
            }
            $id = self::coinId($cg, $coin);
            if ($id === null) {
                return ['ok' => false, 'error' => 'CoinGecko knows no coin "' . $coin . '". Use its CoinGecko ID, for example solana.'];
            }
            $r = $cg->get(CoinGecko::sSimplePrice([$id]));
            $price = $r['ok'] ? num(dig($r['json'], $id . '.usd')) : null;
            if ($price === null) {
                return ['ok' => false, 'error' => $r['ok'] ? 'CoinGecko has no price for ' . $id . '.' : 'CoinGecko did not answer: ' . $r['error']];
            }
            $assetType = 'coingecko_coin';
            $asset = $id;
            $liq = null;
            $endpoint = '/simple/price?ids=' . $id . '&vs_currencies=usd';
        }
        if ($price <= 0 || self::priceString((float) $price) === '0') {
            return ['ok' => false, 'error' => 'The price is zero or too small to write, so it is not signed.'];
        }
        $now = time();
        $st = [
            'v' => 1,
            'domain' => self::DOMAIN,
            'asset_type' => $assetType,
            'asset' => $asset,
            'price_usd' => self::priceString((float) $price),
            'liquidity_usd' => $liq === null ? '' : number_format((float) $liq, 2, '.', ''),
            'source' => 'coingecko',
            'endpoint' => $endpoint,
            'fetched_at' => $now,
            'expires_at' => $now + self::TTL,
        ];
        $msg = self::message($st);
        $sig = sodium_crypto_sign_detached($msg, $kp['secret']);
        return [
            'ok' => true,
            'statement' => $st,
            'message' => $msg,
            'signature' => b58_encode($sig),
            'signer' => $kp['pubkey'],
            'solana_ed25519_instruction' => self::ed25519Instruction(b58_decode($kp['pubkey']), $sig, $msg),
            'verify' => base_url() . '/api/oracle/verify',
            'docs' => base_url() . '/oracle',
        ];
    }

    // A ticker or an ID to a CoinGecko coin ID: an exact ID first, then the largest coin with that symbol.
    private static function coinId(CoinGecko $cg, string $q)
    {
        $s = $cg->get(CoinGecko::sSearch($q));
        if (!$s['ok']) {
            return null;
        }
        $coins = (array) dig($s['json'], 'coins', []);
        foreach ($coins as $c) {
            if (isset($c['id']) && strtolower((string) $c['id']) === $q) {
                return (string) $c['id'];
            }
        }
        $best = null;
        foreach ($coins as $c) {
            if (isset($c['symbol']) && strtolower((string) $c['symbol']) === $q) {
                $rank = !empty($c['market_cap_rank']) ? (int) $c['market_cap_rank'] : PHP_INT_MAX;
                if ($best === null || $rank < $best[0]) {
                    $best = [$rank, (string) $c['id']];
                }
            }
        }
        return $best ? $best[1] : null;
    }

    // Checks a statement and its signature against this server's agent key. Returns valid, and why not.
    public static function verify($st, string $signature): array
    {
        $kp = Anchor::keypair();
        if (!$kp) {
            return ['ok' => false, 'valid' => false, 'reason' => 'This server has no agent key.'];
        }
        if (!is_array($st)) {
            return ['ok' => true, 'valid' => false, 'reason' => 'statement must be the JSON object the oracle returned.'];
        }
        foreach (self::FIELDS as $k) {
            if (!array_key_exists($k, $st)) {
                return ['ok' => true, 'valid' => false, 'reason' => 'The statement has no ' . $k . ' field.'];
            }
        }
        if ((string) $st['domain'] !== self::DOMAIN) {
            return ['ok' => true, 'valid' => false, 'reason' => 'The domain is not ' . self::DOMAIN . '.'];
        }
        // Exact types, so a statement is valid only in the form the oracle wrote it.
        foreach (self::FIELDS as $k) {
            $isInt = in_array($k, ['v', 'fetched_at', 'expires_at'], true);
            if ($isInt ? !is_int($st[$k]) : !is_string($st[$k])) {
                return ['ok' => true, 'valid' => false, 'reason' => $k . ' must be ' . ($isInt ? 'a whole number' : 'a string') . ', as the oracle wrote it.'];
            }
        }
        if ($st['v'] !== 1 || !preg_match('/^(?:0|[1-9]\d*)(?:\.\d+)?$/', $st['price_usd']) || !preg_match('/^(?:(?:0|[1-9]\d*)(?:\.\d+)?)?$/', $st['liquidity_usd'])) {
            return ['ok' => true, 'valid' => false, 'reason' => 'v must be 1, and price_usd and liquidity_usd plain decimal strings.'];
        }
        $signature = trim($signature);
        $sig = preg_match('/^[1-9A-HJ-NP-Za-km-z]{80,90}$/', $signature) ? b58_decode($signature) : null;
        if ($sig === false || $sig === null || strlen((string) $sig) !== 64) {
            return ['ok' => true, 'valid' => false, 'reason' => 'signature must be a base58 ed25519 signature (64 bytes).'];
        }
        $good = sodium_crypto_sign_verify_detached($sig, self::message($st), b58_decode($kp['pubkey']));
        $expired = time() > (int) $st['expires_at'];
        return [
            'ok' => true,
            'valid' => $good,
            'signature_ok' => $good,
            'signer' => $kp['pubkey'],
            'expired' => $expired,
            'reason' => !$good ? 'The signature does not match this statement: a field was changed, or another key signed it.' : ($expired ? 'Signed by Proofhound, but past expires_at: read a fresh price.' : 'Signed by Proofhound and still fresh.'),
        ];
    }

    // The instruction a Solana transaction carries so the Ed25519 signature program checks the signature on chain.
    // Data layout (what the native program reads):
    //   u8  number of signatures (1)
    //   u8  padding (0)
    //   then one 14-byte offsets record, little-endian u16 each:
    //     signature_offset, signature_instruction_index, public_key_offset, public_key_instruction_index,
    //     message_data_offset, message_data_size, message_instruction_index
    //   an instruction index of 0xFFFF means "in this same instruction's data"
    //   then the public key (32 bytes, offset 16), the signature (64 bytes, offset 48) and the message (offset 112).
    // The instruction has no accounts. A program that wants the price reads the instructions sysvar, finds this
    // instruction, and checks that its public key is Proofhound's agent key and its message is the statement it trusts.
    public static function ed25519Instruction(string $pubkey, string $sig, string $msg): array
    {
        $pkOff = 16;
        $sigOff = $pkOff + 32;
        $msgOff = $sigOff + 64;
        $data = pack('CC', 1, 0) . pack('v7', $sigOff, 0xFFFF, $pkOff, 0xFFFF, $msgOff, strlen($msg), 0xFFFF) . $pubkey . $sig . $msg;
        return ['program_id' => self::ED25519_PROGRAM, 'accounts' => [], 'data_base64' => base64_encode($data), 'data_bytes' => strlen($data)];
    }
}
