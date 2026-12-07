<?php
namespace Proofhound;

// Watchlists. Each browser gets an anonymous client ID; the agent checks every
// watched token on a schedule and, when a rule trips, writes an alert, runs a
// "why did it move" investigation by itself and posts to the alert channels.
class Watcher
{
    const MAX_PER_CLIENT = 12;
    const MAX_TOTAL = 400;

    public static function validClient($c): bool
    {
        return is_string($c) && preg_match('/^[a-f0-9]{24,40}$/', $c);
    }

    public static function rules(array $in = []): array
    {
        return [
            'move_pct' => isset($in['move_pct']) ? (float) clamp((float) $in['move_pct'], 3, 90) : 12.0,
            'liq_drop_pct' => isset($in['liq_drop_pct']) ? (float) clamp((float) $in['liq_drop_pct'], 5, 95) : 30.0,
            'dir' => isset($in['dir']) && in_array($in['dir'], ['up', 'down', 'any'], true) ? $in['dir'] : 'any',
        ];
    }

    // "BONK drops 10% or liquidity falls 25%" -> token, price move, direction, liquidity drop.
    public static function parseRule(string $text): array
    {
        $t = trim($text);
        $l = strtolower($t);
        $liq = null;
        $move = null;
        $dir = 'any';
        $rest = $l;
        if (preg_match('/liquidity[^0-9%]{0,30}?(\d+(?:\.\d+)?)\s*%/', $l, $m) || preg_match('/(\d+(?:\.\d+)?)\s*%\s*(?:of\s+)?(?:the\s+)?liquidity/', $l, $m)) {
            $liq = (float) $m[1];
            $rest = str_replace($m[0], ' ', $l);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*%/', $rest, $m)) {
            $move = (float) $m[1];
        }
        if (preg_match('/\b(drops?|dropped|falls?|fell|dumps?|down|below|crash(es)?|loses?|tanks?)\b/', $rest)) {
            $dir = 'down';
        } elseif (preg_match('/\b(rises?|rose|pumps?|up|above|gains?|jumps?|moons?|rall(y|ies))\b/', $rest)) {
            $dir = 'up';
        }
        $addr = Resolver::extractAddress($t);
        $q = $addr;
        if (!$q) {
            $clean = preg_replace('/\d+(?:\.\d+)?\s*%/', ' ', $t);
            $clean = preg_replace('/\b(alert|me|when|whenever|if|notify|tell|watch|drops?|dropped|falls?|fell|dumps?|down|below|crash(es)?|loses?|tanks?|rises?|rose|pumps?|up|above|gains?|jumps?|moons?|rall(y|ies)|by|more|than|or|and|liquidity|price|moves?|of|the|a|its|is|goes?|over|under|percent|pulled|removed)\b/i', ' ', $clean);
            $terms = Resolver::terms($clean);
            $q = $terms ? $terms[0] : trim($clean);
        }
        return ['q' => (string) $q, 'move_pct' => $move ?: 12.0, 'liq_drop_pct' => $liq ?: 30.0, 'dir' => $dir, 'text' => $t];
    }

