<?php
namespace Proofhound;

// Solana JSON-RPC client, mint security analysis and a dependency-free
// Memo transaction builder (legacy message, ed25519 via libsodium).
class Solana
{
    const TOKEN = 'TokenkegQfeZyiNwAJbNbGKPFXCWuBvf9Ss623VQ5DA';
    const TOKEN_2022 = 'TokenzQdBNbLqP5VEhdkAS6EPFLC1PHnBqCXEpPxuEb';
    const SYSTEM = '11111111111111111111111111111111';
    const MEMO = 'MemoSq4gqABAXKb96qnH8TysNcWxMyWCqXgDLGmfcHr';
    const WSOL = 'So11111111111111111111111111111111111111112';
    const USDC = 'EPjFWdd5AufqSSqeM2qN1xzybapC8G4wEGGkZwyTDt1v';
    const USDT = 'Es9vMFrzaCERmJfrF4H2FYD4KCoNkY11McCe8BenwNYB';

    private $ledger;
    private $url;
    private $cluster;

    public function __construct($ledger = null, $url = null, string $cluster = 'mainnet-beta')
    {
        $this->ledger = $ledger;
        $this->url = $url ?: self::mainnetUrl();
        $this->cluster = $cluster;
    }

    public static function mainnetUrl(): string
    {
        $helius = env('HELIUS_API_KEY');
        if ($helius) {
            return 'https://mainnet.helius-rpc.com/?api-key=' . rawurlencode($helius);
        }
        return env('SOLANA_RPC_URL', 'https://api.mainnet-beta.solana.com');
    }

    public static function anchorCluster(): string
    {
        $c = env('ANCHOR_CLUSTER', 'devnet');
        return in_array($c, ['devnet', 'testnet', 'mainnet-beta'], true) ? $c : 'devnet';
    }

    public static function anchorUrl(): string
    {
        $c = self::anchorCluster();
        if ($c === 'mainnet-beta') {
            return env('ANCHOR_RPC_URL', self::mainnetUrl());
        }
        if (env('HELIUS_API_KEY') && $c === 'devnet' && !env('ANCHOR_RPC_URL')) {
            return 'https://devnet.helius-rpc.com/?api-key=' . rawurlencode(env('HELIUS_API_KEY'));
        }
        return env('ANCHOR_RPC_URL', 'https://api.' . $c . '.solana.com');
    }

    // Host only, so an RPC key in the query string never reaches the page.
    public static function publicHost(string $url): string
    {
        $p = parse_url($url);
        return (isset($p['scheme']) ? $p['scheme'] : 'https') . '://' . (isset($p['host']) ? $p['host'] : 'rpc');
    }

    public static function explorerTx(string $sig, string $cluster): string
    {
        return 'https://explorer.solana.com/tx/' . $sig . ($cluster === 'mainnet-beta' ? '' : '?cluster=' . $cluster);
    }

    public static function explorerAddr(string $addr, string $cluster = 'mainnet-beta'): string
    {
        return 'https://explorer.solana.com/address/' . $addr . ($cluster === 'mainnet-beta' ? '' : '?cluster=' . $cluster);
    }

    // $specs: key => ['method' => ..., 'params' => [...], 'label' => ..., 'ttl' => seconds]
    public function batch(array $specs): array
    {
        $results = [];
        $pending = [];
        $bodies = [];
        foreach ($specs as $k => $s) {
            $body = json_enc(['jsonrpc' => '2.0', 'id' => 1, 'method' => $s['method'], 'params' => isset($s['params']) ? $s['params'] : []]);
            $bodies[$k] = $body;
            $ttl = isset($s['ttl']) ? (int) $s['ttl'] : 0;
            if ($ttl > 0) {
                $hit = Cache::get('rpc:' . $this->cluster . ':' . $body);
                if ($hit) {
                    $results[$k] = $this->finish($s, $hit['body'], 200, 0, $hit['fetched_at'], true, null);
                    continue;
                }
            }
            $pending[$k] = ['method' => 'POST', 'url' => $this->url, 'headers' => ['Content-Type: application/json'], 'body' => $body, 'timeout' => 20];
        }
        if ($pending) {
            $resp = Http::multi($pending);
            $retry = [];
            foreach ($resp as $k => $r) {
                if ($r['status'] === 429 || $r['status'] === 0 || $r['status'] >= 500) {
                    $retry[$k] = $pending[$k];
                }
            }
            if ($retry) {
                usleep(900000);
                foreach (Http::multi($retry) as $k => $r) {
                    $resp[$k] = $r;
                }
            }
            foreach ($resp as $k => $r) {
                $s = $specs[$k];
                $ttl = isset($s['ttl']) ? (int) $s['ttl'] : 0;
                $json = json_decode($r['body'], true);
                if ($ttl > 0 && $r['status'] === 200 && is_array($json) && array_key_exists('result', $json)) {
                    Cache::put('rpc:' . $this->cluster . ':' . $bodies[$k], 200, $r['body'], $ttl);
                }
                $results[$k] = $this->finish($s, $r['body'], $r['status'], $r['ms'], microtime(true), false, $r['error']);
            }
        }
        $ordered = [];
        foreach ($specs as $k => $s) {
            $ordered[$k] = $results[$k];
        }
        return $ordered;
    }

