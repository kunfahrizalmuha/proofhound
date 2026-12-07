<?php
namespace Proofhound;

// The visitor's account: a practice account (dry run, simulated balances, real quotes) or a mainnet
// wallet they connect or create in the browser. The server never sees a private key: mainnet
// swaps come back as unsigned transactions, and /api/tx/send only relays a signed one.
class AccountApi
{
    private static function json(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_enc($data);
    }

    // Opens a practice account on first use, under the same per-visitor limit as the Open button.
    private static function ensureAccount(string $client): bool
    {
        if (Demo::has($client)) {
            return true;
        }
        if (!Db::allow('demo-open', 5, 3600)) {
            self::json(['ok' => false, 'error' => 'Too many new practice accounts from your network. Try again later.'], 429);
            return false;
        }
        Demo::open($client);
        return true;
    }

    private static function input(): array
    {
        $in = json_decode((string) file_get_contents('php://input'), true);
        return is_array($in) ? $in : [];
    }

    public static function state(string $client): array
    {
        if (!Demo::has($client)) {
            return ['ok' => true, 'exists' => false, 'start' => ['sol' => (float) env('DEMO_START_SOL', Demo::START_SOL), 'usdc' => (float) env('DEMO_START_USDC', Demo::START_USDC)]];
        }
        $a = Demo::account($client);
        $runs = Db::all("SELECT id, title, created_at FROM runs WHERE kind = 'autopilot' AND query = ? ORDER BY created_at DESC LIMIT 6", ['autopilot ' . substr($client, 0, 12)]);
        return [
            'ok' => true, 'exists' => true,
            'account' => ['created_at' => (int) $a['created_at'], 'funded_sol' => (float) $a['funded_sol'], 'funded_usdc' => (float) $a['funded_usdc']],
            'portfolio' => Demo::portfolio($client),
            'history' => array_map(function ($t) {
                return ['at' => (int) $t['at'], 'kind' => $t['kind'], 'in' => $t['in_symbol'], 'in_amount' => $t['in_amount'] !== null ? (float) $t['in_amount'] : null, 'out' => $t['out_symbol'], 'out_amount' => $t['out_amount'] !== null ? (float) $t['out_amount'] : null, 'usd' => $t['usd'] !== null ? (float) $t['usd'] : null, 'run' => $t['run_id'], 'source' => $t['source'], 'note' => $t['note']];
            }, Demo::history($client, 25)),
            'mandate' => Demo::mandate($client),
            'autopilot_runs' => $runs,
            'autopilot_last' => (int) $a['autopilot_at'],
        ];
    }

