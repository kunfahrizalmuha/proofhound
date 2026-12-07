<?php
namespace Proofhound;

// Practice accounts: a dry-run wallet per browser (keyed by the client ID). Balances are simulated,
// prices and fills are real: every swap is a real Jupiter quote settled here instead of on chain.
// Nothing is ever signed or sent for a practice account.
class Demo
{
    const START_SOL = 10.0;
    const START_USDC = 1000.0;
    const MAX_SOL = 1000.0;
    const MAX_USDC = 100000.0;

    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS demo_accounts (client TEXT PRIMARY KEY, created_at INTEGER, funded_sol REAL DEFAULT 0, funded_usdc REAL DEFAULT 0, autopilot TEXT, autopilot_at INTEGER DEFAULT 0, wallet TEXT)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS demo_balances (client TEXT, mint TEXT, symbol TEXT, name TEXT, image TEXT, decimals INTEGER, amount REAL, cost_usd REAL, updated_at INTEGER, PRIMARY KEY (client, mint))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS demo_tx (id INTEGER PRIMARY KEY AUTOINCREMENT, client TEXT, at INTEGER, kind TEXT, in_mint TEXT, in_symbol TEXT, in_amount REAL, out_mint TEXT, out_symbol TEXT, out_amount REAL, usd REAL, run_id TEXT, source TEXT, note TEXT)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS demo_tx_client ON demo_tx(client, at)');
    }

    public static function has(string $client): bool
    {
        return $client !== '' && (bool) Db::one('SELECT client FROM demo_accounts WHERE client = ?', [$client]);
    }

    public static function account(string $client)
    {
        return Db::one('SELECT * FROM demo_accounts WHERE client = ?', [$client]);
    }

    // Opens the account with starting funds the first time; later calls return it unchanged.
    public static function open(string $client): array
    {
        if (!self::has($client)) {
            Db::exec('INSERT INTO demo_accounts (client, created_at) VALUES (?, ?)', [$client, time()]);
            self::fund($client, 'SOL', (float) env('DEMO_START_SOL', self::START_SOL), 'start');
            self::fund($client, 'USDC', (float) env('DEMO_START_USDC', self::START_USDC), 'start');
        }
        return self::account($client);
    }

    public static function fund(string $client, string $asset, float $amount, string $source = 'you'): array
    {
        $asset = strtoupper($asset) === 'USDC' ? 'USDC' : 'SOL';
        $mint = $asset === 'USDC' ? Solana::USDC : Solana::WSOL;
        $cap = $asset === 'USDC' ? self::MAX_USDC : self::MAX_SOL;
        $have = self::amountOf($client, $mint);
        $amount = max(0.0, min($amount, $cap - $have));
        if ($amount <= 0) {
            return ['ok' => false, 'error' => 'The practice account already holds the most ' . $asset . ' it may (' . number_format($cap) . ').'];
        }
        $px = self::prices([$mint]);
        $usd = isset($px[$mint]) ? $amount * $px[$mint]['p'] : null;
        self::credit($client, $mint, $asset, $asset === 'USDC' ? 'USD Coin' : 'Solana', $asset === 'USDC' ? 'https://coin-images.coingecko.com/coins/images/6319/large/usdc.png' : 'https://coin-images.coingecko.com/coins/images/4128/large/solana.png', $asset === 'USDC' ? 6 : 9, $amount, $usd);
        Db::exec('UPDATE demo_accounts SET ' . ($asset === 'USDC' ? 'funded_usdc = funded_usdc' : 'funded_sol = funded_sol') . ' + ? WHERE client = ?', [$amount, $client]);
        Db::exec('INSERT INTO demo_tx (client, at, kind, out_mint, out_symbol, out_amount, usd, source, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$client, time(), 'fund', $mint, $asset, $amount, $usd, $source, $source === 'start' ? 'Starting demo funds' : 'Demo funds added']);
        return ['ok' => true, 'asset' => $asset, 'amount' => $amount];
    }

    public static function amountOf(string $client, string $mint): float
    {
        $r = Db::one('SELECT amount FROM demo_balances WHERE client = ? AND mint = ?', [$client, $mint]);
        return $r ? (float) $r['amount'] : 0.0;
    }

    public static function row(string $client, string $mint)
    {
        return Db::one('SELECT * FROM demo_balances WHERE client = ? AND mint = ?', [$client, $mint]);
    }

    private static function credit(string $client, string $mint, string $symbol, $name, $image, int $dec, float $amount, $usd): void
    {
        $r = self::row($client, $mint);
        if ($r) {
            Db::exec('UPDATE demo_balances SET amount = amount + ?, cost_usd = COALESCE(cost_usd, 0) + ?, updated_at = ?, image = COALESCE(image, ?) WHERE client = ? AND mint = ?', [$amount, (float) $usd, time(), $image, $client, $mint]);
        } else {
            Db::exec('INSERT INTO demo_balances (client, mint, symbol, name, image, decimals, amount, cost_usd, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$client, $mint, $symbol, $name, $image, $dec, $amount, $usd, time()]);
        }
    }

    // Settles a priced swap: the input leaves at its share of cost, the output arrives at the input's market value.
    public static function settle(string $client, array $in, array $out, float $inAmount, float $outAmount, $usd, $runId, string $source, string $note = ''): void
    {
        $r = self::row($client, $in['mint']);
        $have = $r ? (float) $r['amount'] : 0.0;
        $share = $have > 0 ? min(1.0, $inAmount / $have) : 1.0;
        $costOut = $r && $r['cost_usd'] !== null ? (float) $r['cost_usd'] * $share : $usd;
        $left = $have - $inAmount;
        if ($left <= 1e-12 && !in_array($in['mint'], [Solana::WSOL, Solana::USDC], true)) {
            Db::exec('DELETE FROM demo_balances WHERE client = ? AND mint = ?', [$client, $in['mint']]);
        } else {
            Db::exec('UPDATE demo_balances SET amount = ?, cost_usd = COALESCE(cost_usd, 0) * ?, updated_at = ? WHERE client = ? AND mint = ?', [max(0.0, $left), 1 - $share, time(), $client, $in['mint']]);
        }
        self::credit($client, $out['mint'], $out['symbol'], isset($out['name']) ? $out['name'] : null, isset($out['image']) ? $out['image'] : null, (int) $out['decimals'], $outAmount, $usd !== null ? $usd : $costOut);
        Db::exec('INSERT INTO demo_tx (client, at, kind, in_mint, in_symbol, in_amount, out_mint, out_symbol, out_amount, usd, run_id, source, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$client, time(), 'swap', $in['mint'], $in['symbol'], $inAmount, $out['mint'], $out['symbol'], $outAmount, $usd, $runId, $source, $note]);
    }

    public static function balances(string $client): array
    {
        return Db::all('SELECT * FROM demo_balances WHERE client = ? AND amount > 0 ORDER BY mint = ? DESC, mint = ? DESC, updated_at DESC', [$client, Solana::WSOL, Solana::USDC]);
    }

    // CoinGecko onchain prices (USD) and 24h change for a set of mints.
    public static function prices(array $mints): array
    {
        $out = [];
        $mints = array_values(array_unique(array_filter($mints)));
        if (!$mints) {
            return $out;
        }
        $cg = new CoinGecko(null);
        foreach (array_chunk($mints, 30) as $chunk) {
            $r = $cg->get(['path' => '/onchain/simple/networks/solana/token_price/' . implode(',', $chunk), 'params' => ['include_24hr_price_change' => 'true'], 'ttl' => 30, 'label' => 'Practice account prices', 'docs' => 'onchain-simple-price', 'record' => false]);
            if (!$r['ok']) {
                continue;
            }
            foreach ($chunk as $m) {
                $p = num(dig($r['json'], 'data.attributes.token_prices.' . $m));
                if ($p !== null) {
                    $out[$m] = ['p' => $p, 'c24' => num(dig($r['json'], 'data.attributes.h24_price_change_percentage.' . $m))];
                }
            }
        }
        return $out;
    }

    public static function portfolio(string $client): array
    {
        $rows = self::balances($client);
        $px = self::prices(array_column($rows, 'mint'));
        $total = 0.0;
        $cost = 0.0;
        $items = [];
        foreach ($rows as $r) {
            $p = isset($px[$r['mint']]) ? $px[$r['mint']]['p'] : null;
            $v = $p !== null ? (float) $r['amount'] * $p : null;
            $total += (float) $v;
            $cost += (float) $r['cost_usd'];
            $items[] = [
                'mint' => $r['mint'], 'symbol' => $r['symbol'], 'name' => $r['name'], 'image' => $r['image'], 'decimals' => (int) $r['decimals'],
                'amount' => (float) $r['amount'], 'price' => $p, 'value' => $v, 'chg24' => isset($px[$r['mint']]) ? $px[$r['mint']]['c24'] : null,
                'cost' => $r['cost_usd'] !== null ? (float) $r['cost_usd'] : null,
                'pnl' => $v !== null && $r['cost_usd'] !== null ? $v - (float) $r['cost_usd'] : null,
            ];
        }
        foreach ($items as &$it) {
            $it['share'] = $total > 0 && $it['value'] !== null ? $it['value'] / $total * 100 : null;
        }
        unset($it);
        $sol = isset($px[Solana::WSOL]) ? $px[Solana::WSOL]['p'] : null;
        return ['items' => $items, 'total' => $total, 'cost' => $cost, 'pnl' => $total - $cost, 'sol_price' => $sol, 'total_sol' => $sol ? $total / $sol : null];
    }

    public static function holdingsForSkill(string $client): array
    {
        $out = [];
        foreach (self::balances($client) as $r) {
            $out[] = ['mint' => $r['mint'], 'symbol' => $r['symbol'], 'amount' => (float) $r['amount'], 'cost_usd' => $r['cost_usd'] !== null ? (float) $r['cost_usd'] : null];
        }
        return $out;
    }

    public static function history(string $client, int $limit = 30): array
    {
        return Db::all('SELECT * FROM demo_tx WHERE client = ? ORDER BY at DESC, id DESC LIMIT ' . max(1, min(200, $limit)), [$client]);
    }

    public static function reset(string $client): void
    {
        Db::exec('DELETE FROM demo_balances WHERE client = ?', [$client]);
        Db::exec('DELETE FROM demo_tx WHERE client = ?', [$client]);
        Db::exec('DELETE FROM demo_accounts WHERE client = ?', [$client]);
    }

    // ---------- Autopilot mandate ----------

    public static function mandateDefaults(): array
    {
        return ['on' => false, 'max_trade_sol' => 1.0, 'max_positions' => 4, 'risk' => 'Moderate', 'stop_loss' => 15.0, 'take_profit' => 40.0, 'every' => 60];
    }

    public static function mandate(string $client): array
    {
        $a = self::account($client);
        $m = $a && $a['autopilot'] ? json_decode((string) $a['autopilot'], true) : [];
        return (is_array($m) ? $m : []) + self::mandateDefaults();
    }

    public static function setMandate(string $client, array $in): array
    {
        $d = self::mandateDefaults();
        $m = [
            'on' => !empty($in['on']),
            'max_trade_sol' => (float) clamp(isset($in['max_trade_sol']) ? (float) $in['max_trade_sol'] : $d['max_trade_sol'], 0.05, 5),
            'max_positions' => (int) clamp(isset($in['max_positions']) ? (int) $in['max_positions'] : $d['max_positions'], 1, 8),
            'risk' => isset($in['risk']) && $in['risk'] === 'Low' ? 'Low' : 'Moderate',
            'stop_loss' => (float) clamp(isset($in['stop_loss']) ? (float) $in['stop_loss'] : $d['stop_loss'], 3, 50),
            'take_profit' => (float) clamp(isset($in['take_profit']) ? (float) $in['take_profit'] : $d['take_profit'], 5, 300),
            'every' => (int) clamp(isset($in['every']) ? (int) $in['every'] : $d['every'], 30, 1440),
        ];
        Db::exec('UPDATE demo_accounts SET autopilot = ? WHERE client = ?', [json_enc($m), $client]);
        return $m;
    }
}
