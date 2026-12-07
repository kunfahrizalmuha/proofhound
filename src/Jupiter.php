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
        for ($try = 0; $try < 2; $try++) {
            $r = Http::request('POST', self::base() . '/swap', $h, $body, 20);
            if ($r['status'] !== 0 && $r['status'] < 500) {
                break;
            }
            usleep(700000);
        }
        $js = json_decode((string) $r['body'], true);
        if ($r['status'] === 200 && !empty($js['swapTransaction'])) {
            return ['ok' => true, 'tx' => $js['swapTransaction'], 'last_valid' => isset($js['lastValidBlockHeight']) ? $js['lastValidBlockHeight'] : null];
        }
        return ['ok' => false, 'error' => is_array($js) && isset($js['error']) ? (string) $js['error'] : ($r['status'] === 0 ? 'no answer from Jupiter' : 'HTTP ' . $r['status'])];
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
        foreach (Http::multi($reqs) as $k => $r) {
            $json = json_decode($r['body'], true);
            $ok = $r['status'] === 200 && is_array($json) && isset($json['outAmount']);
            $err = $ok ? null : (is_array($json) && isset($json['error']) ? (string) $json['error'] : ($r['error'] ?: 'HTTP ' . $r['status']));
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
            $out[$k] = ['ok' => $ok, 'json' => $ok ? $json : null, 'call' => $call, 'error' => $err];
        }
        return $out;
    }
}
