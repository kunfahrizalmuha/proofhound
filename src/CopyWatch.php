<?php
namespace Proofhound;

// Copy-trade guard: follow a wallet's buys. Every few minutes the agent reads the newest trades of each followed
// wallet on CoinGecko. When the wallet buys a token other than SOL or a stablecoin, Proofhound checks that buy for
// itself (Check before you buy, 0.1 SOL, no language model) and alerts the follower: who bought what, for how much
// and when, the answer (Looks OK to buy, Be careful or Do not buy) with its reasons, the report and a guarded buy
// link. Nothing is ever bought for anyone; the follower decides. The first read only records where the wallet is.
class CopyWatch
{
    const PER_CLIENT = 12;
    const PER_IP = 15;        // rows one visitor address may add, however many client IDs it uses
    const MAX_TOTAL = 300;
    const PER_TICK = 5;       // wallets read per loop tick at least; more when many are followed
    const MAX_TICK = 20;      // wallets read per loop tick at most
    const GUARDS = 4;         // Check before you buy runs per tick at most
    const CHECKS = 2;         // newest buys checked per wallet per tick
    const AMOUNT_SOL = 0.1;   // the buy size Check before you buy prices
    const PAGE = 50;          // newest trades read per wallet
    // What the wallet pays with, never a buy worth checking: SOL, wrapped SOL and the main stablecoins.
    const CASH = [
        Solana::WSOL, Solana::USDC, Solana::USDT,
        '2b1kV6DkPAnxd5ixfnxCpjxmKwqjjaYmCZfHsFu24GXo', // PYUSD
        'USDSwr9ApdHk5bvJKMjzff41FfuX8bSxdKcR81vTwcA',  // USDS
        '11111111111111111111111111111111',
    ];

    private static $ready = false;

    private static function table(): void
    {
        if (!self::$ready) {
            Db::pdo()->exec('CREATE TABLE IF NOT EXISTS copy_watch (id INTEGER PRIMARY KEY AUTOINCREMENT, client TEXT NOT NULL, wallet TEXT NOT NULL, label TEXT, last_ts INTEGER, last_tx TEXT, last_check INTEGER, created_at INTEGER, ip TEXT, UNIQUE (client, wallet))');
            try {
                Db::pdo()->exec('ALTER TABLE copy_watch ADD COLUMN ip TEXT');
            } catch (\Throwable $e) {
                // the column is already there
            }
            self::$ready = true;
        }
    }

    public static function listFor(string $client): array
    {
        self::table();
        return Db::all('SELECT id, wallet, label, last_ts, last_check, created_at FROM copy_watch WHERE client = ? ORDER BY created_at DESC', [$client]);
    }