    public static function handle(string $what, string $method, string $client): void
    {
        if ($what === 'wallet') {
            self::wallet();
            return;
        }
        if ($what === 'send') {
            self::send();
            return;
        }
        if (!$client) {
            self::json(['ok' => false, 'error' => 'Missing client ID. Reload the page.'], 400);
            return;
        }
        if ($what === '' && $method === 'GET') {
            self::json(self::state($client));
            return;
        }
        if ($method !== 'POST') {
            self::json(['ok' => false, 'error' => 'Use POST.'], 405);
            return;
        }
        $in = self::input();
        switch ($what) {
            case 'open':
                if (!Db::allow('demo-open', 5, 3600)) {
                    self::json(['ok' => false, 'error' => 'Too many new practice accounts from your network. Try again later.'], 429);
                    return;
                }
                Demo::open($client);
                self::json(self::state($client));
                return;
            case 'fund':
                if (!self::ensureAccount($client)) {
                    return;
                }
                if (!Db::allowKey('demo-fund:' . $client, 12, 3600)) {
                    self::json(['ok' => false, 'error' => 'Demo funds can be added a few times an hour. Try again later.'], 429);
                    return;
                }
                $asset = isset($in['asset']) && strtoupper((string) $in['asset']) === 'USDC' ? 'USDC' : 'SOL';
                $amount = (float) clamp(isset($in['amount']) ? (float) $in['amount'] : ($asset === 'USDC' ? 500 : 5), 0, $asset === 'USDC' ? 1000 : 10);
                $r = Demo::fund($client, $asset, $amount);
                self::json(['funded' => $r] + self::state($client), $r['ok'] ? 200 : 422);
                return;
            case 'swap':
                $mode = isset($in['mode']) && $in['mode'] === 'mainnet' ? 'mainnet' : 'demo';
                if (!Db::allow('swap', (int) env('RATE_SWAP_PER_10MIN', 30), 600)) {
                    self::json(['ok' => false, 'error' => 'Too many swaps from your network in ten minutes. Wait a little.'], 429);
                    return;
                }
                if ($mode === 'demo' && !self::ensureAccount($client)) {
                    return;
                }
                @set_time_limit(90);
                $res = Agent::run('swap ' . (isset($in['amount']) ? $in['amount'] : '') . ' ' . (isset($in['in']) ? $in['in'] : '') . ' to ' . (isset($in['out']) ? $in['out'] : ''), null, [
                    'kind' => 'swap', 'client' => $client, 'mode' => $mode, 'account' => isset($in['account']) ? (string) $in['account'] : '',
                    'in' => isset($in['in']) ? (string) $in['in'] : '', 'out' => isset($in['out']) ? (string) $in['out'] : '', 'amount' => isset($in['amount']) ? (float) $in['amount'] : 0,
                    'actor' => 'you', 'source' => 'web', 'ip' => ip_hash(), 'no_llm' => true, 'no_anchor' => true,
                ]);
                if (!$res['ok']) {
                    self::json(['ok' => false, 'error' => $res['error']], 422);
                    return;
                }
                $rep = $res['report'];
                $out = ['ok' => true, 'id' => $rep['id'], 'url' => '/r/' . $rep['id'], 'title' => $rep['title'], 'decision' => $rep['data']['decision'], 'summary' => Markdown::plain($rep['summary'])];
                if (!empty($rep['data']['transaction'])) {
                    $out['transaction'] = $rep['data']['transaction'];
                }
                if ($mode === 'demo') {
                    $out['state'] = self::state($client);
                }
                self::json($out);
                return;
            case 'reset':
                Demo::reset($client);
                self::json(self::state($client));
                return;
            case 'autopilot':
                if (!self::ensureAccount($client)) {
                    return;
                }
                $m = Demo::setMandate($client, isset($in['mandate']) && is_array($in['mandate']) ? $in['mandate'] : $in);
                self::json(['ok' => true, 'mandate' => $m]);
                return;
            case 'autopilot-run':
                if (!Demo::has($client)) {
                    self::json(['ok' => false, 'error' => 'Open a practice account first.'], 422);
                    return;
                }
                if (!Llm::available()) {
                    self::json(['ok' => false, 'error' => 'The autopilot needs a language model, and this server has none configured.'], 422);
                    return;
                }
                $a = Demo::account($client);
                if ((int) $a['autopilot_at'] > time() - 300 || !Db::allowKey('autopilot-global', (int) env('AUTOPILOT_WEB_PER_HOUR', 12), 3600)) {
                    self::json(['ok' => false, 'error' => 'The autopilot ran a moment ago. Give it a few minutes.'], 429);
                    return;
                }
                @set_time_limit(300);
                $res = Agent::run('autopilot ' . substr($client, 0, 12), null, ['kind' => 'autopilot', 'client' => $client, 'source' => 'web', 'ip' => ip_hash(), 'no_anchor' => true, 'guarded' => true]);
                self::json($res['ok'] ? ['ok' => true, 'id' => $res['id'], 'url' => '/r/' . $res['id'], 'title' => $res['report']['title'], 'state' => self::state($client)] : ['ok' => false, 'error' => $res['error']], $res['ok'] ? 200 : 422);
                return;
        }
        self::json(['ok' => false, 'error' => 'Unknown account action.'], 404);
    }