    public function rpc(string $method, array $params = [], string $label = '', int $ttl = 0): array
    {
        $r = $this->batch(['x' => ['method' => $method, 'params' => $params, 'label' => $label ?: $method, 'ttl' => $ttl]]);
        return $r['x'];
    }

    private function finish(array $s, string $body, int $status, int $ms, float $fetchedAt, bool $cached, $error): array
    {
        $json = json_decode($body, true);
        $ok = $status === 200 && is_array($json) && array_key_exists('result', $json);
        $err = null;
        if (!$ok) {
            $err = $error ?: (is_array($json) && isset($json['error']['message']) ? $json['error']['message'] : 'HTTP ' . $status);
        }
        $call = null;
        if ($this->ledger && (!isset($s['record']) || $s['record'])) {
            $call = $this->ledger->addCall([
                'source' => 'solana-rpc',
                'label' => isset($s['label']) ? $s['label'] : $s['method'],
                'method' => 'POST',
                'endpoint' => $s['method'],
                'url' => self::publicHost($this->url) . ' (' . $this->cluster . ')',
                'docs' => isset($s['docs']) ? $s['docs'] : 'https://solana.com/docs/rpc/http/' . strtolower($s['method']),
                'status' => $status,
                'ok' => $ok,
                'error' => $err,
                'ms' => $ms,
                'cached' => $cached,
                'fetched_at' => iso_time((int) $fetchedAt),
                'age' => $cached ? max(0, (int) (microtime(true) - $fetchedAt)) : 0,
                'params' => isset($s['params']) ? $s['params'] : [],
            ], $ok ? $json['result'] : ['error' => $err]);
        }
        return ['ok' => $ok, 'result' => $ok ? $json['result'] : null, 'call' => $call, 'error' => $err];
    }

    // ---- Before a wallet signs ----

    // Runs a transaction built for a person's wallet through Solana's simulation first. A wallet such as Phantom
    // reports a transaction that would fail only as "Unexpected error", so the reason is found here instead.
    // Returns null when it would go through, or when the simulation itself could not run (that says nothing
    // about the trade); otherwise a sentence the person can act on.
    public static function preflight(string $txB64)
    {
        $sol = new Solana(null);
        $r = $sol->rpc('simulateTransaction', [$txB64, ['encoding' => 'base64', 'sigVerify' => false, 'replaceRecentBlockhash' => true, 'commitment' => 'processed']], 'Test run before signing');
        if (!$r['ok']) {
            return null;
        }
        $v = (array) dig($r['result'], 'value', []);
        $err = isset($v['err']) ? $v['err'] : null;
        if ($err === null) {
            return null;
        }
        return self::txError($err, (array) (isset($v['logs']) ? $v['logs'] : []));
    }