    // $ip: the visitor's hashed address on the website, empty from Telegram (a chat's client ID cannot be forged).
    public static function add(string $client, string $wallet, string $label = '', string $ip = ''): array
    {
        self::table();
        if (!Watcher::validClient($client)) {
            return ['ok' => false, 'error' => 'Missing client ID. Reload the page.'];
        }
        if (!is_sol_address($wallet)) {
            return ['ok' => false, 'error' => 'That is not a Solana wallet address.'];
        }
        if (Db::one('SELECT id FROM copy_watch WHERE client = ? AND wallet = ?', [$client, $wallet])) {
            return ['ok' => true, 'wallet' => $wallet, 'already' => true];
        }
        if ((int) Db::one('SELECT COUNT(*) AS n FROM copy_watch WHERE client = ?', [$client])['n'] >= self::PER_CLIENT) {
            return ['ok' => false, 'error' => 'You can follow the buys of up to ' . self::PER_CLIENT . ' wallets. Remove one first.'];
        }
        if ($ip !== '' && (int) Db::one('SELECT COUNT(*) AS n FROM copy_watch WHERE ip = ?', [$ip])['n'] >= self::PER_IP) {
            return ['ok' => false, 'error' => 'Your network follows the buys of ' . self::PER_IP . ' wallets already. Remove one first.'];
        }
        if ((int) Db::one('SELECT COUNT(*) AS n FROM copy_watch')['n'] >= self::MAX_TOTAL) {
            return ['ok' => false, 'error' => 'This server follows its maximum number of wallets right now.'];
        }
        // A token mint or a program has no buys to follow.
        $sol = new Solana(null);
        $acc = $sol->rpc('getAccountInfo', [$wallet, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Account type', 300);
        $v = $acc['ok'] ? dig($acc['result'], 'value') : null;
        if (is_array($v) && (dig($v, 'data.parsed.type') === 'mint' || !empty($v['executable']))) {
            return ['ok' => false, 'error' => dig($v, 'data.parsed.type') === 'mint' ? 'This address is a token, not a wallet. Follow a wallet that trades.' : 'This address is a program, not a wallet.'];
        }
        // Where the wallet is now: alerts start from its next trade.
        $latest = self::read($wallet);
        $ts = $latest['ok'] && $latest['trades'] ? $latest['trades'][0]['ts'] : null;
        $tx = $latest['ok'] && $latest['trades'] ? $latest['trades'][0]['tx'] : null;
        $label = trim(mb_substr(preg_replace('/[^\pL\pN .,_\-]/u', '', $label), 0, 40));
        Db::exec('INSERT OR IGNORE INTO copy_watch (client, wallet, label, last_ts, last_tx, last_check, created_at, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$client, $wallet, $label !== '' ? $label : null, $ts, $tx, time(), time(), $ip !== '' ? $ip : null]);
        return ['ok' => true, 'wallet' => $wallet, 'already' => false, 'baseline' => $ts !== null];
    }

    public static function remove(string $client, int $id): bool
    {
        self::table();
        return Db::exec('DELETE FROM copy_watch WHERE client = ? AND id = ?', [$client, $id]) > 0;
    }

    // The wallet's newest trades on CoinGecko, newest first: time, transaction, side, tokens and dollar value.
    public static function read(string $wallet, $cg = null): array
    {
        $cg = $cg ?: new CoinGecko(null);
        $spec = ['path' => '/onchain/networks/solana/wallets/' . $wallet . '/trades', 'params' => ['per_page' => self::PAGE], 'ttl' => 60, 'label' => 'Wallet trades', 'docs' => 'wallet-trades'];
        $r = $cg->get($spec);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error'], 'status' => $r['status'], 'trades' => []];
        }
        return ['ok' => true, 'trades' => self::parse((array) dig($r['json'], 'data', [])), 'url' => CoinGecko::url($spec['path'], $spec['params'])];
    }

    // CoinGecko trade items to rows, newest first, without anomalous or incomplete ones.
    public static function parse(array $items): array
    {
        $rows = [];
        foreach ($items as $d) {
            $a = isset($d['attributes']) && is_array($d['attributes']) ? $d['attributes'] : null;
            if (!$a || !empty($a['is_anomalous'])) {
                continue;
            }
            $ts = isset($a['block_timestamp']) ? strtotime((string) $a['block_timestamp']) : false;
            $got = isset($a['to_token_address']) ? (string) $a['to_token_address'] : '';
            $gave = isset($a['from_token_address']) ? (string) $a['from_token_address'] : '';
            $tx = isset($a['tx_hash']) ? (string) $a['tx_hash'] : '';
            if (!$ts || !is_sol_address($got) || !is_sol_address($gave)) {
                continue;
            }
            if (!preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $tx)) {
                $tx = '';
            }
            $rows[] = ['ts' => (int) $ts, 'tx' => $tx, 'got' => $got, 'gave' => $gave, 'usd' => num(isset($a['volume_in_usd']) ? $a['volume_in_usd'] : null), 'dex' => (string) (isset($a['pool_dex']) ? $a['pool_dex'] : '')];
        }
        usort($rows, function ($x, $y) {
            return $y['ts'] <=> $x['ts'];
        });
        return $rows;
    }

    // Buys newer than $since: the wallet received a token that is not SOL or a stablecoin. Newest first, one per token.
    public static function newBuys(array $rows, int $since): array
    {
        $out = [];
        foreach ($rows as $x) {
            if ($x['ts'] <= $since || in_array($x['got'], self::CASH, true) || isset($out[$x['got']])) {
                continue;
            }
            $out[$x['got']] = $x;
        }
        return array_values($out);
    }

    // The loop: a few followed wallets per tick, each read once even when several people follow it.
    public static function tick(): array
    {
        self::table();
        $due = time() - 60 * (int) env('WATCH_INTERVAL_MIN', 10) + 30;
        // More wallets per tick when many are followed, so each is still read about once an hour, never more than MAX_TICK.
        $count = (int) Db::one('SELECT COUNT(DISTINCT wallet) AS n FROM copy_watch')['n'];
        $per = (int) min(self::MAX_TICK, max(self::PER_TICK, ceil($count / 6)));
        $wallets = Db::all('SELECT wallet, MIN(COALESCE(last_check, 0)) AS lc FROM copy_watch GROUP BY wallet HAVING lc < ? ORDER BY lc ASC LIMIT ' . $per, [$due]);
        $cg = new CoinGecko(null);
        $alerts = 0;
        $guarded = [];
        foreach ($wallets as $wr) {
            $wallet = (string) $wr['wallet'];
            $read = self::read($wallet, $cg);
            $rows = Db::all('SELECT * FROM copy_watch WHERE wallet = ?', [$wallet]);
            if (!$read['ok'] || !$read['trades']) {
                Db::exec('UPDATE copy_watch SET last_check = ? WHERE wallet = ?', [time(), $wallet]);
                continue;
            }
            $newest = $read['trades'][0];
            foreach ($rows as $row) {
                if ($row['last_ts'] === null) {
                    // First read for this follower: remember where the wallet is, alert from the next trade on.
                    Db::exec('UPDATE copy_watch SET last_ts = ?, last_tx = ?, last_check = ? WHERE id = ?', [$newest['ts'], $newest['tx'], time(), $row['id']]);
                    continue;
                }
                foreach (array_slice(self::newBuys($read['trades'], (int) $row['last_ts']), 0, self::CHECKS) as $buy) {
                    if (!isset($guarded[$buy['got']])) {
                        // At most GUARDS fresh checks per tick; the rest wait for the next tick (their buys stay newer than last_ts).
                        if (count($guarded) >= self::GUARDS) {
                            continue 2;
                        }
                        $guarded[$buy['got']] = self::guard($buy['got']);
                    }
                    $rep = $guarded[$buy['got']];
                    if ($rep) {
                        self::alert($row, $buy, $rep, $read['url']);
                        $alerts++;
                    }
                }
                Db::exec('UPDATE copy_watch SET last_ts = ?, last_tx = ?, last_check = ? WHERE id = ?', [max((int) $row['last_ts'], $newest['ts']), $newest['tx'], time(), $row['id']]);
            }
        }
        return ['wallets' => count($wallets), 'alerts' => $alerts];
    }

    // Check before you buy for 0.1 SOL of the token; a fresh check from the last half hour is reused.
    private static function guard(string $mint)
    {
        $row = Db::one("SELECT id FROM runs WHERE kind = 'guard' AND mint = ? AND created_at > ? ORDER BY created_at DESC LIMIT 1", [$mint, time() - 1800]);
        if ($row && ($rep = Store::report($row['id']))) {
            return $rep;
        }
        $res = Agent::run('guard ' . self::AMOUNT_SOL . ' SOL ' . $mint, null, ['kind' => 'guard', 'mint' => $mint, 'amount' => self::AMOUNT_SOL, 'source' => 'watch', 'no_llm' => true]);
        return $res['ok'] ? $res['report'] : null;
    }

    // The alert text: who bought what, when, for how much (with the transaction to check it), the answer and why.
    public static function message(array $row, array $buy, array $rep): string
    {
        $who = 'Wallet ' . ($row['label'] ? $row['label'] . ' (' . short_addr($row['wallet']) . ')' : short_addr($row['wallet']));
        $sym = isset($rep['subject']['symbol']) && $rep['subject']['symbol'] !== '' ? (string) $rep['subject']['symbol'] : short_addr($buy['got']);
        $dec = isset($rep['data']['decision']) ? (string) $rep['data']['decision'] : '';
        $verdict = ['ALLOW' => 'Looks OK to buy', 'WARN' => 'Be careful', 'BLOCK' => 'Do not buy'];
        $why = [];
        foreach (isset($rep['checks']) ? $rep['checks'] : [] as $c) {
            if ($c['status'] === 'fail') {
                $why[] = label_lc((string) $c['label']);
            }
        }
        if (!$why) {
            foreach (isset($rep['checks']) ? $rep['checks'] : [] as $c) {
                if ($c['status'] === 'warn') {
                    $why[] = label_lc((string) $c['label']);
                }
            }
        }
        $s = $who . ' bought ' . $sym . ' ' . ago($buy['ts']) . ($buy['usd'] !== null ? ', about ' . Format::usd($buy['usd']) . ' of it' : '') . ' (transaction https://solscan.io/tx/' . $buy['tx'] . ').';
        $s .= ' Check before you buy, for ' . self::AMOUNT_SOL . ' SOL: ' . (isset($verdict[$dec]) ? $verdict[$dec] : 'no answer') . '.';
        if ($why) {
            $s .= ' ' . ($dec === 'ALLOW' ? 'Worth a look: ' : 'Why: ') . implode(', ', array_slice($why, 0, 4)) . '.';
        }
        if ($dec !== 'BLOCK') {
            $s .= ' Guarded buy: https://dial.to/?action=solana-action:' . rawurlencode(Agent::publicUrl('/api/actions/guarded-swap?mint=' . $buy['got']));
        }
        return $s;
    }

    private static function alert(array $row, array $buy, array $rep, string $sourceUrl): void
    {
        $msg = self::message($row, $buy, $rep);
        $sym = isset($rep['subject']['symbol']) ? (string) $rep['subject']['symbol'] : '';
        Db::exec('INSERT INTO alerts (client, watch_id, mint, symbol, kind, message, run_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $row['client'], null, $buy['got'], $sym, 'copy', $msg, $rep['id'],
            json_enc(['wallet' => $row['wallet'], 'trade' => $buy, 'source' => $sourceUrl]), time(),
        ]);
        Watcher::toChat($row['client'], $msg, $buy['got'], $rep['id'], 'Copy-trade check: ' . ($sym !== '' ? $sym : 'a new buy'));
    }

