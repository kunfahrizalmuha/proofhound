<?php
namespace Proofhound;

// The AI chat at /chat. Each chat is its own brain: the assistant (Skills\Ask in chat mode) sees only
// this chat's earlier turns. Chats belong to the browser's client id. The assistant may read the
// wallet connected on the site, or act with it, only after the user approves in the chat: reading
// needs a share, and every trade (practice or from the wallet) waits as an action until the user
// approves it; a wallet swap is then built fresh, checked, and signed by the user's own wallet.
// Contract: docs/CHAT_API.md.
final class Chat
{
    const HISTORY_TURNS = 6;

    public static function migrate(\PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS chats (id TEXT PRIMARY KEY, client TEXT NOT NULL, title TEXT, wallet TEXT, created_at INTEGER, updated_at INTEGER)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS chats_client ON chats(client, updated_at)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id TEXT NOT NULL, role TEXT NOT NULL, text TEXT, run_id TEXT, data TEXT, created_at INTEGER)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS chat_messages_chat ON chat_messages(chat_id, id)');
    }

    public static function handle(string $rest, string $method, string $client): void
    {
        if ($client === '') {
            Web::json(['ok' => false, 'error' => 'Missing client ID. Reload the page.'], 400);
            return;
        }
        $in = json_decode((string) file_get_contents('php://input'), true) ?: [];
        if ($rest === '') {
            if ($method === 'POST') {
                if (!Db::allowKey('chat-new:' . $client, 30, 3600)) {
                    Web::json(['ok' => false, 'error' => 'Too many new chats in an hour. Reuse one from the list.'], 429);
                    return;
                }
                $id = rid(6);
                Db::exec('INSERT INTO chats (id, client, title, wallet, created_at, updated_at) VALUES (?, ?, ?, NULL, ?, ?)', [$id, $client, 'New chat', time(), time()]);
                Web::json(['ok' => true, 'chat' => self::chatOut(self::get($id, $client))]);
                return;
            }
            $rows = Db::all('SELECT * FROM chats WHERE client = ? ORDER BY updated_at DESC LIMIT 50', [$client]);
            Web::json(['ok' => true, 'chats' => array_map([self::class, 'chatOut'], $rows)]);
            return;
        }
        if (!preg_match('#^([a-z0-9]{6,16})(?:/(message|wallet|action))?$#', $rest, $m)) {
            Web::json(['ok' => false, 'error' => 'Unknown chat request.'], 404);
            return;
        }
        $chat = self::get($m[1], $client);
        if (!$chat) {
            Web::json(['ok' => false, 'error' => 'This chat does not exist in this browser.'], 404);
            return;
        }
        $op = isset($m[2]) ? $m[2] : '';
        if ($op === '' && $method === 'DELETE') {
            Db::exec('DELETE FROM chat_messages WHERE chat_id = ?', [$chat['id']]);
            Db::exec('DELETE FROM chats WHERE id = ?', [$chat['id']]);
            Web::json(['ok' => true]);
            return;
        }
        if ($op === '') {
            $msgs = Db::all('SELECT * FROM chat_messages WHERE chat_id = ? ORDER BY id LIMIT 400', [$chat['id']]);
            Web::json(['ok' => true, 'chat' => self::chatOut($chat), 'messages' => array_map([self::class, 'messageOut'], $msgs)]);
            return;
        }
        if ($method !== 'POST') {
            Web::json(['ok' => false, 'error' => 'Use POST.'], 405);
            return;
        }
        if ($op === 'wallet') {
            self::share($chat, isset($in['wallet']) ? $in['wallet'] : null);
            return;
        }
        if ($op === 'action') {
            self::action($chat, $client, $in);
            return;
        }
        self::message($chat, $client, $in);
    }

    // ---------- A turn ----------

    private static function message(array $chat, string $client, array $in): void
    {
        $text = trim(mb_substr((string) (isset($in['text']) ? $in['text'] : ''), 0, 1000));
        if ($text === '') {
            Web::json(['ok' => false, 'error' => 'Type a question first.'], 422);
            return;
        }
        if (!Db::allowKey('chat-msg:' . $client, 30, 600) || !Db::allow('agent', (int) env('RATE_AGENT_PER_10MIN', 20) * 2, 600)) {
            Web::json(['ok' => false, 'error' => 'That is a lot of questions in ten minutes. Wait a little, then ask again.'], 429);
            return;
        }
        $known = isset($in['wallet']) && is_sol_address((string) $in['wallet']) ? (string) $in['wallet'] : null;
        $history = self::history($chat['id']);
        $uid = self::add($chat['id'], 'user', $text);
        if ((string) $chat['title'] === 'New chat') {
            Db::exec('UPDATE chats SET title = ? WHERE id = ?', [mb_strimwidth(preg_replace('/\s+/', ' ', $text), 0, 60, '...'), $chat['id']]);
        }
        Db::exec('UPDATE chats SET updated_at = ? WHERE id = ?', [time(), $chat['id']]);

        $token = rid(8);
        $seq = 0;
        $emit = function ($type, $data) use ($token, &$seq) {
            $seq++;
            Db::exec('INSERT INTO job_events (token, seq, type, data, created_at) VALUES (?, ?, ?, ?, ?)', [$token, $seq, $type, json_enc($data), time()]);
        };
        $emit('start', ['q' => $text, 'kind' => 'chat']);
        Web::finishEarly(['ok' => true, 'token' => $token, 'user' => self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$uid]))]);

        // Only step events reach the page during the turn: its own reply comes as one chat event.
        $steps = function ($type, $data) use ($emit) {
            if ($type === 'step') {
                $emit('step', ['label' => isset($data['label']) ? $data['label'] : '', 'status' => isset($data['status']) ? $data['status'] : 'running', 'detail' => isset($data['detail']) ? $data['detail'] : '']);
            }
        };
        try {
            $res = Agent::run($text, $steps, [
                'kind' => 'ask', 'client' => $client, 'source' => 'chat', 'ip' => ip_hash(), 'no_anchor' => true,
                'chat' => $chat['id'], 'history' => $history, 'wallet' => $chat['wallet'] ?: null, 'wallet_known' => $known,
                'last_mint' => self::lastMint($chat['id']),
            ]);
        } catch (\Throwable $e) {
            error_log('chat: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            $res = ['ok' => false, 'error' => 'The assistant hit an internal error. It was logged.'];
        }
        if (!$res['ok']) {
            $err = (string) $res['error'];
            if (preg_match('/rate limit|tokens per day|daily limit|busy \(rate limited\)/i', $err)) {
                $err = 'The AI model is busy or out of its free quota right now. Try again in a few minutes.';
            }
            $id = self::add($chat['id'], 'event', $err);
            $emit('error', ['message' => $err, 'event' => self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$id]))]);
            return;
        }
        $rep = $res['report'];
        $actions = [];
        foreach ((array) dig($rep, 'data.pending', []) as $i => $a) {
            $a['index'] = $i;
            $a['status'] = 'waiting';
            if ($a['type'] === 'wallet_access') {
                $a['question'] = $text;
            }
            $actions[] = $a;
        }
        $id = self::add($chat['id'], 'assistant', (string) $rep['summary'], $rep['id'], ['actions' => $actions, 'grounding' => $rep['grounding']]);
        Db::exec('UPDATE chats SET updated_at = ? WHERE id = ?', [time(), $chat['id']]);
        $emit('chat', ['message' => self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$id]))]);
    }

    // The token the chat last looked at, so "and its chart?" needs no name.
    private static function lastMint(string $chatId)
    {
        foreach (Db::all("SELECT run_id FROM chat_messages WHERE chat_id = ? AND role = 'assistant' AND run_id IS NOT NULL ORDER BY id DESC LIMIT 4", [$chatId]) as $r) {
            $rep = Store::report((string) $r['run_id']);
            foreach ((array) dig($rep, 'data.panels', []) as $pn) {
                if (!empty($pn['subject']['mint']) && is_sol_address((string) $pn['subject']['mint'])) {
                    return (string) $pn['subject']['mint'];
                }
            }
            if ($rep && !empty($rep['subject']['mint'])) {
                return (string) $rep['subject']['mint'];
            }
        }
        return null;
    }

    // This chat's earlier turns, oldest first, as plain text: numbers in them are context, not facts.
    private static function history(string $chatId): array
    {
        $rows = Db::all("SELECT role, text FROM chat_messages WHERE chat_id = ? AND role IN ('user', 'assistant') ORDER BY id DESC LIMIT ?", [$chatId, self::HISTORY_TURNS * 2]);
        $out = [];
        foreach (array_reverse($rows) as $r) {
            $t = trim(preg_replace('/\s*\[E\d+\]/', '', Markdown::plain((string) $r['text'])));
            $out[] = ['role' => $r['role'], 'content' => mb_strimwidth($t, 0, 900, "\u{2026}")];
        }
        return $out;
    }

    // ---------- Sharing the wallet ----------

    private static function share(array $chat, $wallet): void
    {
        $w = $wallet !== null && is_sol_address((string) $wallet) ? (string) $wallet : null;
        if ($wallet !== null && !$w) {
            Web::json(['ok' => false, 'error' => 'That is not a Solana wallet address.'], 422);
            return;
        }
        Db::exec('UPDATE chats SET wallet = ?, updated_at = ? WHERE id = ?', [$w, time(), $chat['id']]);
        $id = self::add($chat['id'], 'event', $w ? 'You shared wallet ' . short_addr($w) . ' with this chat. The assistant can read it; any trade still waits for your approval and your signature.' : 'You stopped sharing your wallet with this chat.');
        Web::json(['ok' => true, 'chat' => self::chatOut(self::get($chat['id'], $chat['client'])), 'message' => self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$id]))]);
    }

    // ---------- Actions that wait for the user ----------

    private static function action(array $chat, string $client, array $in): void
    {
        $msg = Db::one('SELECT * FROM chat_messages WHERE id = ? AND chat_id = ?', [(int) (isset($in['message_id']) ? $in['message_id'] : 0), $chat['id']]);
        $data = $msg ? (json_decode((string) $msg['data'], true) ?: []) : [];
        $i = (int) (isset($in['index']) ? $in['index'] : -1);
        if (!$msg || !isset($data['actions'][$i])) {
            Web::json(['ok' => false, 'error' => 'That action is not in this chat.'], 404);
            return;
        }
        $a = $data['actions'][$i];
        $decision = (string) (isset($in['decision']) ? $in['decision'] : '');
        $set = function ($status, $extra = []) use (&$data, $i, $msg) {
            $data['actions'][$i] = array_merge($data['actions'][$i], ['status' => $status], $extra);
            Db::exec('UPDATE chat_messages SET data = ? WHERE id = ?', [json_enc($data), $msg['id']]);
        };
        $event = function ($text) use ($chat) {
            $id = self::add($chat['id'], 'event', $text);
            return self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$id]));
        };
        if ($decision === 'signed' && $a['type'] === 'wallet_swap' && $a['status'] === 'signing') {
            $sig = (string) (isset($in['signature']) ? $in['signature'] : '');
            if (!preg_match('/^[1-9A-HJ-NP-Za-km-z]{64,90}$/', $sig)) {
                Web::json(['ok' => false, 'error' => 'That is not a transaction signature.'], 422);
                return;
            }
            $set('done', ['signature' => $sig]);
            Web::json(['ok' => true, 'message' => $event('Sent from your wallet. Transaction ' . short_addr($sig, 6, 6) . ' on Solana: https://solscan.io/tx/' . $sig)]);
            return;
        }
        // A swap waiting for a signature may be approved again (after a reload it needs a fresh transaction) or dropped.
        if ($a['status'] !== 'waiting' && !($a['status'] === 'signing' && in_array($decision, ['approve', 'deny'], true))) {
            Web::json(['ok' => false, 'error' => 'This action was already handled.'], 409);
            return;
        }
        if ($decision === 'deny') {
            $set('denied');
            Web::json(['ok' => true, 'message' => $event('Not done: ' . lcfirst((string) $a['title']) . '.')]);
            return;
        }
        if ($decision !== 'approve') {
            Web::json(['ok' => false, 'error' => 'Approve or deny.'], 422);
            return;
        }
        if ($a['type'] === 'wallet_access') {
            $w = isset($in['wallet']) && is_sol_address((string) $in['wallet']) ? (string) $in['wallet'] : (isset($a['address']) ? (string) $a['address'] : '');
            if (!is_sol_address($w)) {
                Web::json(['ok' => false, 'error' => 'Connect a wallet on this site first.'], 422);
                return;
            }
            Db::exec('UPDATE chats SET wallet = ?, updated_at = ? WHERE id = ?', [$w, time(), $chat['id']]);
            $set('done');
            Web::json(['ok' => true, 'chat' => self::chatOut(self::get($chat['id'], $client)), 'message' => $event('You shared wallet ' . short_addr($w) . ' with this chat.'), 'resend' => isset($a['question']) ? (string) $a['question'] : '']);
            return;
        }
        @set_time_limit(120);
        // Each approval checks the token and asks Jupiter for a quote, so approvals count against a limit per chat
        // client and per visitor address (a client ID is easy to change). A swap waiting to be signed counts again.
        if (in_array($a['type'], ['demo_swap', 'wallet_swap'], true) && (!Db::allowKey('chat-act:' . $client, 20, 600) || !Db::allow('chat-act', 30, 600))) {
            Web::json(['ok' => false, 'error' => 'Too many trades in ten minutes. Wait a little.'], 429);
            return;
        }
        if ($a['type'] === 'demo_swap') {
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => (string) $a['sell'], 'out' => (string) $a['buy'], 'amount' => (float) $a['amount'], 'max_risk' => isset($a['max_risk']) ? $a['max_risk'] : 'Moderate', 'actor' => 'agent', 'source' => 'chat', 'no_llm' => true, 'no_anchor' => true]);
            if (!$res['ok']) {
                $set('failed');
                Web::json(['ok' => true, 'message' => $event('The practice trade was not made: ' . $res['error'])]);
                return;
            }
            $r = $res['report'];
            $done = $r['data']['decision'] === 'EXECUTE';
            $set($done ? 'done' : 'failed', ['run' => $r['id']]);
            $id = self::add($chat['id'], 'assistant', (string) $r['summary'], $r['id'], ['actions' => [], 'grounding' => $r['grounding']]);
            Web::json(['ok' => true, 'message' => self::messageOut(Db::one('SELECT * FROM chat_messages WHERE id = ?', [$id]))]);
            return;
        }
        if ($a['type'] === 'wallet_swap') {
            $w = (string) $chat['wallet'];
            if (!is_sol_address($w)) {
                Web::json(['ok' => false, 'error' => 'Share your wallet with this chat first.'], 422);
                return;
            }
            // Built fresh at approval time, so the transaction's blockhash has not expired by the time it is signed.
            $res = Agent::run('swap', null, ['kind' => 'swap', 'client' => $client, 'mode' => 'mainnet', 'account' => $w, 'in' => (string) $a['sell'], 'out' => (string) $a['buy'], 'amount' => (float) $a['amount'], 'max_risk' => isset($a['max_risk']) ? $a['max_risk'] : 'Moderate', 'actor' => 'agent', 'source' => 'chat', 'no_llm' => true, 'no_anchor' => true]);
            $tx = $res['ok'] ? dig($res['report'], 'data.transaction') : null;
            if (!$tx) {
                $set('failed', $res['ok'] ? ['run' => $res['report']['id']] : []);
                Web::json(['ok' => true, 'message' => $event('The swap was not built: ' . ($res['ok'] ? Markdown::plain((string) $res['report']['summary']) : $res['error']))]);
                return;
            }
            $set('signing', ['run' => $res['report']['id']]);
            Web::json(['ok' => true, 'transaction' => $tx, 'report' => $res['report']['id'], 'message' => $event('Checked and built. Your wallet asks you to sign it; nothing is sent until you do.')]);
            return;
        }
        Web::json(['ok' => false, 'error' => 'Unknown action.'], 422);
    }

    // ---------- Storage and output ----------

    private static function get(string $id, string $client)
    {
        return Db::one('SELECT * FROM chats WHERE id = ? AND client = ?', [$id, $client]);
    }

    private static function add(string $chatId, string $role, string $text, $runId = null, array $data = []): int
    {
        Db::exec('INSERT INTO chat_messages (chat_id, role, text, run_id, data, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$chatId, $role, $text, $runId, $data ? json_enc($data) : null, time()]);
        return (int) Db::one('SELECT MAX(id) AS id FROM chat_messages WHERE chat_id = ?', [$chatId])['id'];
    }

    public static function chatOut(array $c): array
    {
        // Titles saved before 1.5.13 end in an ellipsis character; they read with three dots like new ones.
        return ['id' => $c['id'], 'title' => str_replace("\u{2026}", '...', (string) $c['title']), 'updated_at' => (int) $c['updated_at'], 'wallet' => $c['wallet'] ?: null];
    }

    public static function messageOut(array $m): array
    {
        $data = json_decode((string) $m['data'], true) ?: [];
        $actions = [];
        foreach (isset($data['actions']) ? $data['actions'] : [] as $a) {
            $out = ['index' => (int) $a['index'], 'type' => $a['type'], 'status' => $a['status'] === 'signing' ? 'waiting' : $a['status'], 'title' => (string) $a['title'], 'detail' => (string) $a['detail']];
            foreach (['address', 'sell', 'buy', 'amount'] as $k) {
                if (isset($a[$k])) {
                    $out[$k] = $a[$k];
                }
            }
            $actions[] = $out;
        }
        return [
            'id' => (int) $m['id'],
            'role' => $m['role'],
            'text' => (string) $m['text'],
            'html' => $m['role'] === 'assistant' ? self::answerHtml((string) $m['text'], $m['run_id']) : null,
            'run' => $m['run_id'] ?: null,
            'grounding' => isset($data['grounding']) ? ['grounded' => (int) $data['grounding']['grounded'], 'total' => (int) $data['grounding']['total']] : null,
            'actions' => $actions,
            'created_at' => (int) $m['created_at'],
        ];
    }

    // Words for the tools, as the cards name them.
    const TOOL_NAMES = ['investigate_token' => 'Token check', 'explain_move' => 'Why it moved', 'guard_swap' => 'Check before you buy', 'compare_tokens' => 'Compare tokens', 'wallet_xray' => 'Wallet scan', 'market_brief' => "Today's summary", 'crypto_news' => 'News', 'new_pools' => 'New tokens, checked', 'coin_overview' => 'Coin overview'];
    // The report kind behind each built-in tool, for its icon on the cards (registry agents carry their own).
    const TOOL_KINDS = ['investigate_token' => 'token', 'coin_overview' => 'token', 'explain_move' => 'move', 'guard_swap' => 'guard', 'compare_tokens' => 'compare', 'wallet_xray' => 'wallet', 'new_pools' => 'scout', 'market_brief' => 'brief', 'crypto_news' => 'news', 'hot_themes' => 'narrative', 'stablecoin_check' => 'depeg', 'smart_money' => 'smart', 'post_mortem' => 'postmortem', 'backtest_rules' => 'backtest'];

    // What to offer next for a token, as [label, question].
    const NEXT_TOKEN = ['chart_check' => ['Chart', 'Show the chart of %s'], 'investigate_token' => ['Is it safe?', 'Is %s safe?'], 'rug_pull_watch' => ['Rug pull watch', 'Rug pull watch on %s'], 'top_traders' => ['Top traders', 'Who made money on %s?'], 'price_swings' => ['Price swings', 'How volatile is %s?'], 'supply_check' => ['Supply', 'Supply check of %s'], 'explain_move' => ['Why it moved', 'Why did %s move?'], 'whale_tracker' => ['Whales', 'Whale watch on %s']];

    // The cards under an answer: one per agent that ran, each with its verdict, charts, checks and a table,
    // then buttons that ask the next question.
    private static function panelsHtml(array $panels, array $rep): string
    {
        if (!$panels) {
            return '';
        }
        $byId = [];
        foreach ($rep['evidence'] as $e) {
            $byId[$e['id']] = $e;
        }
        $out = '';
        $usedTools = [];
        $sym = '';
        $isToken = false;
        foreach ($panels as $pn) {
            $usedTools[] = (string) $pn['tool'];
            $S = $pn['subject'];
            if ($sym === '' && !empty($S['mint']) && !empty($S['symbol'])) {
                $sym = strtoupper(ltrim((string) $S['symbol'], '$'));
                $isToken = true;
            }
            $reg = \Proofhound\Skills\Registry::byField('mcp', (string) $pn['tool']);
            $kind = $reg ? $reg['label'] : (isset(self::TOOL_NAMES[$pn['tool']]) ? self::TOOL_NAMES[$pn['tool']] : (string) $pn['title']);
            $who = trim((string) $S['symbol']) !== '' && !in_array((string) $S['symbol'], ['ASK', 'NEWS', 'LISTINGS', 'LAUNCHPAD', 'DEXES', 'REGIME', 'NETWORK', 'BRIEF', 'SCOUT', 'WALLET'], true)
                ? strtoupper(ltrim((string) $S['symbol'], '$')) . (trim((string) $S['name']) !== '' && strcasecmp((string) $S['name'], (string) $S['symbol']) !== 0 ? ', ' . mb_strimwidth((string) $S['name'], 0, 40, "...") : '')
                : '';
            $badge = '';
            if (!empty($pn['risk'])) {
                $badge = level_badge($pn['risk']['level'], $pn['risk']['score']);
            } elseif (!empty($pn['decision']) && in_array($pn['decision'], ['ALLOW', 'WARN', 'BLOCK'], true)) {
                $dw = ['ALLOW' => ['pass', 'Looks OK to buy'], 'WARN' => ['warn', 'Be careful'], 'BLOCK' => ['fail', 'Do not buy']][$pn['decision']];
                $badge = '<span class="st st-' . $dw[0] . '">' . icon(['pass' => 'circle-check', 'warn' => 'triangle-alert', 'fail' => 'circle-x'][$dw[0]]) . '<span>' . e($dw[1]) . '</span></span>';
            }
            // A card with nothing to show (no chart, check, table or verdict) would be a title and a credit line.
            $hasTable = !empty($pn['table']) && !empty($pn['table']['rows']);
            if (empty($pn['charts']) && empty($pn['checks']) && !$hasTable && $badge === '') {
                continue;
            }
            $out .= '<section class="cpanel" data-tool="' . e($pn['tool']) . '">';
            $out .= '<header class="cpanel-h">' . (!empty($S['image']) ? token_img($S['image'], '', 32) : '<span class="cpanel-ico" aria-hidden="true">' . icon(feature_icon($reg ? $reg['kind'] : (isset(self::TOOL_KINDS[$pn['tool']]) ? self::TOOL_KINDS[$pn['tool']] : 'token'))) . '</span>')
                . '<div class="cpanel-id"><p class="cpanel-kind">' . e($kind) . '</p>' . ($who !== '' ? '<p class="cpanel-who">' . e($who) . '</p>' : '') . '</div>' . $badge . '</header>';
            foreach ((array) $pn['charts'] as $ch) {
                $fmt = null;
                if ($ch['kind'] === 'pct') {
                    $fmt = function ($v) {
                        return Format::pct($v);
                    };
                } elseif ($ch['kind'] === 'count') {
                    $fmt = function ($v) {
                        return number_format($v);
                    };
                } elseif ($ch['kind'] === 'sol') {
                    $fmt = function ($v) {
                        return rtrim(rtrim(number_format($v, 4, '.', ','), '0'), '.') . ' SOL';
                    };
                }
                $out .= '<figure class="cpanel-chart"><figcaption>' . e($ch['title']) . '</figcaption>' . View::chart($ch['points'], ['label' => $ch['label'], 'kind' => $ch['kind'], 'date' => $ch['date'], 'fmt' => $fmt]) . '</figure>';
            }
            $n = $pn['counts'];
            if ($pn['checks']) {
                $out .= '<p class="cpanel-count">' . (int) $n['pass'] . ' passed, ' . (int) $n['warn'] . ' need care, ' . (int) $n['fail'] . ' failed</p><ul class="cpanel-checks">';
                foreach ($pn['checks'] as $c) {
                    $out .= '<li class="ck ck-' . e($c['status']) . '">' . status_badge($c['status']) . '<div><p class="ck-l">' . e($c['label']) . '</p><p class="ck-d">' . inline_md($c['detail']) . '</p></div></li>';
                }
                $out .= '</ul>';
            }
            if ($hasTable) {
                $tb = $pn['table'];
                $out .= '<div class="cpanel-table"><p class="cpanel-th">' . e($tb['title']) . '</p><div class="table-scroll"><table class="t"><thead><tr>';
                foreach ($tb['cols'] as $col) {
                    $col = is_array($col) ? $col : ['t' => $col];
                    $out .= '<th scope="col"' . (!empty($col['num']) ? ' class="num"' : '') . '>' . e($col['t']) . '</th>';
                }
                $out .= '</tr></thead><tbody>';
                foreach ($tb['rows'] as $row) {
                    $out .= '<tr>';
                    foreach ($row as $i => $c) {
                        $col = isset($tb['cols'][$i]) && is_array($tb['cols'][$i]) ? $tb['cols'][$i] : [];
                        $out .= '<td' . (!empty($col['num']) ? ' class="num"' : '') . '>' . cell($c, $byId) . '</td>';
                    }
                    $out .= '</tr>';
                }
                $out .= '</tbody></table></div>' . (!empty($tb['more']) ? '<p class="cpanel-more">' . (int) $tb['more'] . ' more in the full report.</p>' : '') . '</div>';
            }
            $out .= '<p class="cpanel-credit">' . ($pn['tool'] === 'solana_network' ? 'Read on Solana' : 'Data by CoinGecko API') . '</p></section>';
        }
        $out = $out !== '' ? '<div class="cpanels">' . $out . '</div>' : '';
        // What to ask next about the same token.
        if ($isToken && $sym !== '') {
            $chips = '';
            foreach (self::NEXT_TOKEN as $tool => $x) {
                if (!in_array($tool, $usedTools, true)) {
                    $chips .= '<button type="button" class="chip" data-chat-ask="' . e(sprintf($x[1], $sym)) . '">' . e($x[0]) . '</button>';
                }
            }
            $chips .= '<button type="button" class="chip" data-chat-ask="' . e('Check a 1 SOL buy of ' . $sym) . '">Check a buy</button>';
            $out .= '<div class="cnext"><span class="cnext-h">Ask next about ' . e($sym) . '</span>' . $chips . '</div>';
        }
        return $out;
    }

    // The answer with its evidence tags as buttons, and the ledger they open, from the report it came from.
    private static function answerHtml(string $text, $runId): string
    {
        require_once __DIR__ . '/view_helpers.php';
        $rep = $runId ? Store::report((string) $runId) : null;
        $html = '<div class="prose chat-prose">' . Markdown::render($text) . '</div>';
        if (!$rep) {
            return '<div class="chat-answer">' . $html . '</div>';
        }
        $panels = (array) dig($rep, 'data.panels', []);
        $html .= self::panelsHtml($panels, $rep);
        preg_match_all('/\bE\d+\b/', $text . ' ' . json_enc($panels), $mm);
        $want = array_flip($mm[0]);
        $byId = [];
        foreach ($rep['evidence'] as $e) {
            $byId[$e['id']] = $e;
        }
        foreach (array_keys($want) as $id) {
            if (isset($byId[$id]['inputs'])) {
                foreach ((array) $byId[$id]['inputs'] as $x) {
                    $want[$x] = true;
                }
            }
        }
        $ev = [];
        $calls = [];
        foreach ($rep['evidence'] as $e) {
            if (isset($want[$e['id']])) {
                $ev[] = $e;
                if (!empty($e['call'])) {
                    $calls[$e['call']] = true;
                }
            }
        }
        $cl = [];
        foreach ($rep['calls'] as $c) {
            if (isset($calls[$c['id']])) {
                $cl[] = $c;
            }
        }
        return '<div class="chat-answer" data-ledger-scope data-report="' . e($rep['id']) . '">' . $html . '<script type="application/json" class="ledger-data">' . json_script(['report' => $rep['id'], 'evidence' => $ev, 'calls' => $cl]) . '</script></div>';
    }
}