    public static function add(string $client, string $query, array $rulesIn = []): array
    {
        $n = Db::one('SELECT COUNT(*) AS n FROM watch WHERE client = ?', [$client]);
        if ((int) $n['n'] >= self::MAX_PER_CLIENT) {
            return ['ok' => false, 'error' => 'You can have alerts for up to ' . self::MAX_PER_CLIENT . ' tokens. Remove one first.'];
        }
        $t = Db::one('SELECT COUNT(*) AS n FROM watch');
        if ((int) $t['n'] >= self::MAX_TOTAL) {
            return ['ok' => false, 'error' => 'This Proofhound server is watching its maximum number of tokens.'];
        }
        $ctx = new Ctx(null);
        $target = Resolver::resolve($query, $ctx);
        if ($target['type'] === 'choose') {
            return ['ok' => false, 'choose' => $target['options'], 'error' => $target['note']];
        }
        if ($target['type'] !== 'token') {
            return ['ok' => false, 'error' => $target['type'] === 'wallet' ? 'That is a wallet. Use the wallet scan for wallets.' : $target['note']];
        }
        $snap = self::snapshot([$target['mint']]);
        if (!isset($snap[$target['mint']])) {
            return ['ok' => false, 'error' => 'CoinGecko has no Solana market data for that token yet.'];
        }
        $s = $snap[$target['mint']];
        $rules = self::rules($rulesIn);
        Db::exec('INSERT OR REPLACE INTO watch (client, mint, symbol, name, image, rules, baseline, last_state, last_check, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $client, $target['mint'], $s['symbol'], $s['name'], $s['image'], json_enc($rules), json_enc($s), json_enc($s), time(), time(),
        ]);
        return ['ok' => true, 'mint' => $target['mint'], 'symbol' => $s['symbol']];
    }

    public static function remove(string $client, int $id): bool
    {
        return Db::exec('DELETE FROM watch WHERE client = ? AND id = ?', [$client, $id]) > 0;
    }

    public static function listFor(string $client): array
    {
        $rows = Db::all('SELECT id, mint, symbol, name, image, rules, baseline, last_state, last_check, created_at FROM watch WHERE client = ? ORDER BY created_at DESC', [$client]);
        foreach ($rows as $k => $r) {
            $rows[$k]['rules'] = json_decode($r['rules'], true);
            $rows[$k]['baseline'] = json_decode($r['baseline'], true);
            $rows[$k]['last_state'] = json_decode($r['last_state'], true);
        }
        $alerts = Db::all('SELECT id, mint, symbol, kind, message, run_id, created_at FROM alerts WHERE client = ? ORDER BY created_at DESC LIMIT 40', [$client]);
        $wallets = Db::all('SELECT id, address, policy, last_state, last_check, created_at FROM wallet_watch WHERE client = ? ORDER BY created_at DESC', [$client]);
        foreach ($wallets as $k => $w) {
            $wallets[$k]['policy'] = json_decode($w['policy'], true);
            $wallets[$k]['last_state'] = json_decode($w['last_state'], true);
        }
        $beat = json_decode((string) Db::kvGet('stream_beat', ''), true);
        return ['stream' => $beat && $beat['at'] > time() - 120 && $beat['connected'] ? ['on' => true, 'ticks' => $beat['ticks'], 'mints' => $beat['mints']] : ['on' => false], 'items' => $rows, 'alerts' => $alerts, 'wallets' => $wallets, 'copy' => CopyWatch::listFor($client), 'wallet_interval_min' => (int) env('WALLET_WATCH_INTERVAL_MIN', 60), 'next_check' => (int) Db::kvGet('last_watch', 0) + 60 * (int) env('WATCH_INTERVAL_MIN', 10)];
    }

    public static function toChat(string $client, string $text, $mint = null, $runId = null, string $title = 'Proofhound alert'): void
    {
        if (Telegram::enabled() && ($chat = Telegram::chatFor($client))) {
            Telegram::alert($chat, $title, $text, $mint, $runId);
        }
    }

    // ---- Wallet watch: a treasury re-checked against its policy on a schedule ----

    const LEVELS = ['Low' => 0, 'Moderate' => 1, 'High' => 2, 'Critical' => 3];

    private static function walletState(array $rep): array
    {
        $total = null;
        foreach ($rep['evidence'] as $e) {
            if ($e['label'] === 'Wallet value (positions of at least 1 USD)') {
                $total = num($e['value']);
            }
        }
        $failing = [];
        foreach ($rep['checks'] as $c) {
            if ($c['status'] === 'fail' || $c['status'] === 'warn') {
                $failing[] = $c['key'] . ':' . $c['status'];
            }
        }
        return [
            'run_id' => $rep['id'],
            'level' => isset($rep['risk']['level']) ? $rep['risk']['level'] : null,
            'score' => isset($rep['risk']['score']) ? $rep['risk']['score'] : null,
            'total' => $total,
            'failing' => $failing,
            'at' => time(),
        ];
    }

    public static function addWallet(string $client, string $address, array $policy): array
    {
        if (!is_sol_address($address)) {
            return ['ok' => false, 'error' => 'That is not a Solana address.'];
        }
        $n = Db::one('SELECT COUNT(*) AS n FROM wallet_watch WHERE client = ?', [$client]);
        if ((int) $n['n'] >= 5) {
            return ['ok' => false, 'error' => 'You can watch up to 5 wallets. Remove one first.'];
        }
        $t = Db::one('SELECT COUNT(*) AS n FROM wallet_watch');
        if ((int) $t['n'] >= 60) {
            return ['ok' => false, 'error' => 'This server is watching its maximum number of wallets.'];
        }
        $policy = Skills\Wallet::policy($policy);
        $res = Agent::run('wallet ' . $address, null, ['kind' => 'wallet', 'address' => $address, 'policy' => $policy, 'source' => 'watch', 'no_llm' => true]);
        if (!$res['ok']) {
            return ['ok' => false, 'error' => isset($res['error']) ? $res['error'] : 'The first X-ray failed.'];
        }
        $state = self::walletState($res['report']);
        Db::exec('INSERT OR REPLACE INTO wallet_watch (client, address, policy, last_state, last_check, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$client, $address, json_enc($policy), json_enc($state), time(), time()]);
        return ['ok' => true, 'address' => $address, 'state' => $state];
    }

    public static function removeWallet(string $client, int $id): bool
    {
        return Db::exec('DELETE FROM wallet_watch WHERE client = ? AND id = ?', [$client, $id]) > 0;
    }

    const CARD_EVERY = 7 * 86400;

    // The weekly report card: once every seven days per followed wallet whose owner linked Telegram, at most one
    // wallet per call. Portfolio coach and Money trail run for it, and one message sums them up.
    public static function weeklyCard()
    {
        if (!Telegram::enabled()) {
            return null;
        }
        $now = time();
        foreach (Db::all('SELECT w.id, w.address, w.client, t.chat_id FROM wallet_watch w JOIN tg_chats t ON t.client = w.client ORDER BY w.id') as $w) {
            $st = json_decode((string) Db::kvGet('wallet_card:' . $w['id'], ''), true);
            $st = is_array($st) ? $st : [];
            if (!empty($st['at']) && (int) $st['at'] > $now - self::CARD_EVERY) {
                continue;
            }
            $opt = ['arg' => $w['address'], 'source' => 'watch', 'no_llm' => true];
            $coach = Agent::run('coach ' . $w['address'], null, ['kind' => 'coach'] + $opt);
            if (!$coach['ok']) {
                // Try again in a day rather than every minute.
                Db::kvSet('wallet_card:' . $w['id'], json_enc(['at' => $now - self::CARD_EVERY + 86400] + $st));
                return ['wallet' => short_addr($w['address']), 'error' => isset($coach['error']) ? $coach['error'] : 'coach failed'];
            }
            $trail = Agent::run('money trail ' . $w['address'], null, ['kind' => 'trail'] + $opt);
            $prev = !empty($st['coach']) ? Store::report((string) $st['coach']) : null;
            $card = Telegram::walletCard($coach['report'], $trail['ok'] ? $trail['report'] : null, $prev);
            Telegram::show($w['chat_id'], $card);
            Db::kvSet('wallet_card:' . $w['id'], json_enc(['at' => $now, 'coach' => $coach['id'], 'trail' => $trail['ok'] ? $trail['id'] : null]));
            return ['wallet' => short_addr($w['address']), 'coach' => $coach['id'], 'trail' => $trail['ok'] ? $trail['id'] : null];
        }
        return null;
    }

    public static function tickWallets(): array
    {
        $due = time() - 60 * (int) env('WALLET_WATCH_INTERVAL_MIN', 60) + 30;
        $rows = Db::all('SELECT * FROM wallet_watch WHERE last_check < ? ORDER BY last_check ASC LIMIT 5', [$due]);
        $alerts = 0;
        foreach ($rows as $w) {
            $policy = json_decode($w['policy'], true) ?: [];
            $last = json_decode($w['last_state'], true) ?: [];
            $res = Agent::run('wallet ' . $w['address'], null, ['kind' => 'wallet', 'address' => $w['address'], 'policy' => $policy, 'source' => 'watch', 'no_llm' => true]);
            if (!$res['ok']) {
                Db::exec('UPDATE wallet_watch SET last_check = ? WHERE id = ?', [time(), $w['id']]);
                continue;
            }
            $now = self::walletState($res['report']);
            $msgs = [];
            $lv0 = isset($last['level'], self::LEVELS[$last['level']]) ? self::LEVELS[$last['level']] : null;
            $lv1 = isset($now['level'], self::LEVELS[$now['level']]) ? self::LEVELS[$now['level']] : null;
            if ($lv0 !== null && $lv1 !== null && $lv1 > $lv0) {
                $msgs[] = 'Wallet ' . short_addr($w['address']) . ' moved from ' . $last['level'] . ' to ' . $now['level'] . ' risk against its policy.';
            }
            $new = array_diff($now['failing'], isset($last['failing']) ? $last['failing'] : []);
            if ($new && ($lv1 === null || $lv0 === null || $lv1 >= $lv0)) {
                $msgs[] = 'Wallet ' . short_addr($w['address']) . ' has new policy findings: ' . implode(', ', array_map(function ($x) {
                    return str_replace(['_', ':fail', ':warn'], [' ', ' (fail)', ' (caution)'], $x);
                }, $new)) . '.';
            }
            if (!empty($last['total']) && $now['total'] !== null) {
                $chg = ($now['total'] / $last['total'] - 1) * 100;
                if (abs($chg) >= 20) {
                    $msgs[] = 'Wallet ' . short_addr($w['address']) . ' value changed ' . Format::pct($chg) . ' since the last check, to ' . Format::usd($now['total'], true) . '.';
                }
            }
            foreach ($msgs as $m) {
                Db::exec('INSERT INTO alerts (client, watch_id, mint, symbol, kind, message, run_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$w['client'], null, $w['address'], 'WALLET', 'wallet', $m, $now['run_id'], json_enc(['now' => $now, 'last' => $last]), time()]);
                Notify::send('Proofhound treasury alert', $m, Agent::publicUrl('/r/' . $now['run_id']));
                self::toChat($w['client'], $m, null, $now['run_id'], 'Treasury alert');
                $alerts++;
            }
            Db::exec('UPDATE wallet_watch SET last_state = ?, last_check = ? WHERE id = ?', [json_enc($now), time(), $w['id']]);
            // Rug alarm: money pulled out of the main pool of something this wallet holds.
            try {
                $alerts += RugAlarm::check($w, $res['report']);
            } catch (\Throwable $e) {
                error_log('rug alarm: ' . $e->getMessage());
            }
        }
        return ['checked' => count($rows), 'alerts' => $alerts];
    }

    // Price, liquidity and volume for many mints, 30 per CoinGecko call.
    public static function snapshot(array $mints): array
    {
        $cg = new CoinGecko(null);
        $out = [];
        foreach (array_chunk(array_values(array_unique($mints)), 30) as $chunk) {
            $r = $cg->get(CoinGecko::sTokensMulti($chunk));
            if (!$r['ok']) {
                continue;
            }
            foreach ((array) dig($r['json'], 'data', []) as $t) {
                $a = $t['attributes'];
                $out[$a['address']] = [
                    'symbol' => $a['symbol'],
                    'name' => $a['name'],
                    'image' => isset($a['image_url']) && strpos((string) $a['image_url'], 'missing') === false ? $a['image_url'] : null,
                    'price' => num($a['price_usd']),
                    'liq' => num($a['total_reserve_in_usd']),
                    'vol24' => num(dig($a, 'volume_usd.h24')),
                    'at' => time(),
                ];
            }
        }
        return $out;
    }

    public static function tick(): array
    {
        $rows = Db::all('SELECT * FROM watch ORDER BY last_check ASC LIMIT 300');
        if (!$rows) {
            return ['checked' => 0, 'alerts' => 0];
        }
        $mints = array_values(array_unique(array_column($rows, 'mint')));
        $snap = self::snapshot($mints);
        // Authority changes: one RPC call for every watched mint.
        $sol = new Solana(null);
        $auth = [];
        foreach (array_chunk($mints, 100) as $chunk) {
            $acc = $sol->rpc('getMultipleAccounts', [$chunk, ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'watch mints');
            if ($acc['ok']) {
                foreach ($chunk as $i => $m) {
                    $mi = Solana::analyzeMint(dig($acc, 'result.value.' . $i));
                    if ($mi['is_mint']) {
                        $auth[$m] = ['mint' => (bool) $mi['mint_authority'], 'freeze' => (bool) $mi['freeze_authority']];
                    }
                }
            }
        }
        $alerts = 0;
        $investigated = [];
        foreach ($rows as $w) {
            if (!isset($snap[$w['mint']])) {
                continue;
            }
            $now = $snap[$w['mint']];
            if (isset($auth[$w['mint']])) {
                $now['auth'] = $auth[$w['mint']];
            }
            $alerts += self::evaluate($w, $now, $investigated, 'since the last check');
        }
        return ['checked' => count($rows), 'alerts' => $alerts, 'investigated' => count($investigated)];
    }

    // Compare a fresh state with the last one for one watch row; write alerts, maybe investigate.
    private static function evaluate(array $w, array $now, array &$investigated, string $since): int
    {
        $last = json_decode($w['last_state'], true) ?: [];
        $base = json_decode($w['baseline'], true) ?: [];
        $rules = json_decode($w['rules'], true) ?: self::rules();
        if (!isset($now['auth']) && isset($last['auth'])) {
            $now['auth'] = $last['auth'];
        }
        $msgs = [];
        if (!empty($last['price']) && !empty($now['price'])) {
            $chg = ($now['price'] / $last['price'] - 1) * 100;
            $dir = isset($rules['dir']) ? $rules['dir'] : 'any';
            if (($dir === 'any' && abs($chg) >= $rules['move_pct']) || ($dir === 'down' && $chg <= -$rules['move_pct']) || ($dir === 'up' && $chg >= $rules['move_pct'])) {
                $msgs[] = ['move', $w['symbol'] . ' moved ' . Format::pct($chg) . ' ' . $since . ' (' . Format::usd($last['price']) . ' to ' . Format::usd($now['price']) . ').'];
            }
        }
        if (!empty($last['liq']) && isset($now['liq']) && $now['liq'] !== null) {
            $chg = ($now['liq'] / $last['liq'] - 1) * 100;
            if ($chg <= -$rules['liq_drop_pct']) {
                $msgs[] = ['liquidity', $w['symbol'] . ' liquidity fell ' . Format::pct($chg) . ' ' . $since . ', to ' . Format::usd($now['liq'], true) . '.'];
            }
        }
        if (isset($last['auth'], $now['auth'])) {
            if (!$last['auth']['mint'] && $now['auth']['mint']) {
                $msgs[] = ['authority', $w['symbol'] . ' now has an active mint authority on Solana.'];
            }
            if (!$last['auth']['freeze'] && $now['auth']['freeze']) {
                $msgs[] = ['authority', $w['symbol'] . ' now has an active freeze authority on Solana.'];
            }
        }
        $runId = null;
        if ($msgs && !in_array($w['mint'], $investigated, true)) {
            $recent = (int) Db::kvGet('auto_move:' . $w['mint'], 0);
            if ($recent < time() - 7200) {
                Db::kvSet('auto_move:' . $w['mint'], time());
                $investigated[] = $w['mint'];
                $res = Agent::run('why did ' . $w['symbol'] . ' move', null, ['kind' => 'move', 'mint' => $w['mint'], 'source' => 'watch']);
                $runId = $res['ok'] ? $res['id'] : null;
            }
        }
        foreach ($msgs as $m) {
            Db::exec('INSERT INTO alerts (client, watch_id, mint, symbol, kind, message, run_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $w['client'], $w['id'], $w['mint'], $w['symbol'], $m[0], $m[1], $runId, json_enc(['now' => $now, 'last' => $last, 'base' => $base]), time(),
            ]);
            Db::activity('alert', $m[1], $runId, ['mint' => $w['mint']]);
            $exit = Agent::publicUrl('/exit?mint=' . $w['mint']);
            Notify::send('Proofhound alert: ' . $w['symbol'], $m[1] . "\nExit in one tap: " . $exit, $runId ? Agent::publicUrl('/r/' . $runId) : '');
            self::toChat($w['client'], $m[1] . ($runId ? ' The agent investigated it; the report is one tap away.' : ''), $w['mint'], $runId, $w['symbol'] . ' alert');
        }
        // After an alert the new state becomes the reference, so one move alerts once.
        if ($msgs || $since === 'since the last check') {
            Db::exec('UPDATE watch SET last_state = ?, last_check = ? WHERE id = ?', [json_enc($now + $last), time(), $w['id']]);
        }
        return count($msgs);
    }

    // ---- Real-time: called by the CoinGecko WebSocket worker (bin/stream.mjs) ----

    public static function streamTargets(): array
    {
        $out = [];
        foreach (Db::all('SELECT mint, rules, last_state FROM watch') as $r) {
            $rules = json_decode($r['rules'], true) ?: self::rules();
            $last = json_decode($r['last_state'], true) ?: [];
            $m = $r['mint'];
            if (!isset($out[$m])) {
                $out[$m] = ['mint' => $m, 'ref' => isset($last['price']) ? $last['price'] : null, 'liq' => isset($last['liq']) ? $last['liq'] : null, 'move' => 100.0, 'liq_drop' => 100.0];
            }
            $out[$m]['move'] = min($out[$m]['move'], (float) $rules['move_pct']);
            $out[$m]['liq_drop'] = min($out[$m]['liq_drop'], (float) $rules['liq_drop_pct']);
        }
        return array_values($out);
    }

    public static function streamHit(string $mint, $price, $liq): array
    {
        $rows = Db::all('SELECT * FROM watch WHERE mint = ?', [$mint]);
        $alerts = 0;
        $investigated = [];
        foreach ($rows as $w) {
            $last = json_decode($w['last_state'], true) ?: [];
            $now = ['price' => num($price), 'liq' => num($liq), 'at' => time(), 'via' => 'stream'] + $last;
            $now['price'] = num($price);
            $now['liq'] = num($liq);
            $alerts += self::evaluate($w, $now, $investigated, 'in real time');
        }
        return ['alerts' => $alerts, 'investigated' => count($investigated)];
    }
}
