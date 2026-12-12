<?php
namespace Proofhound;

// Jupiter swap quotes. Used to check what a real buy or sell would execute
// at, against CoinGecko's onchain price.
class Jupiter
{
    private $ledger;

    public function __construct($ledger = null)
    {
        $this->ledger = $ledger;
    }

    public static function base(): string
    {
        if (env('JUPITER_API_KEY')) {
            return rtrim(env('JUPITER_API_BASE', 'https://api.jup.ag/swap/v1'), '/');
        }
        return rtrim(env('JUPITER_API_BASE', 'https://lite-api.jup.ag/swap/v1'), '/');
    }

    // Has Jupiter build the swap transaction for a wallet from a quote. Building signs and sends
    // nothing, so a dropped connection or a server error gets one more try.
    public static function swapTx(array $quote, string $user): array
    {
        $h = ['Content-Type: application/json', 'Accept: application/json'];
        if (env('JUPITER_API_KEY')) {
            $h[] = 'x-api-key: ' . env('JUPITER_API_KEY');
        }
        $body = json_enc(['quoteResponse' => $quote, 'userPublicKey' => $user, 'wrapAndUnwrapSol' => true, 'dynamicComputeUnitLimit' => true, 'prioritizationFeeLamports' => 'auto']);
        // Jupiter's free API answers 429 when it is busy; building is safe to repeat, so wait and try again.
        for ($try = 0; $try < 4; $try++) {
            $r = Http::request('POST', self::base() . '/swap', $h, $body, 20);
            if (!self::retryable($r['status'])) {
                break;
            }
            usleep(self::pause($try));
        }
        $js = json_decode((string) $r['body'], true);
        if ($r['status'] === 200 && !empty($js['swapTransaction'])) {
            return ['ok' => true, 'tx' => $js['swapTransaction'], 'last_valid' => isset($js['lastValidBlockHeight']) ? $js['lastValidBlockHeight'] : null];
        }
        return ['ok' => false, 'busy' => self::retryable($r['status']), 'error' => self::plainError($r['status'], is_array($js) && isset($js['error']) ? (string) $js['error'] : '')];
    }

    // swapTx for a person's own wallet: built, then tested on Solana, so a trade that would fail is explained here
    // and never reaches the wallet as a bare "Unexpected error".
    public static function swapFor(array $quote, string $user): array
    {
        $b = self::swapTx($quote, $user);
        if (!$b['ok']) {
            return $b;
        }
        $why = Solana::preflight($b['tx']);
        if ($why !== null) {
            return ['ok' => false, 'preflight' => true, 'error' => $why];
        }
        return $b;
    }

    // A status worth another try: no answer, rate limited, or a server error.
    public static function retryable(int $status): bool
    {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    // Microseconds to wait before try number $try + 1: 0.8 s, 1.6 s, 2.4 s.
    private static function pause(int $try): int
    {
        return 800000 * ($try + 1);
    }

    // What went wrong, in words a person can act on.
    public static function plainError(int $status, string $detail = ''): string
    {
        if ($status === 429) {
            return 'Jupiter is busy right now (too many requests). Try again in a few seconds';
        }
        if ($status === 0) {
            return 'Jupiter did not answer. Try again in a few seconds';
        }
        if ($status >= 500) {
            return 'Jupiter had a server error. Try again in a few seconds';
        }
        if ($detail !== '') {
            return preg_match('/could not find any route|no route|TOKEN_NOT_TRADABLE|not tradable/i', $detail) ? 'Jupiter has no route for this trade right now' : $detail;
        }
        return 'Jupiter answered HTTP ' . $status;
    }

    // $specs: key => ['in' => mint, 'out' => mint, 'amount' => raw integer string, 'label' => ...]
    public function quotes(array $specs): array
    {
        $reqs = [];
        foreach ($specs as $k => $s) {
            $url = self::base() . '/quote?' . http_build_query([
                'inputMint' => $s['in'],
                'outputMint' => $s['out'],
                'amount' => $s['amount'],
                'slippageBps' => isset($s['slippage']) ? $s['slippage'] : 100,
                'restrictIntermediateTokens' => 'true',
            ]);
            $h = ['Accept: application/json'];
            if (env('JUPITER_API_KEY')) {
                $h[] = 'x-api-key: ' . env('JUPITER_API_KEY');
            }
            $reqs[$k] = ['method' => 'GET', 'url' => $url, 'headers' => $h, 'timeout' => 12];
        }
        $out = [];
        if (!$reqs) {
            return $out;
        }
        $res = Http::multi($reqs);
        // Quotes that were rate limited or got no answer get up to two more tries, after a short wait.
        for ($try = 0; $try < 2; $try++) {
            $again = [];
            foreach ($res as $k => $r) {
                if (self::retryable((int) $r['status'])) {
                    $again[$k] = $reqs[$k];
                }
            }
            if (!$again) {
                break;
            }
            usleep(self::pause($try));
            foreach (Http::multi($again) as $k => $r) {
                $res[$k] = $r;
            }
        }
        foreach ($res as $k => $r) {
            $json = json_decode($r['body'], true);
            $ok = $r['status'] === 200 && is_array($json) && isset($json['outAmount']);
            $err = $ok ? null : self::plainError((int) $r['status'], is_array($json) && isset($json['error']) ? (string) $json['error'] : '');
            $call = null;
            if ($this->ledger) {
                $call = $this->ledger->addCall([
                    'source' => 'jupiter',
                    'label' => isset($specs[$k]['label']) ? $specs[$k]['label'] : 'Jupiter quote',
                    'method' => 'GET',
                    'endpoint' => '/quote',
                    'url' => $reqs[$k]['url'],
                    'docs' => 'https://dev.jup.ag/docs/swap/get-quote',
                    'status' => $r['status'],
                    'ok' => $ok,
                    'error' => $err,
                    'ms' => $r['ms'],
                    'cached' => false,
                    'fetched_at' => iso_time(),
                    'age' => 0,
                ], $ok ? $json : ['error' => $err]);
            }
            // busy: Jupiter was rate limited or did not answer, which says nothing about the token.
            $out[$k] = ['ok' => $ok, 'json' => $ok ? $json : null, 'call' => $call, 'error' => $err, 'busy' => !$ok && self::retryable((int) $r['status'])];
        }
        return $out;
    }
}