    // GET lists, POST {wallet, label} follows, DELETE /api/copy-watch/{id} stops. The client ID comes in X-Client-Id.
    public static function api(string $method, int $id, string $client): void
    {
        if ($client === '') {
            Web::json(['ok' => false, 'error' => 'Missing client ID. Reload the page.'], 400);
            return;
        }
        if ($method === 'GET') {
            Web::json(['ok' => true, 'wallets' => self::listFor($client), 'interval_min' => (int) env('WATCH_INTERVAL_MIN', 10)]);
            return;
        }
        if (!Db::allow('copy-watch', 20, 600)) {
            Web::json(['ok' => false, 'error' => 'Too many changes. Wait a few minutes.'], 429);
            return;
        }
        if ($method === 'DELETE' && $id > 0) {
            Web::json(['ok' => self::remove($client, $id)]);
            return;
        }
        if ($method === 'POST' && $id === 0) {
            $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
            $r = self::add($client, trim((string) (isset($in['wallet']) ? $in['wallet'] : '')), (string) (isset($in['label']) ? $in['label'] : ''), ip_hash());
            Web::json($r, $r['ok'] ? 200 : 422);
            return;
        }
        Web::json(['ok' => false, 'error' => 'Use GET, POST or DELETE.'], 405);
    }
}