    // A failed transaction, from simulateTransaction's err and logs or from sendTransaction's message, in plain words.
    public static function txError($err, array $logs = []): string
    {
        $raw = is_string($err) ? $err : json_enc($err);
        $logText = implode("\n", array_slice($logs, -12));
        if (preg_match('/AccountNotFound|InvalidAccountForFee|no record of a prior credit/i', $raw)) {
            return 'This wallet has no SOL yet. Send some SOL to it first; nothing was sent.';
        }
        if (preg_match('/InsufficientFundsForFee|InsufficientFundsForRent|insufficient (funds|lamports)|pay transaction fees/i', $raw . ' ' . $logText)) {
            return 'This wallet has too little SOL for this trade and its network fee. Add some SOL or trade a smaller amount; nothing was sent.';
        }
        if (preg_match('/BlockhashNotFound|Blockhash not found|block height exceeded/i', $raw)) {
            return 'The quote expired before it was signed. Check the trade again and approve it within a minute; nothing was sent.';
        }
        if (preg_match('/"Custom":6001\b|0x1771|SlippageToleranceExceeded|slippage/i', $raw . ' ' . $logText)) {
            return 'The price moved more than the allowed amount before the trade could go through. Check it again for a fresh price; nothing was sent.';
        }
        if (preg_match('/"Custom":1\b|insufficient funds/i', $raw . ' ' . $logText)) {
            return 'This wallet does not hold enough of what it is selling for this trade, plus the network fee. Trade a smaller amount; nothing was sent.';
        }
        // The error's name only, without its numbers: this sentence also lands in reports, where every figure must be traced.
        $name = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z]+/', ' ', $raw)));
        return 'Solana\'s test run of this trade failed' . ($name !== '' ? ' (' . mb_substr($name, 0, 60) . ')' : '') . ', so it was not sent to your wallet. Check it again in a minute.';
    }

    // ---- Mint security ----

    // $value: result.value of getAccountInfo(jsonParsed) or an entry of getMultipleAccounts.
    public static function analyzeMint($value): array
    {
        if (!is_array($value)) {
            return ['exists' => false, 'is_mint' => false];
        }
        $owner = isset($value['owner']) ? $value['owner'] : null;
        $parsed = dig($value, 'data.parsed');
        if (!is_array($parsed) || (isset($parsed['type']) ? $parsed['type'] : '') !== 'mint') {
            return ['exists' => true, 'is_mint' => false, 'owner' => $owner];
        }
        $info = isset($parsed['info']) ? $parsed['info'] : [];
        $program = $owner === self::TOKEN_2022 ? 'Token-2022' : ($owner === self::TOKEN ? 'SPL Token' : 'Unknown program');
        $ext = [];
        foreach ((isset($info['extensions']) ? $info['extensions'] : []) as $x) {
            if (isset($x['extension'])) {
                $ext[$x['extension']] = isset($x['state']) ? $x['state'] : [];
            }
        }
        $risks = [];
        if (isset($ext['permanentDelegate']) && !empty($ext['permanentDelegate']['delegate'])) {
            $risks[] = ['key' => 'permanentDelegate', 'level' => 'fail', 'text' => 'A built-in rule (permanent delegate) lets someone move or destroy tokens in any wallet, including yours.'];
        }
        if (isset($ext['transferFeeConfig'])) {
            $bps = (int) dig($ext['transferFeeConfig'], 'newerTransferFee.transferFeeBasisPoints', 0);
            if ($bps > 0) {
                $risks[] = ['key' => 'transferFee', 'level' => $bps >= 500 ? 'fail' : 'warn', 'text' => 'Every time the token moves, a fee goes to its creator.', 'bps' => $bps];
            }
        }
        if (isset($ext['transferHook']) && !empty($ext['transferHook']['programId'])) {
            $risks[] = ['key' => 'transferHook', 'level' => 'warn', 'text' => 'Every transfer runs an outside program that can block it.'];
        }
        if (isset($ext['defaultAccountState']) && dig($ext['defaultAccountState'], 'accountState') === 'frozen') {
            $risks[] = ['key' => 'defaultFrozen', 'level' => 'fail', 'text' => 'New holders start with their tokens frozen.'];
        }
        if (isset($ext['nonTransferable'])) {
            $risks[] = ['key' => 'nonTransferable', 'level' => 'fail', 'text' => 'The token cannot be sent or sold.'];
        }
        if (isset($ext['pausableConfig'])) {
            $paused = (bool) dig($ext['pausableConfig'], 'paused', false);
            $risks[] = ['key' => 'pausable', 'level' => $paused ? 'fail' : 'warn', 'text' => $paused ? 'All transfers are paused right now, so nobody can sell.' : 'The creator can pause all transfers at any time.'];
        }
        $supply = num(isset($info['supply']) ? $info['supply'] : null);
        $dec = (int) (isset($info['decimals']) ? $info['decimals'] : 0);
        return [
            'exists' => true,
            'is_mint' => true,
            'owner' => $owner,
            'program' => $program,
            'mint_authority' => isset($info['mintAuthority']) ? $info['mintAuthority'] : null,
            'freeze_authority' => isset($info['freezeAuthority']) ? $info['freezeAuthority'] : null,
            'decimals' => $dec,
            'supply' => $supply !== null ? $supply / pow(10, $dec) : null,
            'extensions' => array_keys($ext),
            'risks' => $risks,
        ];
    }

    // ---- Memo transactions (the agent's onchain receipts) ----

    public static function compactU16(int $n): string
    {
        $out = '';
        do {
            $b = $n & 0x7f;
            $n >>= 7;
            if ($n) {
                $b |= 0x80;
            }
            $out .= chr($b);
        } while ($n);
        return $out;
    }

    // Builds and signs a one-instruction Memo v2 transaction. The payer is passed as the
    // memo's signer account, so the memo is attributable to the agent's key.
    public static function memoTx(string $secret64, string $blockhash, string $memo): array
    {
        $pub = substr($secret64, 32, 32);
        $msg = chr(1) . chr(0) . chr(1)
            . self::compactU16(2) . $pub . b58_decode(self::MEMO)
            . b58_decode($blockhash)
            . self::compactU16(1)
            . chr(1) . self::compactU16(1) . chr(0)
            . self::compactU16(strlen($memo)) . $memo;
        $sig = sodium_crypto_sign_detached($msg, $secret64);
        return [
            'tx' => base64_encode(self::compactU16(1) . $sig . $msg),
            'signature' => b58_encode($sig),
        ];
    }

    // General legacy message compiler. $ixs: [['program' => b58, 'keys' => [[b58, isSigner, isWritable], ...], 'data' => bytes], ...]
    public static function compileLegacy(array $ixs, string $feePayer, string $blockhash): string
    {
        $metas = [];
        $order = [];
        $add = function ($k, $s, $w) use (&$metas, &$order) {
            if (!isset($metas[$k])) {
                $metas[$k] = [(bool) $s, (bool) $w];
                $order[] = $k;
            } else {
                $metas[$k][0] = $metas[$k][0] || $s;
                $metas[$k][1] = $metas[$k][1] || $w;
            }
        };
        $add($feePayer, true, true);
        foreach ($ixs as $ix) {
            foreach ($ix['keys'] as $k) {
                $add($k[0], $k[1], $k[2]);
            }
            $add($ix['program'], false, false);
        }
        $g = [[], [], [], []];
        foreach ($order as $k) {
            list($sg, $w) = $metas[$k];
            $g[$sg ? ($w ? 0 : 1) : ($w ? 2 : 3)][] = $k;
        }
        $keys = array_merge($g[0], $g[1], $g[2], $g[3]);
        $pos = array_flip($keys);
        $msg = chr(count($g[0]) + count($g[1])) . chr(count($g[1])) . chr(count($g[3])) . self::compactU16(count($keys));
        foreach ($keys as $k) {
            $msg .= b58_decode($k);
        }
        $msg .= b58_decode($blockhash) . self::compactU16(count($ixs));
        foreach ($ixs as $ix) {
            $msg .= chr($pos[$ix['program']]) . self::compactU16(count($ix['keys']));
            foreach ($ix['keys'] as $k) {
                $msg .= chr($pos[$k[0]]);
            }
            $msg .= self::compactU16(strlen($ix['data'])) . $ix['data'];
        }
        return $msg;
    }

    // Wraps a message with signatures: secrets sign in order, missing signers get zero placeholders.
    public static function wrapMessage(string $msg, array $secrets = []): string
    {
        $n = ord($msg[0]);
        $sigs = '';
        for ($i = 0; $i < $n; $i++) {
            $sigs .= isset($secrets[$i]) ? sodium_crypto_sign_detached($msg, $secrets[$i]) : str_repeat("\0", 64);
        }
        return base64_encode(self::compactU16($n) . $sigs . $msg);
    }

    // Accepts base58 (64 bytes, Phantom export) or a JSON byte array (solana-keygen file).
    public static function parseSecret($s)
    {
        if (!$s) {
            return null;
        }
        $s = trim($s);
        if ($s !== '' && $s[0] === '[') {
            $arr = json_decode($s, true);
            if (!is_array($arr) || count($arr) !== 64) {
                return null;
            }
            $raw = '';
            foreach ($arr as $b) {
                $raw .= chr((int) $b & 0xff);
            }
            return $raw;
        }
        $raw = b58_decode($s);
        return ($raw !== null && strlen($raw) === 64) ? $raw : null;
    }
}