    // A mainnet wallet's holdings, from CoinGecko's wallet balances and the SOL balance read on Solana.
    private static function wallet(): void
    {
        $addr = isset($_GET['address']) ? (string) $_GET['address'] : '';
        if (!is_sol_address($addr)) {
            self::json(['ok' => false, 'error' => 'Not a Solana address.'], 422);
            return;
        }
        if (!Db::allow('wallet-view', 60, 600)) {
            self::json(['ok' => false, 'error' => 'Too many wallet lookups. Wait a little.'], 429);
            return;
        }
        $cg = new CoinGecko(null);
        $r = $cg->get(['path' => '/onchain/wallets/' . $addr . '/balances', 'params' => ['networks' => 'solana', 'per_page' => 50], 'ttl' => 60, 'label' => 'Wallet token balances', 'docs' => 'wallet-token-balances', 'record' => false]);
        $sol = new Solana(null);
        $b = $sol->rpc('getBalance', [$addr, ['commitment' => 'confirmed']], 'SOL balance');
        $lamports = $b['ok'] ? (int) dig($b['result'], 'value', 0) : null;
        $items = [];
        $total = 0.0;
        if ($r['ok']) {
            foreach ((array) dig($r['json'], 'data.attributes.balances', []) as $x) {
                $v = num(isset($x['value_usd']) ? $x['value_usd'] : null);
                $items[] = ['mint' => isset($x['address']) ? $x['address'] : null, 'symbol' => strtoupper((string) (isset($x['symbol']) ? $x['symbol'] : '')), 'name' => isset($x['name']) ? $x['name'] : null, 'image' => isset($x['image_url']) ? $x['image_url'] : null, 'amount' => num(isset($x['balance']) ? $x['balance'] : null), 'price' => num(isset($x['price_usd']) ? $x['price_usd'] : null), 'value' => $v, 'chg24' => num(isset($x['h24_price_change_percentage']) ? $x['h24_price_change_percentage'] : null)];
                $total += (float) $v;
            }
        }
        usort($items, function ($a, $b) {
            return (float) $b['value'] <=> (float) $a['value'];
        });
        self::json(['ok' => true, 'address' => $addr, 'sol' => $lamports !== null ? $lamports / 1e9 : null, 'items' => array_slice($items, 0, 30), 'total' => $total, 'source' => $r['ok'] ? 'coingecko' : 'rpc-only']);
    }

    // Relays a transaction the user already signed in their browser. Size-checked and rate-limited; never signs.
    private static function send(): void
    {
        if (!Db::allow('tx-send', 20, 600)) {
            self::json(['ok' => false, 'error' => 'Too many transactions from your network. Wait a little.'], 429);
            return;
        }
        $in = self::input();
        $tx = isset($in['tx']) ? (string) $in['tx'] : '';
        $raw = base64_decode($tx, true);
        if ($raw === false || strlen($raw) < 100 || strlen($raw) > 1232) {
            self::json(['ok' => false, 'error' => 'That is not a signed Solana transaction.'], 422);
            return;
        }
        $sol = new Solana(null);
        $r = $sol->rpc('sendTransaction', [$tx, ['encoding' => 'base64', 'skipPreflight' => false, 'maxRetries' => 3, 'preflightCommitment' => 'confirmed']], 'Send a signed transaction');
        if (!$r['ok'] && preg_match('/pay transaction fees|no record of a prior credit|insufficient (funds|lamports)/i', (string) $r['error'])) {
            self::json(['ok' => false, 'error' => 'This wallet has too little SOL for the swap and its fee. Send some SOL to it first; nothing was sent.'], 422);
            return;
        }
        self::json($r['ok'] ? ['ok' => true, 'signature' => (string) $r['result']] : ['ok' => false, 'error' => 'Solana rejected the transaction: ' . $r['error']], $r['ok'] ? 200 : 422);
    }
}
