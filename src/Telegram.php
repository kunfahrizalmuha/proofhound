<?php
namespace Proofhound;

// Telegram bot with inline buttons: every Proofhound feature is reachable here.
// A tap never adds a message: the bot edits the message the button sits on
// (loading state, live agent steps, then the result). A typed command gets one
// reply that is edited in place the same way. When a button needs input (a
// wallet, a question, a signature), the bot asks for it and the next message
// is used as that input. Works by long polling or by webhook. Each chat has
// its own watchlist; a web watchlist can be linked so its alerts arrive here.
class Telegram
{
    const QUICK = [
        'BONK' => 'DezXAZ8z7PnrnRJjz3wXBoRgixCa6xjnB7YaB1pPB263',
        'JUP' => 'JUPyiwrYJFskUPiHa7hkeR8VUtAeFoSYbKedZNsDvCN',
        'WIF' => 'EKpQGSJtjMFqKZ9KQanSqYXRcF8fBopzLHYxdM65zcjm',
        'PENGU' => '2zMMhcVQEXDtdE6vsFS7S7D5oUodfJHE8vd1gnBouauv',
        'POPCAT' => '7GCihgDB8fe6KNjn2MYtkzZcRjQy3t9GHdC8uHYmW2hr',
        'TRUMP' => '6p6xgHyF7AeE6TZkSmFsko444wqoP15icUSqi2jfGiPN',
    ];
    const PAIRS = ['BONK|WIF', 'PENGU|POPCAT', 'WIF|POPCAT', 'JUP|TRUMP', 'BONK|WIF|PENGU'];
        const MENU = ["Menu", 'm'];
    // Report titles with today's names come from title_plain() in src/helpers.php, shared with the website.

    private static function rgName(array $rg): string
    {
        return (string) $rg['label'];
    }

    private static function rgBlurb(array $rg): string
    {
        return (string) $rg['blurb'];
    }

    // A question someone asked is its own title and is shown as they wrote it.
    private static function plainTitle($title, $kind = ''): string
    {
        return $kind === 'ask' ? (string) $title : title_plain($title);
    }

    // A short title for a button: the plain title without its feature name in front.
    private static function btnTitle($title, int $max, $kind = ''): string
    {
        return mb_substr($kind === 'ask' ? (string) $title : preg_replace('/^(Rule robot|AI robot|Check before you buy): /', '', self::plainTitle($title)), 0, $max);
    }

    // What a past decision was, in the words the rest of the bot uses.
    private static function outcomeName(string $kind, string $label): string
    {
        $names = [
            'scout' => ['New tokens', ['keep' => 'passed', 'drop' => 'turned down']],
            'trade' => ['Rule robot', ['BUY' => 'bought', 'SKIP' => 'skipped']],
            'trade_ai' => ['AI robot', ['BUY' => 'bought', 'SKIP' => 'skipped']],
            'guard' => ['Check before you buy', ['ALLOW' => 'looks OK to buy', 'WARN' => 'be careful', 'BLOCK' => 'do not buy']],
            'token' => ['Token check', ['Low' => 'Low risk', 'Moderate' => 'Moderate risk', 'High' => 'High risk', 'Critical' => 'Critical risk']],
        ];
        if (!isset($names[$kind])) {
            return ucfirst(str_replace('_', ' ', $kind)) . ': ' . $label;
        }
        return $names[$kind][0] . ': ' . (isset($names[$kind][1][$label]) ? $names[$kind][1][$label] : $label);
    }

    // ---------- Transport ----------

    public static function enabled(): bool
    {
        return (bool) env('TELEGRAM_BOT_TOKEN');
    }

    public static function base(): string
    {
        return rtrim(env('TELEGRAM_API_BASE', 'https://api.telegram.org'), '/');
    }

    // The webhook's secret header: TELEGRAM_WEBHOOK_SECRET when it is long enough, otherwise derived from the
    // random server secret. Never a default anyone could compute.
    public static function secret(): string
    {
        $s = (string) env('TELEGRAM_WEBHOOK_SECRET', '');
        return strlen($s) >= 16 ? $s : substr(hash_hmac('sha256', 'tg-webhook', server_secret()), 0, 40);
    }

    public static function api(string $method, array $params, int $timeout = 15): array
    {
        $r = Http::request('POST', self::base() . '/bot' . env('TELEGRAM_BOT_TOKEN') . '/' . $method, ['Content-Type: application/json'], json_enc($params), $timeout);
        $j = json_decode($r['body'], true);
        return ['ok' => $r['status'] === 200 && !empty($j['ok']), 'result' => isset($j['result']) ? $j['result'] : null, 'error' => isset($j['description']) ? $j['description'] : $r['error']];
    }

    public static function username(): string
    {
        return (string) (env('TELEGRAM_BOT_USERNAME') ?: Db::kvGet('tg_username', 'proofhoundbot'));
    }

    // Deep link into the bot, for the website: ?start=r_<report>, k_<mint>, l_<web client>.
    public static function link(string $start = ''): string
    {
        return 'https://t.me/' . self::username() . ($start !== '' ? '?start=' . $start : '');
    }

    private static function h($s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // Telegram counts the visible text, not the markup: links and tags are free. Only an overlong
    // visible text is shortened, and then as plain text so no tag is ever cut in half.
    private static function cut(string $html): string
    {
        $visible = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        if (mb_strlen($visible) <= 4000) {
            return $html;
        }
        return self::h(mb_substr($visible, 0, 3990)) . '...';
    }

    // A screen is [html, rows of buttons]. Buttons: [label, callback] or [label, 'url' => link].
    private static function markup(array $rows): array
    {
        $kb = [];
        foreach ($rows as $row) {
            $r = [];
            foreach ($row as $b) {
                if (isset($b['url'])) {
                    if (strpos($b['url'], 'https://') === 0) {
                        $r[] = ['text' => $b[0], 'url' => $b['url']];
                    }
                } else {
                    $r[] = ['text' => $b[0], 'callback_data' => substr($b[1], 0, 64)];
                }
            }
            if ($r) {
                $kb[] = $r;
            }
        }
        return ['inline_keyboard' => $kb];
    }

    // The banner is a large link preview above the text, so the menu stays a text message that buttons can edit.
    public static function bannerUrl()
    {
        $f = PH_ROOT . '/public/assets/img/tg-banner.png';
        $u = Agent::publicUrl('/assets/img/tg-banner.png');
        return strpos($u, 'https://') === 0 && is_file($f) ? $u . '?v=' . filemtime($f) : null;
    }

    private static function preview(array $screen): array
    {
        if (!empty($screen[2]['preview'])) {
            return ['url' => $screen[2]['preview'], 'prefer_large_media' => true, 'show_above_text' => true];
        }
        $banner = !empty($screen[2]['banner']) ? self::bannerUrl() : null;
        return $banner ? ['url' => $banner, 'prefer_large_media' => true, 'show_above_text' => true] : ['is_disabled' => true];
    }

    public static function show($chat, array $screen)
    {
        $r = self::api('sendMessage', ['chat_id' => $chat, 'text' => self::cut($screen[0]), 'parse_mode' => 'HTML', 'link_preview_options' => self::preview($screen), 'reply_markup' => self::markup(isset($screen[1]) ? $screen[1] : [])]);
        return $r['ok'] ? (int) $r['result']['message_id'] : null;
    }

    public static function edit($chat, $msgId, array $screen): void
    {
        if (!$msgId) {
            self::show($chat, $screen);
            return;
        }
        $r = self::api('editMessageText', ['chat_id' => $chat, 'message_id' => $msgId, 'text' => self::cut($screen[0]), 'parse_mode' => 'HTML', 'link_preview_options' => self::preview($screen), 'reply_markup' => self::markup(isset($screen[1]) ? $screen[1] : [])]);
        if (!$r['ok'] && stripos((string) $r['error'], 'not modified') === false) {
            self::show($chat, $screen); // the message is gone or too old to edit
        }
    }

    // Plain text with a menu button: messages from other parts of the agent.
    public static function send($chatId, string $text, array $rows = []): void
    {
        $rows[] = [self::MENU];
        self::show($chatId, [self::h($text), $rows]);
    }

    public static function alert($chatId, string $title, string $body, $mint = null, $runId = null): void
    {
        $rows = [];
        if ($mint) {
            $rows[] = [["Why it moved", 'y:' . $mint], ["Is it safe?", 'k:' . $mint]];
            $rows[] = [["Sell in one tap", 'url' => Agent::publicUrl('/exit?mint=' . $mint)]];
        }
        if ($runId) {
            $rows[] = [["See the report", 'r:' . $runId]];
        }
        $rows[] = [self::MENU];
        self::show($chatId, ["<b>" . self::h($title) . "</b>\n\n" . self::h($body), $rows]);
    }

    // The weekly report card of a followed wallet, from its Portfolio coach and Money trail reports. Every number is an
    // evidence display from those reports (and last week's coach report for the comparison).
    public static function walletCard(array $coach, $trail = null, $prev = null): array
    {
        $byId = function (array $rep, $id) {
            foreach ($rep['evidence'] as $e) {
                if ($e['id'] === $id) {
                    return $e;
                }
            }
            return null;
        };
        $byLabel = function ($rep, array $labels) {
            if (!is_array($rep)) {
                return null;
            }
            foreach ($labels as $l) {
                foreach ($rep['evidence'] as $e) {
                    if ($e['label'] === $l) {
                        return $e;
                    }
                }
            }
            return null;
        };
        $addr = (string) (isset($coach['subject']['address']) ? $coach['subject']['address'] : (isset($coach['subject']['mint']) ? $coach['subject']['mint'] : ''));
        $L = ["<b>Weekly report card</b> for wallet <code>" . self::h(short_addr($addr)) . '</code>', ''];
        $valueLabels = ['Portfolio value', 'Wallet value reported by CoinGecko'];
        $now = $byLabel($coach, $valueLabels);
        $was = $byLabel($prev, $valueLabels);
        if ($now) {
            $line = "Worth <b>" . self::h($now['display']) . '</b> now';
            if ($was && is_array($prev)) {
                $a = num($now['value']);
                $b = num($was['value']);
                $dir = $a === null || $b === null || abs($a - $b) < 0.005 ? 'the same as' : ($a > $b ? 'up from' : 'down from');
                $line .= ', ' . $dir . ' ' . self::h($was['display']) . ' on ' . gmdate('M j', (int) $prev['created_at']) . '.';
            } else {
                $line .= '. This is the first card; next week\'s shows the change.';
            }
            $L[] = $line;
        }
        $top = [];
        foreach (array_slice(isset($coach['data']['holdings']) ? (array) $coach['data']['holdings'] : [], 0, 3) as $h) {
            $v = !empty($h['e_value']) ? $byId($coach, $h['e_value']) : null;
            $s = !empty($h['e_share']) ? $byId($coach, $h['e_share']) : null;
            if ($v) {
                $top[] = "- " . self::h(isset($h['q']) ? $h['q'] : $h['symbol']) . ' ' . self::h($v['display']) . ($s ? ' (' . self::h($s['display']) . ')' : '');
            }
        }
        if ($top) {
            $L[] = '';
            $L[] = "<b>Largest holdings</b>";
            $L = array_merge($L, $top);
        }
        $att = [];
        foreach (isset($coach['data']['flagged']) ? (array) $coach['data']['flagged'] : [] as $x) {
            $att[] = "- " . self::h(isset($x['q']) ? $x['q'] : $x['symbol']) . ': ' . self::h($x['risk_level']) . ' risk in a recent Token check';
        }
        foreach ($coach['checks'] as $c) {
            if (in_array($c['status'], ['warn', 'fail'], true) && $c['key'] !== 'coach_verdicts') {
                $att[] = "- " . self::h($c['label']) . ($c['status'] === 'fail' ? ': failed' : ': needs caution');
            }
        }
        $L[] = '';
        if ($att) {
            $L[] = "<b>Needs attention</b>";
            $L = array_merge($L, array_slice($att, 0, 5));
        } else {
            $L[] = "Nothing needs attention this week.";
        }
        if (is_array($trail)) {
            $in = $byLabel($trail, ['Money received']);
            $out = $byLabel($trail, ['Money sent']);
            $span = $byLabel($trail, ['Time covered by the transfers read']);
            $L[] = '';
            if (!empty($trail['data']['empty'])) {
                $L[] = "No token transfers in the last 30 days.";
            } elseif ($in && $out) {
                $L[] = "Money in and out" . ($span ? ' over ' . self::h($span['display']) : '') . ': received <b>' . self::h($in['display']) . '</b>, sent <b>' . self::h($out['display']) . '</b>, at today\'s CoinGecko prices.';
            }
        }
        $L[] = '';
        $L[] = '<i>Every number comes from the two reports below. Research, not financial advice.</i>';
        $rows = [[["Portfolio coach", 'r:' . $coach['id']]]];
        if (is_array($trail)) {
            $rows[0][] = ["Money trail", 'r:' . $trail['id']];
        }
        $rows[] = [self::MENU];
        return [implode("\n", $L), $rows];
    }

    // A chat's client ID is keyed with the server secret: a Telegram user ID is public, so a plain hash of it would
    // let anyone open that user's practice account and alerts on the website.
    public static function clientFor($chatId): string
    {
        self::migrateClients();
        $client = substr(hash_hmac('sha256', 'tg:' . $chatId, server_secret()), 0, 32);
        Db::exec('INSERT OR IGNORE INTO tg_chats (client, chat_id, created_at) VALUES (?, ?, ?)', [$client, (string) $chatId, time()]);
        return $client;
    }

    // Links a website's alerts (its client ID) to a chat. A website's alerts link to one chat only: a client already
    // linked to another chat (or another chat's own ID) is refused, so nobody can redirect someone else's alerts.
    public static function linkWebClient(string $client, $chat): bool
    {
        $owner = Db::one('SELECT chat_id FROM tg_chats WHERE client = ?', [$client]);
        if ($owner && (string) $owner['chat_id'] !== (string) $chat) {
            return false;
        }
        Db::exec('INSERT OR IGNORE INTO tg_chats (client, chat_id, created_at) VALUES (?, ?, ?)', [$client, (string) $chat, time()]);
        return true;
    }

    // Tables whose rows belong to one client.
    const CLIENT_TABLES = ['tg_chats', 'watch', 'alerts', 'wallet_watch', 'demo_accounts', 'demo_balances', 'demo_tx', 'chats'];

    // Once per database: chats whose client ID was the old unkeyed hash move to the keyed one, with all their rows.
    private static function migrateClients(): void
    {
        if (Db::kvGet('tg_client_v2', '') === '1') {
            return;
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            foreach (Db::all('SELECT client, chat_id FROM tg_chats') as $r) {
                if ($r['client'] !== substr(hash('sha256', 'tg:' . $r['chat_id']), 0, 32)) {
                    continue;
                }
                $new = substr(hash_hmac('sha256', 'tg:' . $r['chat_id'], server_secret()), 0, 32);
                foreach (self::CLIENT_TABLES as $t) {
                    Db::exec('UPDATE OR IGNORE ' . $t . ' SET client = ? WHERE client = ?', [$new, $r['client']]);
                }
            }
            Db::kvSet('tg_client_v2', '1');
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('tg client migration: ' . $e->getMessage());
        }
    }

    public static function chatFor(string $client)
    {
        $r = Db::one('SELECT chat_id FROM tg_chats WHERE client = ?', [$client]);
        return $r ? $r['chat_id'] : null;
    }

    // ---------- Waiting for input ----------

    private static function setState($chat, string $op, string $arg = ''): void
    {
        Db::kvSet('tg_state:' . $chat, json_enc(['op' => $op, 'arg' => $arg, 'at' => time()]));
    }

    private static function takeState($chat)
    {
        $s = json_decode((string) Db::kvGet('tg_state:' . $chat, ''), true);
        if ($s) {
            Db::kvSet('tg_state:' . $chat, '');
        }
        return $s && $s['at'] > time() - 900 ? $s : null;
    }

    private static function clearState($chat): void
    {
        Db::kvSet('tg_state:' . $chat, '');
    }

    // ---------- Updates ----------

    public static function handleUpdate(array $u): void
    {
        if (isset($u['my_chat_member'])) {
            self::onMembership($u['my_chat_member']);
            return;
        }
        if (isset($u['callback_query'])) {
            $cq = $u['callback_query'];
            // Menus live in private chats only: a button from an old group message points there instead.
            if (isset($cq['message']['chat']['type']) && self::isGroup($cq['message']['chat']['type'])) {
                self::api('answerCallbackQuery', ['callback_query_id' => $cq['id'], 'text' => 'Open me in a private chat for the menus: @' . self::username()]);
                return;
            }
            self::onButton($cq);
            return;
        }
        $m = isset($u['message']) ? $u['message'] : null;
        if (!$m || !isset($m['chat']['id']) || !isset($m['text'])) {
            return;
        }
        $type = isset($m['chat']['type']) ? (string) $m['chat']['type'] : 'private';
        // In a group the bot is a guard: a short verdict for each token posted, never the private menus.
        if (self::isGroup($type)) {
            self::onGroup($m);
            return;
        }
        if ($type !== 'private') {
            return; // channels
        }
        self::onText($m['chat']['id'], trim((string) $m['text']));
    }

    // ---------- Groups: the token guard ----------

    // Checks per group in ten minutes, and new Token checks started from all groups together in an hour.
    const GROUP_PER_10MIN = 20;
    const GROUP_PER_HOUR = 30;
    const GROUP_LOOKUPS_PER_HOUR = 600;
    const GROUP_NEW_PER_HOUR = 120;
    // A token report younger than this is reused instead of checking again.
    const GROUP_REUSE_SEC = 900;

    public static function isGroup($type): bool
    {
        return in_array((string) $type, ['group', 'supergroup'], true);
    }

    // The tokens a group message points at, at most two: Solana addresses (also inside links such as
    // pump.fun/coin/<mint>) first, then cashtags such as $BONK. "$100" is a price, not a ticker.
    public static function groupTargets(string $text): array
    {
        $out = [];
        if (preg_match_all('/(?<![1-9A-HJ-NP-Za-km-z])[1-9A-HJ-NP-Za-km-z]{32,44}(?![1-9A-HJ-NP-Za-km-z])/', $text, $m)) {
            foreach ($m[0] as $a) {
                if (is_sol_address($a) && !in_array(['addr', $a], $out, true)) {
                    $out[] = ['addr', $a];
                }
            }
        }
        if (preg_match_all('/(?<![\w$])\$([A-Za-z][A-Za-z0-9]{1,14})(?![\w])/', $text, $m)) {
            foreach ($m[1] as $t) {
                $t = strtoupper($t);
                if (!in_array(['tag', $t], $out, true)) {
                    $out[] = ['tag', $t];
                }
            }
        }
        return array_slice($out, 0, 2);
    }

    // A command in a group: /check or /check@thisbot. A command for another bot gives ['cmd' => null]; plain text gives null.
    public static function groupCommand(string $text, string $bot)
    {
        if (!preg_match('#^/([A-Za-z0-9_]+)(?:@([A-Za-z0-9_]+))?(?:\s+(.*))?$#s', trim($text), $m)) {
            return null;
        }
        $to = isset($m[2]) ? strtolower($m[2]) : '';
        if ($to !== '' && $to !== strtolower($bot)) {
            return ['cmd' => null, 'arg' => '', 'addressed' => false];
        }
        return ['cmd' => strtolower($m[1]), 'arg' => isset($m[3]) ? trim($m[3]) : '', 'addressed' => $to !== ''];
    }

    private static function groupSettings($chat): array
    {
        $s = json_decode((string) Db::kvGet('tg_group:' . $chat, ''), true);
        return (is_array($s) ? $s : []) + ['on' => true];
    }

    private static function groupReply($chat, $replyTo, string $html, array $rows = [])
    {
        $p = ['chat_id' => $chat, 'text' => self::cut($html), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true], 'reply_markup' => self::markup($rows)];
        if ($replyTo) {
            $p['reply_parameters'] = ['message_id' => (int) $replyTo, 'allow_sending_without_reply' => true];
        }
        $r = self::api('sendMessage', $p);
        return $r['ok'] ? (int) $r['result']['message_id'] : null;
    }

    private static function groupHelp(): string
    {
        return "<b>Proofhound guards this group</b>\n"
            . 'Paste a Solana token address or a $TICKER and I reply with its risk level, the checks it failed and the money in its trading pools, with a link to the full report.' . "\n\n"
            . "<b>Commands</b>\n"
            . "/check BONK  check one token\n"
            . "/guard off  stop the automatic checks (admins)\n"
            . "/guard on  start them again (admins)\n\n"
            . 'To see pasted addresses I must be an admin here, or have privacy mode turned off in BotFather. Everything else, such as alerts and the practice account, is in a private chat with @' . self::h(self::username()) . ".\n<i>Research, not financial advice.</i>";
    }

    private static function onMembership(array $cm): void
    {
        $chat = isset($cm['chat']['id']) ? $cm['chat']['id'] : null;
        if ($chat === null || !self::isGroup(isset($cm['chat']['type']) ? $cm['chat']['type'] : '')) {
            return;
        }
        $old = (string) dig($cm, 'old_chat_member.status', 'left');
        $new = (string) dig($cm, 'new_chat_member.status', 'left');
        $in = ['member', 'administrator', 'restricted'];
        if (in_array($new, $in, true) && !in_array($old, $in, true)) {
            self::groupReply($chat, null, self::groupHelp() . ($new === 'administrator' ? '' : "\n\n<b>Make me an admin</b> so I can see pasted addresses. Until then I answer /check."));
        } elseif ($new === 'administrator' && $old === 'member') {
            self::groupReply($chat, null, "Thanks. I can see pasted token addresses now and will check them. Send /guard off to stop.");
        }
    }

    private static function onGroup(array $m): void
    {
        if (!empty($m['from']['is_bot'])) {
            return;
        }
        $chat = $m['chat']['id'];
        $msgId = isset($m['message_id']) ? (int) $m['message_id'] : null;
        $text = trim((string) $m['text']);
        $c = self::groupCommand($text, self::username());
        if ($c !== null) {
            if ($c['cmd'] === null) {
                return; // a command for another bot
            }
            $uid = isset($m['from']['id']) ? $m['from']['id'] : 0;
            if (in_array($c['cmd'], ['check', 'dd', 'safe'], true)) {
                if ($c['arg'] === '') {
                    if (self::groupReplyAllowed($chat, $uid)) {
                        self::groupReply($chat, $msgId, 'Send /check with a ticker or a token address, for example <code>/check BONK</code>.');
                    }
                    return;
                }
                $t = self::groupTargets($c['arg']);
                if (!$t) {
                    $w = preg_split('/\s+/', $c['arg']);
                    $t = [['tag', strtoupper(ltrim((string) $w[0], '$'))]];
                }
                self::groupCheck($chat, $msgId, $t, true);
                return;
            }
            // Help, status and refusals: a few per person per five minutes, so nobody can make the bot flood a group.
            if (!self::groupReplyAllowed($chat, $uid)) {
                return;
            }
            if ($c['cmd'] === 'guard') {
                self::groupToggle($chat, $msgId, isset($m['from']['id']) ? $m['from']['id'] : null, strtolower($c['arg']));
                return;
            }
            if (in_array($c['cmd'], ['help', 'start'], true)) {
                self::groupReply($chat, $msgId, self::groupHelp());
                return;
            }
            if ($c['addressed']) {
                self::groupReply($chat, $msgId, 'In groups I check tokens: paste an address or a $TICKER, or send /check BONK. Everything else is in a private chat with @' . self::h(self::username()) . '.');
            }
            return;
        }
        if (empty(self::groupSettings($chat)['on'])) {
            return;
        }
        $t = self::groupTargets($text);
        if ($t) {
            self::groupCheck($chat, $msgId, $t, false);
        }
    }

    private static function groupReplyAllowed($chat, $userId): bool
    {
        return Db::allowKey('tg-group-reply:' . $chat . ':' . $userId, 3, 300);
    }

    private static function groupToggle($chat, $msgId, $userId, string $arg): void
    {
        $s = self::groupSettings($chat);
        if (!in_array($arg, ['on', 'off'], true)) {
            self::groupReply($chat, $msgId, $s['on'] ? "The guard is <b>on</b>: I check every token address or \$TICKER posted here. Admins can send /guard off." : "The guard is <b>off</b>: I only answer /check. Admins can send /guard on.");
            return;
        }
        $mem = $userId !== null ? self::api('getChatMember', ['chat_id' => $chat, 'user_id' => $userId]) : ['ok' => false];
        $st = $mem['ok'] ? (string) dig($mem['result'], 'status', '') : '';
        if (!in_array($st, ['creator', 'administrator'], true)) {
            self::groupReply($chat, $msgId, 'Only the group\'s admins can turn the guard on or off.');
            return;
        }
        $s['on'] = $arg === 'on';
        Db::kvSet('tg_group:' . $chat, json_enc($s));
        self::groupReply($chat, $msgId, $s['on'] ? "Guard on. I check every token address or \$TICKER posted here." : "Guard off. I only answer /check now.");
    }

    // The newest token report for a mint, if it is recent enough to reuse.
    private static function recentTokenReport(string $mint)
    {
        $row = Db::one("SELECT id FROM runs WHERE kind = 'token' AND mint = ? AND created_at > ? ORDER BY created_at DESC LIMIT 1", [$mint, time() - self::GROUP_REUSE_SEC]);
        return $row ? Store::report($row['id']) : null;
    }

    private static function groupCheck($chat, $msgId, array $targets, bool $explicit): void
    {
        foreach ($targets as $t) {
            // Per group: 20 in ten minutes and 30 in an hour, well under the shared hourly budget, so one group can never
            // use up the checks of every other group. Lookups (the resolver and the mint read) share a global budget too.
            if (!Db::allowKey('tg-group:' . $chat, self::GROUP_PER_10MIN, 600) || !Db::allowKey('tg-group-h:' . $chat, self::GROUP_PER_HOUR, 3600) || !Db::allowKey('tg-group-lookups', self::GROUP_LOOKUPS_PER_HOUR, 3600)) {
                // One short refusal per window when someone asked; automatic checks just stop.
                if ($explicit && Db::allowKey('tg-group-refusal:' . $chat, 1, 600)) {
                    self::groupReply($chat, $msgId, 'I checked many tokens in this group in the last ten minutes. Try again in a few minutes.');
                }
                return;
            }
            $label = $t[0] === 'tag' ? '$' . $t[1] : short_addr($t[1]);
            $note = '';
            $mint = null;
            if ($t[0] === 'addr') {
                $known = Db::one("SELECT 1 FROM runs WHERE kind = 'token' AND mint = ? LIMIT 1", [$t[1]]);
                if (!$known) {
                    $acc = (new Solana(null))->rpc('getAccountInfo', [$t[1], ['encoding' => 'jsonParsed', 'commitment' => 'confirmed']], 'Mint account', 600);
                    $isMint = $acc['ok'] && !empty(Solana::analyzeMint(dig($acc['result'], 'value'))['is_mint']);
                    if (!$isMint) {
                        if ($explicit) {
                            self::groupReply($chat, $msgId, "<code>" . self::h(short_addr($t[1])) . '</code> is not a token address. In groups I only check tokens; wallets are scanned in a private chat with @' . self::h(self::username()) . '.');
                        }
                        continue;
                    }
                }
                $mint = $t[1];
            } else {
                $r = Resolver::resolveTerm($t[1], new Ctx());
                if ($r['type'] === 'token' && !empty($r['mint'])) {
                    $mint = (string) $r['mint'];
                } elseif ($r['type'] === 'choose' && !empty($r['options'][0]['mint'])) {
                    $mint = (string) $r['options'][0]['mint'];
                    $note = 'Several Solana tokens use $' . $t[1] . '; this is the one CoinGecko ranks first. Paste the address to check another.';
                }
                if ($mint === null || !is_sol_address($mint)) {
                    if ($explicit) {
                        self::groupReply($chat, $msgId, "No Solana token matches <b>" . self::h($label) . '</b>. Try its token address.');
                    }
                    continue;
                }
            }
            $rep = self::recentTokenReport($mint);
            $wait = null;
            if (!$rep) {
                if (!Db::allowKey('tg-group-global', self::GROUP_NEW_PER_HOUR, 3600)) {
                    return; // the shared hourly budget for new checks is used up
                }
                $wait = self::groupReply($chat, $msgId, "Checking <b>" . self::h($label) . "</b>...");
                $res = Agent::run($mint, null, ['kind' => 'token', 'mint' => $mint, 'source' => 'telegram', 'no_llm' => true]);
                $rep = $res['ok'] ? $res['report'] : null;
                if (!$rep) {
                    $err = "I could not check <b>" . self::h($label) . '</b>: ' . self::h(isset($res['error']) ? $res['error'] : 'no data') . '.';
                    $wait ? self::edit($chat, $wait, [$err, []]) : self::groupReply($chat, $msgId, $err);
                    continue;
                }
            }
            $v = self::groupVerdict($rep, $note);
            if ($wait) {
                self::api('editMessageText', ['chat_id' => $chat, 'message_id' => $wait, 'text' => self::cut($v[0]), 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true], 'reply_markup' => self::markup($v[1])]);
            } else {
                self::groupReply($chat, $msgId, $v[0], $v[1]);
            }
        }
    }

    // One compact verdict for a group: risk, the failed checks, price and the money in its pools, with URL buttons only.
    public static function groupVerdict(array $rep, string $note = ''): array
    {
        $S = $rep['subject'];
        $mint = (string) $S['mint'];
        $sym = strtoupper(trim((string) (isset($S['symbol']) ? $S['symbol'] : '')));
        $name = trim((string) (isset($S['name']) ? $S['name'] : ''));
        $risk = !empty($rep['risk']['level']) ? $rep['risk'] : null;
        $L = [];
        $head = '<b>$' . self::h($sym !== '' ? $sym : short_addr($mint)) . '</b>' . ($name !== '' && strcasecmp($name, $sym) !== 0 ? ' (' . self::h(mb_strimwidth($name, 0, 32, '...')) . ')' : '');
        $L[] = $risk ? $head . ': <b>' . self::h($risk['level']) . ' risk</b>, score ' . (int) $risk['score'] . ' of 100.' : $head . ': no risk score in this report.';
        $bad = [];
        foreach ($rep['checks'] as $c) {
            if ($c['status'] === 'fail') {
                $bad[] = $c['label'];
            }
        }
        $L[] = $bad ? "Failed: " . self::h(implode(', ', array_slice($bad, 0, 4))) . (count($bad) > 4 ? ' and ' . (count($bad) - 4) . ' more' : '') . '.' : "No check failed.";
        $bits = [];
        $liq = self::ev($rep, 'DEX liquidity across all pools');
        if ($liq !== null) {
            $bits[] = self::h($liq) . ' in its trading pools';
        }
        $px = self::ev($rep, 'Price');
        if ($px !== null) {
            $bits[] = 'price ' . self::h($px);
        }
        if ($bits) {
            $L[] = ucfirst(implode(', ', $bits)) . '.';
        }
        if ($note !== '') {
            $L[] = self::h($note);
        }
        $g = isset($rep['grounding']) ? $rep['grounding'] : ['grounded' => 0, 'total' => 0];
        $L[] = '<i>' . ((int) $g['total'] > 0 ? (int) $g['grounded'] . ' of ' . (int) $g['total'] . ' numbers come with their source. ' : '') . 'Checked ' . self::h(ago((int) $rep['created_at'])) . '. Research, not financial advice.</i>';
        $rows = [[["Full report", 'url' => Agent::publicUrl('/r/' . $rep['id'])], ["Open in the bot", 'url' => self::link('k_' . $mint)]]];
        return [implode("\n", $L), $rows];
    }

    private static function onText($chat, string $text): void
    {
        $client = self::clientFor($chat);
        if ($text !== '' && $text[0] !== '/') {
            $st = self::takeState($chat);
            if ($st) {
                self::fromState($chat, $client, $st, $text);
                return;
            }
        } else {
            self::clearState($chat);
        }
        if (!preg_match('#^/(\w+)(?:@\w+)?\s*(.*)$#s', $text, $cm)) {
            $cm = [0, 'check', $text];
        }
        $cmd = strtolower($cm[1]);
        $arg = trim($cm[2]);
        if ($cmd === 'start' && $arg !== '') {
            self::deepLink($chat, $client, $arg);
            return;
        }
        $screens = ['start' => 'menu', 'menu' => 'menu', 'help' => 'help', 'list' => 'watchlist', 'watchlist' => 'watchlist', 'trader' => 'trader', 'smart' => 'smart', 'aitrader' => 'aitrader', 'ai' => 'aitrader', 'account' => 'account', 'demo' => 'account', 'skills' => 'skills', 'all' => 'skills', 'guides' => 'guides',
            'pulse' => 'pulse', 'market' => 'market', 'track' => 'track', 'log' => 'log', 'eval' => 'eval', 'benchmark' => 'eval', 'recent' => 'recent', 'agents' => 'agents', 'mcp' => 'agents', 'research' => 'research', 'tools' => 'research', 'agent' => 'agent',
            'words' => 'words', 'glossary' => 'words', 'terms' => 'words'];
        if (isset($screens[$cmd])) {
            self::show($chat, self::screen($screens[$cmd], $client));
            return;
        }
        if ($cmd === 'guide') {
            $ge = $arg !== '' ? self::findGuide($arg) : null;
            self::show($chat, $ge ? self::guideScreen($ge, $client) : self::screen('guides', $client));
            return;
        }
        $rg = Skills\Registry::byField('cmd', $cmd);
        if ($rg && empty($rg['hidden'])) {
            if ($arg === '' && !self::runsBare($rg, $client)) {
                self::show($chat, self::registryPrompt($chat, $rg));
                return;
            }
            $msgId = self::show($chat, self::working($rg['kind'], $arg));
            self::runInto($chat, $msgId, $rg['kind'], $arg, null, is_sol_address($arg));
            return;
        }
        if ($cmd === 'swap' && $arg !== '') {
            $msgId = self::show($chat, ["Checking the trade...", []]);
            self::accountSwap($chat, $msgId, $client, $arg);
            return;
        }
        $direct = ['exit' => 'x', 'dossier' => 'ds', 'verdict' => 'av', 'attest' => 'av', 'xray' => 'xr', 'wallet' => 'xr', 'verify' => 'vr', 'orders' => 'od', 'ask' => 'as', 'watch' => 'wa', 'unwatch' => 'uwn', 'vs' => 'cv', 'compare' => 'cv'];
        if (isset($direct[$cmd]) && $arg === '') {
            $prompt = ['x' => 'xp', 'ds' => 'dsp', 'av' => 'avp', 'xr' => 'xr', 'vr' => 'vr', 'od' => 'od', 'as' => 'as', 'wa' => 'wap', 'uwn' => 'wl', 'cv' => 'cpk'];
            $op = $prompt[$direct[$cmd]];
            self::show($chat, self::promptScreen($chat, $client, $op));
            return;
        }
        if (isset($direct[$cmd])) {
            self::fromState($chat, $client, ['op' => $direct[$cmd], 'arg' => ''], $arg);
            return;
        }
        $map = ['check' => 'token', 'dd' => 'token', 'why' => 'move', 'move' => 'move', 'guard' => 'guard', 'brief' => 'brief', 'scout' => 'scout', 'backtest' => 'backtest', 'postmortem' => 'postmortem', 'narratives' => 'narrative', 'narrative' => 'narrative', 'peg' => 'depeg', 'depeg' => 'depeg', 'news' => 'news', 'headlines' => 'news'];
        if (!isset($map[$cmd])) {
            self::show($chat, ["I don't know <code>/" . self::h($cmd) . "</code>. Here is everything I can do:", self::screen('help', $client)[1]]);
            return;
        }
        $kind = $map[$cmd];
        if ($arg === '' && !in_array($kind, ['brief', 'scout', 'narrative', 'depeg', 'news'], true)) {
            $prompt = ['token' => 'ck', 'move' => 'wy', 'guard' => 'gd', 'backtest' => 'btp', 'postmortem' => 'pmp'];
            self::show($chat, self::promptScreen($chat, $client, $prompt[$kind]));
            return;
        }
        $msgId = self::show($chat, self::working($kind, $arg));
        self::runInto($chat, $msgId, $kind, $arg, null, false);
    }

    // The next message after a prompt, or a command with its argument.
    private static function fromState($chat, string $client, array $st, string $text): void
    {
        $op = $st['op'];
        if ($op === 'rk' && ($rg = Skills\Registry::get((string) $st['arg']))) {
            $msgId = self::show($chat, self::working($rg['kind'], $text));
            self::runInto($chat, $msgId, $rg['kind'], trim($text), null, is_sol_address(trim($text)));
            return;
        }
        if ($op === 'acs') {
            $msgId = self::show($chat, ["Checking the trade...", []]);
            self::accountSwap($chat, $msgId, $client, $text);
            return;
        }
        $runs = ['k' => 'token', 'y' => 'move', 'b' => 'backtest', 'p' => 'postmortem', 'cv' => 'compare', 'as' => 'ask', 'g' => 'guard'];
        if (isset($runs[$op])) {
            $msgId = self::show($chat, self::working($runs[$op], $text));
            self::runInto($chat, $msgId, $runs[$op], $op === 'g' && !preg_match('/^\d/', $text) ? '1 ' . $text : $text, null, false);
            return;
        }
        switch ($op) {
            case 'xr':
                if (!is_sol_address($text)) {
                    self::setState($chat, 'xr');
                    self::show($chat, ["That is not a Solana address. Send a wallet address, for example one you hold.", [[["Cancel", 'cx']]]]);
                    return;
                }
                $msgId = self::show($chat, self::working('wallet', short_addr($text)));
                self::runInto($chat, $msgId, 'wallet', $text, null, false);
                return;
            case 'vr':
                self::show($chat, self::verifyScreen($text));
                return;
            case 'od':
                self::show($chat, self::ordersScreen($text));
                return;
            case 'wa':
                self::show($chat, self::watchAdd($client, $text));
                return;
            case 'uwn':
                self::show($chat, self::unwatchByName($client, $text));
                return;
            case 'x':
                self::show($chat, self::exitScreen(self::mintOf($text), null));
                return;
            case 'ds':
                $m = self::mintOf($text);
                self::show($chat, $m ? self::dossierScreen($m) : self::notFound($text));
                return;
            case 'av':
                $m = self::mintOf($text);
                self::show($chat, $m ? self::verdictScreen($m) : self::notFound($text));
                return;
            case 'aq':
                $rep = Store::report($st['arg']);
                self::show($chat, $rep ? self::answerScreen($rep, $text) : self::screen('menu', $client));
                return;
        }
        self::show($chat, self::screen('menu', $client));
    }

    private static function deepLink($chat, string $client, string $arg): void
    {
        if (preg_match('/^r_([a-z0-9]{6,16})$/', $arg, $m) && ($rep = Store::report($m[1]))) {
            self::show($chat, self::reportScreen($rep));
            return;
        }
        if (preg_match('/^b_([a-z0-9]{6,16})_(\d{1,3})$/', $arg, $m) && ($rep = Store::report($m[1]))) {
            self::show($chat, self::buyerScreen($rep, (int) $m[2]));
            return;
        }
        // A top holder from a token card: scan that wallet, and come back to the card after.
        if (preg_match('/^h_([a-z0-9]{6,16})_(\d{1,2})$/', $arg, $m) && ($rep = Store::report($m[1])) && !empty($rep['data']['holders'][(int) $m[2]]['address'])) {
            $hd = $rep['data']['holders'][(int) $m[2]];
            $sym = strtoupper((string) $rep['subject']['symbol']);
            $who = "Top holder #" . ((int) $m[2] + 1) . ' of <b>$' . self::h($sym) . '</b>' . ($hd['pct'] !== null ? ', holding ' . self::h(Format::pct($hd['pct'], false)) . ' of all ' . self::h($sym) : '') . (!empty($hd['label']) ? ' (' . self::h($hd['label']) . ' on CoinGecko)' : '') . '.';
            $msgId = self::show($chat, [$who . "\n\n" . self::working('wallet', short_addr($hd['address']))[0], []]);
            self::runInto($chat, $msgId, 'wallet', $hd['address'], null, false, ["Back to \$" . $sym, 'r:' . $rep['id']], $who);
            return;
        }
        if (preg_match('/^k_([1-9A-HJ-NP-Za-km-z]{32,44})$/', $arg, $m)) {
            $msgId = self::show($chat, self::working('token', self::symbolOf($m[1])));
            self::runInto($chat, $msgId, 'token', $m[1], null, true);
            return;
        }
        if (preg_match('/^l_([a-f0-9]{32})$/', $arg, $m)) {
            if (!self::linkWebClient($m[1], $chat)) {
                self::show($chat, ["<b>These website alerts are already linked to another Telegram chat.</b>\nAlerts go to the chat that linked them first. You can still set alerts right here in the bot.", [[self::MENU]]]);
                return;
            }
            $n = (int) Db::one('SELECT COUNT(*) AS n FROM watch WHERE client = ?', [$m[1]])['n'];
            $w = (int) Db::one('SELECT COUNT(*) AS n FROM wallet_watch WHERE client = ?', [$m[1]])['n'];
            self::show($chat, ["<b>Linked to your alerts on the website</b>\nAlerts for the " . $n . ' token' . ($n === 1 ? '' : 's') . ' and ' . $w . ' wallet' . ($w === 1 ? '' : 's') . " you follow there now arrive in this chat, each with a button to sell in one tap.\n\nAlerts you set in this bot are a separate list: /list", [[["My alerts in the bot", 'wl'], self::MENU]]]);
            return;
        }
        $screens = ['trader' => 'trader', 'aitrader' => 'aitrader', 'watch' => 'watchlist', 'smart' => 'smart', 'track' => 'track', 'pulse' => 'pulse', 'peg' => 'menu'];
        self::show($chat, self::screen(isset($screens[$arg]) ? $screens[$arg] : 'menu', $client));
    }

    private static function onButton(array $cb): void
    {
        $chat = dig($cb, 'message.chat.id');
        $msgId = dig($cb, 'message.message_id');
        $data = (string) (isset($cb['data']) ? $cb['data'] : '');
        if (!$chat) {
            return;
        }
        $client = self::clientFor($chat);
        $p = explode(':', $data, 3);
        $op = $p[0];
        $a1 = isset($p[1]) ? $p[1] : '';
        $ack = function ($text = '', $alert = false) use ($cb) {
            self::api('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => $text, 'show_alert' => $alert]);
        };
        $screens = ['m' => 'menu', 'h' => 'help', 'tr' => 'trader', 'sm' => 'smart', 'wl' => 'watchlist', 'mk' => 'market', 'rt' => 'research', 'ag' => 'agent', 'pu' => 'pulse', 'tk' => 'track', 'al' => 'log', 'ev' => 'eval', 'rc' => 'recent', 'ai' => 'agents', 'gd' => 'guard', 'ta' => 'aitrader', 'ac' => 'account', 'sk' => 'skills', 'gl' => 'guides'];
        if (isset($screens[$op])) {
            $ack(in_array($op, ['tr', 'ta', 'sm', 'pu', 'wl'], true) ? "Updated" : '');
            if ($op === 'pu') {
                self::edit($chat, $msgId, ["Loading prices from CoinGecko...", []]);
            }
            self::clearState($chat);
            self::edit($chat, $msgId, self::screen($screens[$op], $client));
            return;
        }
        $prompts = ['ck', 'wy', 'btp', 'pmp', 'dsp', 'avp', 'xp', 'xr', 'vr', 'od', 'as', 'cpk', 'wap'];
        if (in_array($op, $prompts, true)) {
            $ack();
            self::edit($chat, $msgId, self::promptScreen($chat, $client, $op));
            return;
        }
        switch ($op) {
            case 'cx':
                self::clearState($chat);
                $ack('Cancelled');
                self::edit($chat, $msgId, self::screen('menu', $client));
                return;
            case 'r':
                $rep = Store::report($a1);
                $ack();
                self::edit($chat, $msgId, $rep ? self::reportScreen($rep) : self::screen('menu', $client));
                return;
            case 'x':
                $ack();
                $rep = strlen($a1) <= 16 ? Store::report($a1) : null;
                self::edit($chat, $msgId, self::exitScreen($rep ? $rep['subject']['mint'] : $a1, $rep ? $rep['id'] : null));
                return;
            case 'w':
                $rep = Store::report($a1);
                $ack("Alert set");
                self::edit($chat, $msgId, $rep ? self::watchAdd($client, $rep['subject']['mint'], $rep['id']) : self::screen('watchlist', $client));
                return;
            case 'u':
                Watcher::remove($client, (int) $a1);
                $ack('Alert removed');
                self::edit($chat, $msgId, self::screen('watchlist', $client));
                return;
            case 'uw':
                Watcher::removeWallet($client, (int) $a1);
                $ack('Wallet alert removed');
                self::edit($chat, $msgId, self::screen('watchlist', $client));
                return;
            case 'cw':
                // Copy-trade guard: follow this wallet's buys from this chat.
                if (!is_sol_address($a1)) {
                    $ack();
                    return;
                }
                if (!Db::allowKey('tg-cw:' . $chat, 10, 600)) {
                    $ack('Too many changes. Wait a few minutes.', true);
                    return;
                }
                $ack("On it");
                $r = CopyWatch::add($client, $a1);
                self::edit($chat, $msgId, [$r['ok']
                    ? "<b>Following the buys of " . self::h(short_addr($a1)) . "</b>\n" . (!empty($r['already']) ? 'You already follow this wallet.' : 'When this wallet buys a token, I first run Check before you buy on it, then tell you here what it bought and whether it looks OK, needs care, or should not be bought. Nothing is bought for you.') . "\n\nI read its trades every " . (int) env('WATCH_INTERVAL_MIN', 10) . ' minutes.'
                    : self::h($r['error']), [[["My alerts", 'wl'], ["Scan this wallet", 'xw:' . $a1]], [self::MENU]]]);
                return;
            case 'cwd':
                CopyWatch::remove($client, (int) $a1);
                $ack('Stopped following its buys');
                self::edit($chat, $msgId, self::screen('watchlist', $client));
                return;
            case 'ww':
                $rep = Store::report($a1);
                $ack("Setting the alert");
                self::edit($chat, $msgId, ["Scanning the wallet once now, so I can tell you later what changed...", []]);
                $r = $rep ? Watcher::addWallet($client, $rep['subject']['address'], isset($rep['data']['policy']) ? (array) $rep['data']['policy'] : []) : ['ok' => false, 'error' => 'I could not find that report.'];
                self::edit($chat, $msgId, [$r['ok'] ? "<b>Alert set for wallet " . self::h(short_addr($r['address'])) . "</b>\nEvery " . (int) env('WALLET_WATCH_INTERVAL_MIN', 60) . " minutes I scan it again and message you here if its risk goes up, one of the safety rules starts failing, or its value moves 20% or more." : self::h($r['error']), [[["Back to the report", 'r:' . $a1]], [["My alerts", 'wl'], self::MENU]]]);
                return;
            case 'ds':
                $ack();
                self::edit($chat, $msgId, self::dossierScreen($a1));
                return;
            case 'mc':
                $rep = Store::report($a1);
                $ack();
                self::edit($chat, $msgId, $rep && !empty($rep['subject']['mint']) ? self::moreChecksScreen($rep) : self::screen('menu', $client));
                return;
            case 'sp':
                $rep = strlen($a1) <= 16 ? Store::report($a1) : null;
                $ack();
                self::edit($chat, $msgId, $rep ? self::postScreen($rep) : self::screen('menu', $client));
                return;
            case 'av':
                $ack("Reading Solana");
                self::edit($chat, $msgId, self::verdictScreen($a1));
                return;
            case 'aq':
                $ack();
                self::setState($chat, 'aq', $a1);
                self::edit($chat, $msgId, self::askReportPrompt($a1));
                return;
            case 'fb':
                $rep = Store::report($a1);
                $ack();
                self::edit($chat, $msgId, $rep ? self::buyerScreen($rep, (int) (isset($p[2]) ? $p[2] : 0)) : self::screen('menu', $client));
                return;
            case 'xw':
                if (!is_sol_address($a1)) {
                    $ack();
                    return;
                }
                $ack("On it");
                self::edit($chat, $msgId, self::working('wallet', short_addr($a1)));
                self::runInto($chat, $msgId, 'wallet', $a1, null, false);
                return;
            case 'gx':
                $ack();
                self::edit($chat, $msgId, self::wordsScreen($a1 !== '' ? $a1 : null));
                return;
            case 'gu':
                $ge = Catalog::get($a1);
                $ack();
                self::edit($chat, $msgId, $ge ? self::guideScreen($ge, $client) : self::screen('guides', $client));
                return;
            case 'rk':
            case 'rp':
                $rg = Skills\Registry::get($a1);
                if (!$rg) {
                    $ack();
                    return;
                }
                $arg = isset($p[2]) ? (string) $p[2] : '';
                if ($op === 'rp' || ($arg === '' && !self::runsBare($rg, $client))) {
                    $ack();
                    self::edit($chat, $msgId, self::registryPrompt($chat, $rg));
                    return;
                }
                $ack("On it");
                self::clearState($chat);
                self::edit($chat, $msgId, self::working($rg['kind'], $arg));
                self::runInto($chat, $msgId, $rg['kind'], $arg, null, is_sol_address($arg));
                return;
            case 'aco':
                if (!Db::allowKey('tg-demo:' . $chat, 5, 3600)) {
                    $ack('Too many new practice accounts. Try again later.', true);
                    return;
                }
                Demo::open($client);
                $ack("Practice account ready");
                self::edit($chat, $msgId, self::accountScreen($client));
                return;
            case 'acf':
                if (!Db::allowKey('demo-fund:' . $client, 12, 3600)) {
                    $ack('You can add pretend money a few times an hour.', true);
                    return;
                }
                if (!Demo::has($client)) {
                    Demo::open($client);
                }
                $fr = Demo::fund($client, $a1 === 'USDC' ? 'USDC' : 'SOL', $a1 === 'USDC' ? 500 : 5);
                $ack($fr['ok'] ? "Added " . ($a1 === 'USDC' ? '500 USDC' : '5 SOL') : $fr['error'], !$fr['ok']);
                self::edit($chat, $msgId, self::accountScreen($client));
                return;
            case 'acs':
                $ack();
                self::setState($chat, 'acs');
                self::edit($chat, $msgId, ["<b>Buy or sell with pretend money</b>\nSend it like:\n<code>1 SOL to BONK</code>\n<code>200 USDC to JUP</code>\n<code>all BONK to SOL</code>\n\nI use the real price and run the safety check on what you buy. Nothing real is spent.", [[["Cancel", 'ac']]]]);
                return;
            case 'apt':
                if (!Demo::has($client)) {
                    $ack();
                    self::edit($chat, $msgId, self::accountScreen($client));
                    return;
                }
                $mm = Demo::mandate($client);
                $mm['on'] = empty($mm['on']);
                Demo::setMandate($client, $mm);
                $ack($mm['on'] ? "Robot trading on" : 'Robot trading off');
                self::edit($chat, $msgId, self::accountScreen($client));
                return;
            case 'apr':
                $acc = Demo::has($client) ? Demo::account($client) : null;
                if (!$acc || !Llm::available()) {
                    $ack(!$acc ? 'Start your practice account first.' : 'The robot needs the AI, which is not set up on this server.', true);
                    return;
                }
                if ((int) $acc['autopilot_at'] > time() - 300 || !Db::allowKey('autopilot-global', (int) env('AUTOPILOT_WEB_PER_HOUR', 12), 3600)) {
                    $ack('The robot traded a moment ago. Give it a few minutes.', true);
                    return;
                }
                $ack("On it");
                self::edit($chat, $msgId, self::working('autopilot', ''));
                self::runInto($chat, $msgId, 'autopilot', '', null, false);
                return;
            case 'air':
                // One shared paper book: anyone may trigger a decision, but only a few an hour across everyone.
                $last = (int) Db::kvGet('last_ai_trader', 0);
                if (!Llm::available()) {
                    $ack('The AI robot needs an AI model, which is not set up on this server.', true);
                    return;
                }
                if ($last > time() - 600) {
                    $ack('The AI robot made its last decision ' . ago($last) . '. It decides on its own every ' . (int) env('AI_TRADER_INTERVAL_MIN', 60) . ' minutes.', true);
                    return;
                }
                if (!Db::allowKey('aitrade-global', (int) env('AI_TRADER_WEB_PER_HOUR', 4), 3600)) {
                    $ack('The AI robot ran a lot in the last hour. It keeps deciding on its own.', true);
                    return;
                }
                Db::kvSet('last_ai_trader', time());
                $ack("On it");
                self::clearState($chat);
                self::edit($chat, $msgId, self::working('aitrade', ''));
                self::runInto($chat, $msgId, 'aitrade', '', null, false);
                return;
            case 'nwa':
                $rep = Store::report($a1);
                $addr = $rep && !empty($rep['subject']['address']) ? $rep['subject']['address'] : null;
                if (!$addr) {
                    $ack();
                    self::edit($chat, $msgId, self::screen('menu', $client));
                    return;
                }
                $ack("Reading the news");
                self::clearState($chat);
                self::edit($chat, $msgId, self::working('news', short_addr($addr)));
                self::runInto($chat, $msgId, 'news', $addr, null, false);
                return;
            case 'aqx':
                $rep = Store::report($a1);
                $qs = self::askExamples();
                $ack("Reading the report");
                self::clearState($chat);
                self::edit($chat, $msgId, $rep && isset($qs[(int) (isset($p[2]) ? $p[2] : 0)]) ? self::answerScreen($rep, $qs[(int) $p[2]]) : self::screen('menu', $client));
                return;
        }
        $runs = ['k' => 'token', 'y' => 'move', 'g' => 'guard', 'b' => 'backtest', 'p' => 'postmortem', 'nr' => 'narrative', 'pg' => 'depeg', 'br' => 'brief', 'sc' => 'scout', 'cv' => 'compare', 'nw' => 'news'];
        if (!isset($runs[$op])) {
            $ack();
            return;
        }
        if (!Db::allowKey('tg:' . $chat, 15, 600)) {
            $ack('Slow down a little: 15 checks per 10 minutes per chat.', true);
            return;
        }
        $ack("On it");
        self::clearState($chat);
        $kind = $runs[$op];
        $amount = null;
        $arg = $a1;
        if ($op === 'g') {
            $amount = (float) $a1;
            $arg = isset($p[2]) ? $p[2] : '';
        } elseif ($op === 'cv') {
            $arg = str_replace('|', ' vs ', $a1);
        }
        self::edit($chat, $msgId, self::working($kind, $op === 'cv' ? $arg : self::symbolOf($arg)));
        self::runInto($chat, $msgId, $kind, $arg, $amount, in_array($op, ['k', 'y', 'g', 'b', 'p'], true));
    }

    // Runs a skill and edits one message: live steps while it works, then the result.
    private static function runInto($chat, $msgId, string $kind, string $arg, $amount, bool $isMint, $back = null, string $note = ''): void
    {
        if (!Db::allowKey('tg-run:' . $chat, 15, 600)) {
            self::edit($chat, $msgId, ["<b>Slow down a little</b>\nUp to 15 checks per 10 minutes per chat.", [[self::MENU]]]);
            return;
        }
        $fixed = ['brief' => 'solana market brief', 'scout' => 'scout new Solana pools', 'narrative' => 'solana narrative radar', 'depeg' => 'stablecoin and LST peg check', 'news' => 'crypto news brief', 'aitrade' => 'ai trader decision'];
        $opt = ['source' => 'telegram', 'no_llm' => $kind !== 'ask'];
        if ($kind === 'autopilot') {
            $opt['guarded'] = true; // the autopilot button checked its own limits before this call
        }
        if ($kind !== 'ask') {
            $opt['kind'] = $kind;
        }
        if ($kind === 'scout') {
            $opt['only_new'] = false;
        }
        $q = isset($fixed[$kind]) ? $fixed[$kind] : $arg;
        $rg = Skills\Registry::get($kind);
        if ($rg) {
            $arg = is_sol_address($arg) ? $arg : Skills\Registry::cleanArg($arg, $rg);
            $opt['arg'] = $arg;
            $opt['client'] = self::clientFor($chat);
            $q = trim(strtolower($rg['label']) . ' ' . $arg);
        } elseif ($kind === 'autopilot') {
            $opt['client'] = self::clientFor($chat);
            $opt['no_anchor'] = true;
            $q = 'autopilot ' . substr($opt['client'], 0, 12);
        }
        if (is_sol_address($arg)) {
            if ($isMint && in_array($kind, ['token', 'move', 'guard', 'backtest', 'postmortem'], true)) {
                $opt['mint'] = $arg;
            } elseif (in_array($kind, ['token', 'wallet'], true)) {
                $opt['address'] = $arg; // a pasted address may be a wallet: let the resolver decide
            } else {
                $opt['mint'] = $arg;
            }
        }
        if ($kind === 'wallet') {
            $q = 'wallet ' . $arg;
        } elseif ($kind === 'guard') {
            if ($amount === null && preg_match('/^(\d+(?:\.\d+)?)\s*(?:sol\s+)?(.+)$/i', $arg, $gm)) {
                $amount = (float) $gm[1];
                $q = $gm[2];
                if (is_sol_address($q)) {
                    $opt['mint'] = $q;
                }
            }
            $opt['amount'] = $amount ?: 1.0;
            $q = 'guard ' . $opt['amount'] . ' SOL ' . $q;
        } elseif ($kind === 'compare') {
            $terms = preg_split('/\s+(?:vs\.?|versus|and)\s+|\s*,\s*|\s+/i', trim(preg_replace('/\s+vs\.?\s+/i', ' vs ', $arg)));
            $terms = array_values(array_filter($terms, function ($t) {
                return $t !== '' && strtolower($t) !== 'vs';
            }));
            $mints = [];
            foreach ($terms as $t) {
                $mints[] = isset(self::QUICK[strtoupper($t)]) ? self::QUICK[strtoupper($t)] : $t;
            }
            $opt['mints'] = array_slice($mints, 0, 3);
            $q = implode(' vs ', $terms);
        } elseif ($kind === 'move') {
            $q = 'why did ' . $arg . ' move';
        } elseif ($kind === 'news' && is_sol_address($arg)) {
            unset($opt['mint']);
            $opt['address'] = $arg;
            $q = 'news for wallet ' . $arg;
        }
        $last = 0.0;
        $title = self::working($kind, $kind === 'compare' ? $arg : self::symbolOf($arg))[0];
        $done = [];
        $emit = function ($type, $d) use ($chat, $msgId, $title, &$last, &$done) {
            if ($type !== 'step' || $d['status'] === 'running') {
                return;
            }
            $done[] = ($d['status'] === 'ok' ? 'Done: ' : 'Caution: ') . self::h(preg_replace('/\s*\(.*\)$/', '', $d['label']));
            if (microtime(true) - $last >= 1.2) {
                $last = microtime(true);
                self::edit($chat, $msgId, [$title . "\n\n" . implode("\n", array_slice($done, -6)), []]);
            }
        };
        try {
            $res = Agent::run($q, $emit, $opt);
        } catch (\Throwable $e) {
            error_log('telegram run: ' . $e->getMessage());
            $res = ['ok' => false, 'error' => 'Something went wrong on my side. It was logged.'];
        }
        if (!$res['ok']) {
            if (isset($res['choose'])) {
                self::edit($chat, $msgId, self::chooseScreen($res['choose'], $kind, $amount));
                return;
            }
            self::edit($chat, $msgId, [($note !== '' ? $note . "\n\n" : '') . "<b>Could not do that</b>\n" . self::h($res['error']), $back ? [[$back, self::MENU]] : [[["Is this token safe?", 'ck'], self::MENU]]]);
            return;
        }
        $scr = self::reportScreen($res['report']);
        if ($note !== '') {
            $scr[0] = $note . "\n\n" . $scr[0];
        }
        if ($back) {
            array_splice($scr[1], max(0, count($scr[1]) - 1), 0, [[$back]]);
        }
        self::edit($chat, $msgId, $scr);
    }

    // ---------- Screens ----------

    private static function working(string $kind, string $what): array
    {
        $w = $what !== '' ? ' <b>' . self::h($what) . '</b>' : '';
        $t = [
            'token' => "Checking" . ($w !== '' ? ' whether' . $w . ' looks safe' : ' the token'),
            'move' => "Finding out why" . $w . ' moved',
            'guard' => "Checking a buy of" . $w,
            'compare' => "Comparing" . $w,
            'backtest' => "Testing the robot's rules on" . $w,
            'postmortem' => "Looking into what happened to" . $w,
            'narrative' => "Finding the themes people are buying",
            'depeg' => "Checking that stablecoins still hold \$1",
            'brief' => "Writing today's market summary",
            'scout' => "Checking the newest tokens on Solana",
            'wallet' => "Scanning wallet" . $w,
            'ask' => "Working on your question",
            'news' => "Reading the latest news" . ($w !== '' ? ' for' . $w : ''),
            'aitrade' => "The AI robot is reading the market",
            'autopilot' => "The robot is looking at your practice account and the market",
        ];
        $rg = isset($t[$kind]) ? null : Skills\Registry::get($kind);
        return [(isset($t[$kind]) ? $t[$kind] : ($rg ? self::h(self::rgName($rg)) . ($w !== '' ? ':' . $w : '') : "Working")) . "...\n<i>Reading live data from CoinGecko and Solana. This takes a few seconds.</i>", []];
    }

    private static function sub(string $title, string $intro, array $rows): array
    {
        $rows[] = [self::MENU];
        return [$title . "\n" . $intro, $rows];
    }

    private static function screen(string $name, string $client): array
    {
        $site = Agent::publicUrl('');
        switch ($name) {
            case 'help':
                return ["<b>What I can do</b>\n\n"
                    . "<b>Start here</b>\n"
                    . "/check BONK  Is this token safe? A score and the warning signs\n"
                    . "/guard 1 JUP  Check a buy before you make it\n"
                    . "/xray &lt;wallet&gt;  Scan a wallet: what it holds, what looks risky\n"
                    . "/account  Practise trading with pretend money\n\n"
                    . "<b>Understand a token</b>\n"
                    . "/why WIF  Why the price moved\n"
                    . "/vs BONK WIF  Two or three tokens side by side\n"
                    . "/dossier BONK  Every check I ran on it\n"
                    . "/postmortem XYZ  What happened to a token that crashed\n"
                    . "/backtest WIF  Would the robot's rules have worked on it?\n"
                    . "/ask JUP or BONK?  Ask in your own words\n\n"
                    . "<b>The market</b>\n"
                    . "/pulse  Prices now   /brief  Today's summary\n"
                    . "/news  Headlines that move prices, or /news &lt;wallet&gt;\n"
                    . "/narratives  Themes getting popular\n"
                    . "/scout  Brand-new tokens, checked\n"
                    . "/smart  What successful wallets buy\n"
                    . "/peg  Are stablecoins still worth \$1?\n"
                    . "/skills  More agents: market mood, whales, companies holding SOL and more\n\n"
                    . "<b>Alerts</b>\n"
                    . "/watch BONK drops 10%  A message here when it happens\n"
                    . "/list  Your alerts\n\n"
                    . "<b>With your own wallet</b>\n"
                    . "/exit BONK  Sell a token\n"
                    . "/orders &lt;wallet&gt;  Your limit and DCA orders\n\n"
                    . "<b>Proof and the practice robots</b>\n"
                    . "/trader and /aitrader  The robots' practice trades\n"
                    . "/track  How my past calls turned out\n"
                    . "/log  What I did on my own\n"
                    . "/verify &lt;signature&gt;  Check a report was not changed\n"
                    . "/eval  Can I be tricked into inventing a number?\n"
                    . "/agents  For developers and other AI agents\n\n"
                    . "/words  Crypto words explained\n"
                    . "/guide  How every feature works\n\n"
                    . "Not sure where to start? Just send a token name like BONK.", [[["Words explained", 'gx'], self::MENU]]];
            case 'market':
                return self::sub("<b>Market today</b>", 'Live prices from CoinGecko, plus my own scans of Solana.', [
                    [["Prices now", 'pu'], ["Today's summary", 'br']],
                    [["Hot themes", 'nr'], ["Stablecoin check", 'pg']],
                    [["New tokens", 'sc'], ["Smart money", 'sm']],
                    [["News", 'nw'], ["AI robot", 'ta']],
                ]);
            case 'research':
                return self::sub("<b>More research</b>", 'Each answer is a report, and every number in it comes with its source.', [
                    [["Is it safe?", 'ck'], ["Why it moved", 'wy']],
                    [["Compare tokens", 'cpk'], ["Test the robot's rules", 'btp']],
                    [["Why it crashed", 'pmp'], ["Token history", 'dsp']],
                    [["Verdict saved on Solana", 'avp'], ["Was a report changed?", 'vr']],
                    [["Ask a question", 'as'], ["Words explained", 'gx']],
                ]);
            case 'agent':
                return self::sub("<b>Behind the scenes</b>", 'What I did on my own, how my past calls turned out, and how other AI agents can use me.', [
                    [["What I did", 'al'], ["How my calls turned out", 'tk']],
                    [["Honesty test", 'ev'], ["Latest reports", 'rc']],
                    [["For developers and AI agents", 'ai']],
                ]);
            case 'check':
                return self::promptScreen(null, $client, 'ck');
            case 'guard':
                $rows = [];
                $i = 0;
                foreach (['JUP' => 1, 'BONK' => 0.5, 'WIF' => 1, 'PENGU' => 2] as $sym => $amt) {
                    $rows[(int) floor($i++ / 2)][] = [$amt . ' SOL of ' . $sym, 'g:' . $amt . ':' . self::QUICK[$sym]];
                }
                $rows[] = [["Sell a token", 'xp'], ["My orders", 'od']];
                $rows[] = [["Buy later at a price, or in parts", 'url' => $site . '/guard#g-orders']];
                $rows[] = [self::MENU];
                return ["<b>Check before you buy</b>\nTell me what you want to buy and how much SOL. I get the exact price you would pay on Jupiter, compare it with CoinGecko, check the token for traps and test that you could sell it again. Then I answer: looks OK, be careful, or do not buy.\n\nNothing is bought here. Tap a trade, or send <code>/guard 1 JUP</code> (1 SOL of JUP).", $rows];
            case 'watchlist':
                $l = Watcher::listFor($client);
                $rows = [];
                $lines = [];
                foreach (array_slice($l['items'], 0, 10) as $i => $w) {
                    $dir = isset($w['rules']['dir']) && $w['rules']['dir'] !== 'any' ? ($w['rules']['dir'] === 'down' ? 'fall' : 'rise') : 'move either way';
                    $lines[] = "<b>" . self::h(strtoupper((string) $w['symbol'])) . '</b> ' . self::h(Format::usd(isset($w['last_state']['price']) ? $w['last_state']['price'] : null)) . "\n     tells you at a " . (float) $w['rules']['move_pct'] . '% ' . $dir . ' or a ' . (float) $w['rules']['liq_drop_pct'] . '% drop in liquidity';
                    $rows[(int) floor($i / 3)][] = ['Remove ' . strtoupper((string) $w['symbol']), 'u:' . $w['id']];
                }
                foreach ($l['wallets'] as $w) {
                    $s = $w['last_state'];
                    $lines[] = "<b>" . self::h(short_addr($w['address'])) . '</b> ' . (isset($s['total']) ? self::h(Format::usd($s['total'], true)) : '') . (isset($s['level']) && $s['level'] ? ', ' . self::h($s['level']) : '');
                    $rows[] = [["Wallet " . short_addr($w['address']), 'uw:' . $w['id']]];
                }
                foreach (isset($l['copy']) ? $l['copy'] : [] as $c) {
                    $lines[] = "<b>" . self::h($c['label'] ? $c['label'] : short_addr($c['wallet'])) . '</b> buys, each checked before I tell you' . ($c['last_ts'] ? ', last trade seen ' . self::h(ago($c['last_ts'])) : '');
                    $rows[] = [["Buys of " . short_addr($c['wallet']), 'cwd:' . $c['id']]];
                }
                $rows[] = [["Alert for a token", 'wap'], ["Alert for a wallet", 'xr']];
                $rows[] = [["Refresh", 'wl'], self::MENU];
                return ["<b>Your alerts</b>\n\n" . ($lines ? implode("\n", $lines) . "\n\nI check tokens every " . (int) env('WATCH_INTERVAL_MIN', 10) . ' minutes' . ($l['stream']['on'] ? ' (and follow prices live)' : '') . ", wallets every " . (int) env('WALLET_WATCH_INTERVAL_MIN', 60) . " minutes, and message you here. Tap to stop an alert." : "No alerts yet. Tap below, send <code>/watch BONK drops 10%</code>, or tap Alert me under any token."), $rows];
            case 'trader':
                return self::traderScreen();
            case 'aitrader':
                return self::traderScreen('ai');
            case 'account':
                return self::accountScreen($client);
            case 'skills':
                return self::skillsScreen($client);
            case 'guides':
                return self::guidesScreen();
            case 'smart':
                return self::smartScreen();
            case 'pulse':
                return self::pulseScreen();
            case 'track':
                return self::trackScreen();
            case 'log':
                return self::logScreen();
            case 'eval':
                return self::evalScreen();
            case 'recent':
                return self::recentScreen();
            case 'agents':
                return self::agentsScreen();
            case 'words':
                return self::wordsScreen(null);
            default:
                return [self::menuText($client), [
                    [["Is this token safe?", 'ck'], ["Check before I buy", 'gd']],
                    [["Scan a wallet", 'xr'], ["My alerts", 'wl']],
                    [["Practice account", 'ac'], ["Market today", 'mk']],
                    [["Rule robot", 'tr'], ["AI robot", 'ta']],
                    [["More research", 'rt'], ["All agents", 'sk']],
                    [["Ask a question", 'as'], ["Behind the scenes", 'ag']],
                    [["Words explained", 'gx'], ["How it works", 'gl'], ["Help", 'h']],
                    [["Open the website", 'url' => $site . '/']],
                ], ['banner' => true]];
        }
    }

    // Screens that wait for input, with quick picks where they make sense.
    private static function promptScreen($chat, string $client, string $op): array
    {
        $cancel = [["Cancel", 'cx']];
        $picks = function (string $prefix) {
            $rows = [];
            $i = 0;
            foreach (self::QUICK as $sym => $mint) {
                $rows[(int) floor($i++ / 3)][] = [$sym, $prefix . ':' . $mint];
            }
            return $rows;
        };
        $set = function ($st) use ($chat) {
            if ($chat) {
                self::setState($chat, $st);
            }
        };
        switch ($op) {
            case 'ck':
                $set('k');
                return array_merge(["<b>Is this token safe?</b>\nTap one below, or send any token name, ticker or address. Send a wallet address instead to scan that wallet."], [array_merge($picks('k'), [[["Words explained", 'gx'], self::MENU]])]);
            case 'wy':
                $set('y');
                return ["<b>Why did the price move?</b>\nTap one, or send a token name or address.", array_merge($picks('y'), [[self::MENU]])];
            case 'btp':
                $set('b');
                return ["<b>Test the robot's rules</b>\nI replay the rule robot's buy and sell rules on the last 40 days of hourly prices, with the real cost of trading, and compare the result with simply holding. Tap one or send a token name.", array_merge($picks('b'), [[self::MENU]])];
            case 'dsp':
                $set('ds');
                return ["<b>Token history</b>\nEvery report I wrote on a token, how its risk changed, and what happened after each call. Tap one or send a token name.", array_merge($picks('ds'), [[self::MENU]])];
            case 'avp':
                $set('av');
                return ["<b>Verdict saved on Solana</b>\nWhen I check a token, I also save my verdict on the Solana blockchain, once a day per token, where nobody can change it. This reads it back from the chain. Tap one or send a token name.", array_merge($picks('av'), [[self::MENU]])];
            case 'xp':
                $set('x');
                return ["<b>Sell a token</b>\nTap one or send a token name. I show what you would get first, then build the sale for your own wallet to sign.", array_merge($picks('x'), [[self::MENU]])];
            case 'pmp':
                $set('p');
                $rows = [];
                foreach (Db::all("SELECT mint, symbol FROM outcomes WHERE price0 > 0 AND COALESCE(p_24h, p_1h) IS NOT NULL AND COALESCE(p_24h, p_1h) <= price0 * 0.5 GROUP BY mint ORDER BY MAX(t0) DESC LIMIT 6") as $i => $o) {
                    $rows[(int) floor($i / 3)][] = [strtoupper((string) $o['symbol']), 'p:' . $o['mint']];
                }
                $rows[] = [self::MENU];
                return ["<b>Why did it crash?</b>\n" . (count($rows) > 1 ? 'Tokens I checked that later fell by half or more are below. Tap one, or send any token name.' : 'Send the name or address of a token that crashed.'), $rows];
            case 'cpk':
                $set('cv');
                $rows = [];
                foreach (self::PAIRS as $i => $pair) {
                    $rows[(int) floor($i / 2)][] = [str_replace('|', ' vs ', $pair), 'cv:' . $pair];
                }
                $rows[] = [self::MENU];
                return ["<b>Compare tokens</b>\nTap a pair, or send two or three names, for example <code>BONK WIF</code>.", $rows];
            case 'xr':
                $set('xr');
                return ["<b>Scan a wallet</b>\nSend a Solana wallet address. I list what it holds and what it is worth, check every token for traps, and flag what looks risky: too much in one token, too little in stablecoins, or a position too big to sell easily. Then I suggest how to rebalance.", [$cancel]];
            case 'vr':
                $set('vr');
                return ["<b>Was a report changed?</b>\nEvery report gets a receipt on Solana. Send the transaction signature shown on a report, and I compare the receipt with the report as it is today.", [$cancel]];
            case 'od':
                $set('od');
                return ["<b>Your orders</b>\nSend your wallet address to see your open limit and DCA orders on Jupiter, with my latest safety view of each token.", [$cancel]];
            case 'as':
                $set('as');
                return ["<b>Ask a question</b>\nAsk in your own words, for example <i>Should I buy JUP or BONK with 1 SOL?</i>" . (Llm::available() ? '' : "\n\n<i>The AI is not set up on this server yet, so I answer with a safety check of the token you name.</i>"), [$cancel]];
            case 'wap':
                $set('wa');
                return ["<b>Alert for a token</b>\nSend a token and when to tell you, for example <code>BONK drops 10% or liquidity falls 25%</code>. Or send just a name for the standard alert.", [$cancel]];
        }
        return self::screen('menu', $client);
    }

    private static function chooseScreen(array $choose, string $kind, $amount): array
    {
        $op = ['token' => 'k', 'move' => 'y', 'guard' => 'g', 'backtest' => 'b', 'postmortem' => 'p'];
        $o = isset($op[$kind]) ? $op[$kind] : 'k';
        $rows = [];
        $lines = [];
        foreach (array_slice($choose['options'], 0, 5) as $c) {
            $lines[] = '<b>' . self::h($c['symbol']) . '</b> ' . self::h($c['name']) . ', ' . self::h(Format::usd($c['liq'], true)) . " in its trading pools\n     <code>" . self::h(short_addr($c['mint'], 6, 6)) . '</code>';
            $rows[] = [[$c['symbol'] . ' ' . short_addr($c['mint']) . ($c['listed'] ? ' (on CoinGecko)' : ''), $o === 'g' ? 'g:' . ($amount ?: 1) . ':' . $c['mint'] : $o . ':' . $c['mint']]];
        }
        $rows[] = [self::MENU];
        return ["<b>Which one did you mean?</b>\n" . self::h($choose['note']) . "\n\n" . implode("\n", $lines) . "\n\n= listed on CoinGecko. Copycat tokens often reuse famous names, so compare the address.", $rows];
    }

    private static function notFound(string $what): array
    {
        return ["I could not find a Solana token called <b>" . self::h($what) . '</b>. Check the spelling, or paste its address.', [[["Try another token", 'ck'], self::MENU]]];
    }

    private static function exitScreen($mint, $reportId): array
    {
        if (!$mint) {
            return ["Send a token, for example <code>/exit BONK</code>.", [[self::MENU]]];
        }
        $v = Orders::verdict($mint);
        $blink = 'https://dial.to/?action=solana-action:' . rawurlencode(Agent::publicUrl('/api/actions/exit?mint=' . $mint));
        $rows = [[["Open the sell page", 'url' => Agent::publicUrl('/exit?mint=' . $mint)]], [["Sell with a Blink", 'url' => $blink]]];
        $rows[] = $reportId ? [["Back to the report", 'r:' . $reportId], self::MENU] : [self::MENU];
        return ["<b>Sell a token</b> (one-tap exit)\n<code>" . self::h(short_addr($mint, 6, 6)) . "</code>\n\nI read how much you hold and show what you would get for selling 25, 50 or 100 percent on Jupiter, a Solana exchange. I warn you if your sale would move the price a lot. Your own wallet signs the sale; I never hold your money.\n\nA Blink is the same sale as a link that opens in your wallet."
            . ($v ? "\n\nMy latest report on it, " . self::h(ago($v['created_at'])) . ': ' . self::h(self::plainTitle($v['title'])) . ($v['risk_level'] ? ', ' . self::h($v['risk_level']) . ' risk' : '') : ''), $rows];
    }

    private static function watchAdd(string $client, string $arg, $reportId = null): array
    {
        if ($arg === '') {
            return ["Tell me which token and when to alert you, for example:\n<code>/watch BONK drops 10% or liquidity falls 25%</code>\n(liquidity is the money in its trading pools)", [[["My alerts", 'wl'], self::MENU]]];
        }
        $rule = is_sol_address($arg) ? ['q' => $arg, 'move_pct' => 10, 'liq_drop_pct' => 25, 'dir' => 'any'] : Watcher::parseRule($arg);
        $r = Watcher::add($client, $rule['q'], $rule);
        $rows = [];
        if ($reportId) {
            $rows[] = [["Back to the report", 'r:' . $reportId]];
        }
        $rows[] = [["My alerts", 'wl'], self::MENU];
        if (!$r['ok']) {
            return ["Could not set that alert: " . self::h($r['error']), $rows];
        }
        $move = ['up' => 'rises ', 'down' => 'falls '];
        return ["<b>Alert set for " . self::h(strtoupper((string) $r['symbol'])) . "</b>\nI check it every " . (int) env('WATCH_INTERVAL_MIN', 10) . ' minutes and message you here if the price ' . (isset($move[$rule['dir']]) ? $move[$rule['dir']] : 'moves ') . (float) $rule['move_pct'] . '%' . (isset($move[$rule['dir']]) ? '' : ' up or down') . ', or if the money in its trading pools (liquidity) falls ' . (float) $rule['liq_drop_pct'] . "%. Each alert comes with a button to sell in one tap.", $rows];
    }

    private static function unwatchByName(string $client, string $arg): array
    {
        $n = 0;
        foreach (Watcher::listFor($client)['items'] as $w) {
            if ($arg !== '' && (strcasecmp(str_replace('$', '', $w['symbol']), str_replace('$', '', $arg)) === 0 || $w['mint'] === $arg)) {
                $n += Watcher::remove($client, (int) $w['id']) ? 1 : 0;
            }
        }
        $s = self::screen('watchlist', $client);
        return [($n ? "Alert removed for <b>" . self::h($arg) . "</b>.\n\n" : "You have no alert for <b>" . self::h($arg) . "</b>.\n\n") . $s[0], $s[1]];
    }

    private static function traderScreen(string $book = 'rules'): array
    {
        $isAi = $book === 'ai';
        $st = Trader::stats($book);
        $site = Agent::publicUrl('');
        $mode = $st['mode'] === 'live' ? "trading a real wallet on Solana" : "pretend money, real prices from Jupiter";
        $eq = $st['equity'];
        $ret = $st['bankroll'] && $eq !== null ? ($eq / $st['bankroll'] - 1) * 100 : null;
        $closed = count($st['closed']);
        $lines = [$isAi ? "<b>AI robot</b>  <i>pretend money, real prices</i>" : "<b>Rule robot</b>  <i>" . $mode . '</i>', ''];
        $view = $isAi ? json_decode((string) Db::kvGet('ai_trader_view', ''), true) : null;
        $lines[] = "Worth <b>" . ($eq !== null ? self::h(rtrim(rtrim(number_format($eq, 3, '.', ','), '0'), '.')) . ' SOL' : 'n/a') . '</b>' . ($ret !== null ? ' (' . self::h(Format::pct($ret)) . ' since it started)' : '') . ($st['equity_usd'] ? ', ' . self::h(Format::usd($st['equity_usd'], true)) : '');
        $lines[] = count($st['open']) . ' open, ' . $st['wins'] . ' won, ' . ($closed - $st['wins']) . ' lost' . ($closed ? ', profit or loss on closed trades ' . self::h(($st['realized'] >= 0 ? '+' : "\u{2212}") . rtrim(rtrim(number_format(abs($st['realized']), 4, '.', ''), '0'), '.')) . ' SOL' : '');
        $rows = [];
        if ($st['open']) {
            $lines[] = '';
            $lines[] = '<b>Open trades</b>';
            foreach ($st['open'] as $i => $p) {
                $chg = (float) $p['entry_price'] > 0 ? ((float) $p['last_price'] / (float) $p['entry_price'] - 1) * 100 : 0;
                $lines[] = '<b>' . self::h($p['symbol']) . '</b> ' . self::h(Format::pct($chg)) . ', ' . self::h(Format::usd($p['entry_price'])) . ' to ' . self::h(Format::usd($p['last_price'])) . ', ' . self::h(ago($p['entry_at']));
                if ($isAi && !empty($p['thesis'])) {
                    $lines[] = '     <i>' . self::h(mb_strimwidth((string) $p['thesis'], 0, 150, '...')) . '</i>';
                }
                if ($i < 6) {
                    $rows[(int) floor($i / 3)][] = [$p['symbol'], 'r:' . $p['entry_run']];
                }
            }
        }
        if ($st['closed']) {
            $lines[] = '';
            $lines[] = '<b>Recently sold</b>';
            foreach (array_slice($st['closed'], 0, 3) as $p) {
                $res = (float) $p['exit_sol'] - (float) $p['sol_in'];
                $lines[] = ($res >= 0 ? 'Won: ' : 'Lost: ') . '<b>' . self::h($p['symbol']) . '</b> ' . self::h(Format::pct(($p['exit_sol'] / $p['sol_in'] - 1) * 100)) . ', ' . self::h((string) $p['exit_reason']);
            }
        }
        $recent = array_slice($st['log'], 0, 5);
        if ($recent) {
            $icon = ['buy' => "Bought", 'sell' => "Sold", 'skip' => "Skipped", 'hold' => "Held", 'error' => "Error on"];
            $lines[] = '';
            $lines[] = '<b>Latest decisions</b>';
            foreach ($recent as $l) {
                $note = str_replace(['Due diligence', 'Market regime'], ['Token check', 'Market mood'], (string) $l['note']);
                $lines[] = (isset($icon[$l['action']]) ? $icon[$l['action']] : $l['action']) . ' <b>' . self::h($l['symbol'] ?: short_addr($l['mint'])) . '</b>, ' . self::h(ago($l['at'])) . ($l['action'] === 'skip' ? "\n     <i>" . self::h(mb_substr($note, 0, 90)) . '</i>' : '');
            }
            if ($recent[0]['run_id'] && !$isAi) {
                $rows[] = [["Latest decision", 'r:' . $recent[0]['run_id']]];
            }
        }
        if ($isAi) {
            if ($view && !empty($view['view'])) {
                array_splice($lines, 4, 0, ['', '<b>How the AI sees the market</b>, ' . self::h(ago($view['at'])), '<i>' . self::h(mb_strimwidth((string) $view['view'], 0, 600, '...')) . '</i>']);
            }
            $lines[] = '';
            $lines[] = "It decides every " . (int) $st['every'] . ' minutes' . ($st['last'] ? ' (last ' . self::h(ago($st['last'])) . ')' : '') . '. An AI reads market data from CoinGecko and suggests trades with its reasons. Every number it writes is checked against the source, and every buy must still pass the token check and the buy rules.';
            $rows[] = Llm::available() ? [["Let the AI robot decide now", 'air'], ["Refresh", 'ta']] : [["Refresh", 'ta']];
            $rows[] = $view && !empty($view['run']) ? [["Its latest decision", 'r:' . $view['run']], ["Rule robot", 'tr']] : [["Rule robot", 'tr']];
            $rows[] = [["Open on the website", 'url' => $site . '/trader?book=ai'], self::MENU];
            return [implode("\n", $lines), $rows];
        }
        $lines[] = '';
        $lines[] = "It checks every " . (int) $st['every'] . ' minutes' . ($st['last'] ? ' (last ' . self::h(ago($st['last'])) . ')' : '') . '. It buys only when the token check passes, Jupiter gives an exact price and every buy rule passes. It sells when a loss limit or a profit target is hit, when the price drops a set amount from its best level (a trailing stop), when a trade has been open too long, or when the risk goes up.';
        $rows[] = [["Refresh", 'tr'], ["Test the rules", 'btp']];
        $rows[] = Llm::available() ? [["AI robot", 'ta'], ["Open on the website", 'url' => $site . '/trader']] : [["Open on the website", 'url' => $site . '/trader']];
        $rows[] = [self::MENU];
        return [implode("\n", $lines), $rows];
    }

    private static function smartScreen(): array
    {
        $ws = Db::all('SELECT address, realized, win_rate, found_via FROM smart_wallets WHERE active = 1 ORDER BY realized DESC LIMIT 5');
        $sig = Db::all('SELECT at, wallet, mint, symbol, value_usd FROM smart_signals ORDER BY at DESC LIMIT 5');
        $n = (int) Db::one('SELECT COUNT(*) AS n FROM smart_wallets WHERE active = 1')['n'];
        $lines = ["<b>Smart money</b>  <i>wallets with a good record</i>", '<i>I follow wallets whose past trades made money, checked with their profit and loss on CoinGecko, and look at them again every hour.</i>', ''];
        $rows = [];
        if ($sig) {
            $lines[] = '<b>What they bought lately</b>';
            foreach ($sig as $i => $s) {
                $lines[] = "<b>" . self::h(strtoupper((string) $s['symbol'])) . '</b>, ' . self::h(Format::usd($s['value_usd'], true)) . ' bought by <code>' . self::h(short_addr($s['wallet'])) . '</code>, ' . self::h(ago($s['at']));
                if ($i < 3) {
                    $rows[0][] = ['Check ' . strtoupper((string) $s['symbol']), 'k:' . $s['mint']];
                }
            }
            $lines[] = '';
        } else {
            $lines[] = "No new buys yet. A new buy shows up once I have looked at a wallet twice, an hour apart.";
            $lines[] = '';
        }
        $lines[] = '<b>Best wallets</b> (I follow ' . $n . ')';
        foreach ($ws as $w) {
            $lines[] = "<code>" . self::h(short_addr($w['address'])) . '</code> ' . self::h(Format::usd($w['realized'], true)) . ' made on sales, ' . self::h(Format::pct($w['win_rate'], false)) . ' of its tokens in profit';
        }
        $rows[] = [["Refresh", 'sm'], ["Open on the website", 'url' => Agent::publicUrl('/smart')]];
        $rows[] = [self::MENU];
        return [implode("\n", $lines), array_values($rows)];
    }

    private static function pulseScreen(): array
    {
        $p = Agent::pulse();
        $L = ["<b>Prices now</b>", '<i>From CoinGecko, ' . self::h(substr((string) $p['fetched_at'], 11, 5)) . ' UTC. Change over the last 24 hours.</i>', ''];
        $arrow = function ($v) {
            return $v === null ? '' : Format::pct($v);
        };
        if ($p['sol']) {
            $L[] = "<b>SOL</b> " . self::h(Format::usd($p['sol']['price'])) . '  ' . self::h($arrow($p['sol']['chg24']));
        }
        foreach ($p['majors'] as $m) {
            $L[] = "- <b>" . self::h($m['symbol']) . '</b> ' . self::h(Format::usd($m['price'])) . '  ' . self::h($arrow($m['chg24']));
        }
        if ($p['global']) {
            $L[] = "All crypto together is worth " . self::h(Format::usd($p['global']['mcap'], true)) . '  ' . self::h($arrow($p['global']['chg24']));
        }
        if ($p['sectors']) {
            $L[] = '';
            $L[] = '<b>Themes</b> (what all their tokens are worth)';
            foreach ($p['sectors'] as $s) {
                if (!$s['mcap']) {
                    continue;
                }
                $L[] = self::h($s['name']) . ' ' . self::h(Format::usd($s['mcap'], true)) . '  ' . self::h($arrow($s['chg24']));
            }
        }
        $rows = [];
        if ($p['trending']) {
            $L[] = '';
            $L[] = '<b>Trending on Solana</b>';
            foreach (array_slice($p['trending'], 0, 6) as $i => $t) {
                $L[] = "<b>" . self::h($t['symbol']) . '</b> ' . self::h(Format::usd($t['price'])) . '  ' . self::h($arrow($t['chg24'])) . ', ' . self::h(Format::usd($t['liq'], true)) . ' in its pool';
                if ($t['mint'] && $i < 6) {
                    $rows[(int) floor($i / 3)][] = ['Check ' . $t['symbol'], 'k:' . $t['mint']];
                }
            }
        }
        if ($p['insights']) {
            $L[] = '';
            $L[] = '<b>Notes from CoinGecko</b>';
            foreach (array_slice($p['insights'], 0, 2) as $in) {
                $L[] = self::h($in['title']);
            }
        }
        $L[] = '';
        $L[] = '<i>Data by CoinGecko API.</i>';
        $rows[] = [["Refresh", 'pu'], ["Today's summary", 'br']];
        $rows[] = [["Market today", 'mk'], self::MENU];
        return [implode("\n", $L), $rows];
    }

    private static function trackScreen(): array
    {
        $stats = Outcomes::stats();
        $pend = Outcomes::pending();
        $groups = [
            'scout' => ["New tokens, checked", ['keep' => 'Passed', 'drop' => 'Turned down']],
            'trade' => ["Rule robot", ['BUY' => 'Bought', 'SKIP' => 'Skipped']],
            'trade_ai' => ["AI robot", ['BUY' => 'Bought', 'SKIP' => 'Skipped']],
            'guard' => ["Check before you buy", ['ALLOW' => 'Looks OK to buy', 'WARN' => 'Be careful', 'BLOCK' => 'Do not buy']],
            'token' => ["Token check", ['Low' => 'Low risk', 'Moderate' => 'Moderate risk', 'High' => 'High risk', 'Critical' => 'Critical risk']],
        ];
        $L = ["<b>How my calls turned out</b>", '<i>For my ' . number_format($pend['n']) . ' decisions, I look up the price on CoinGecko again 1 hour, 24 hours and 7 days later. The typical change is the middle result.</i>'];
        foreach ($groups as $k => $g) {
            if (empty($stats[$k])) {
                continue;
            }
            $L[] = '';
            $L[] = '<b>' . $g[0] . '</b>';
            foreach ($g[1] as $lab => $name) {
                if (!isset($stats[$k][$lab])) {
                    continue;
                }
                $r = $stats[$k][$lab];
                $h = isset($r['24h']) ? '24h' : (isset($r['1h']) ? '1h' : null);
                $L[] = "- " . $name . ' (' . (int) $r['n'] . '): ' . ($h ? 'typical change ' . self::h(Format::pct($r[$h]['median'])) . ' after ' . $h . ', ' . self::h(Format::pct(max($r[$h]['crash'], $r[$h]['dead']), false)) . ' crashed or gone' : 'waiting for prices');
            }
        }
        $mult = Calibrate::multipliers();
        $L[] = '';
        $L[] = "Learning from results: " . ($mult ? count(array_filter($mult, function ($m) {
            return (float) $m !== 1.0;
        })) . ' of my checks now count more or less because of these results.' : 'waiting until decisions are 24 hours old.');
        return [implode("\n", $L), [[["Open on the website", 'url' => Agent::publicUrl('/track')]], [["Behind the scenes", 'ag'], self::MENU]]];
    }

    private static function logScreen(): array
    {
        $rows = Db::all("SELECT a.kind, a.message, a.run_id, a.created_at, r.source FROM activity a LEFT JOIN runs r ON r.id = a.run_id WHERE COALESCE(r.source, '') != 'chat' ORDER BY a.created_at DESC LIMIT 10");
        $L = ["<b>What the agent did</b>", '<i>My latest actions, and which ones I did on my own without anyone asking.</i>', ''];
        $btn = [];
        foreach ($rows as $i => $r) {
            $L[] = '- ' . self::h(mb_substr(self::plainTitle($r['message'], $r['kind']), 0, 70)) . ' <i>' . self::h(ago($r['created_at'])) . ($r['source'] === 'cron' || $r['source'] === 'trader' ? ', on its own' : '') . '</i>';
            if ($r['run_id'] && count($btn) < 3) {
                $btn[] = [self::btnTitle($r['message'], 18, $r['kind']), 'r:' . $r['run_id']];
            }
        }
        $kv = ['last_trader' => 'Rule robot', 'last_scout' => 'New tokens', 'last_watch' => 'Alerts', 'last_smart' => 'Smart money', 'last_narrative' => 'Hot themes', 'last_depeg' => 'Stablecoin check'];
        $loops = [];
        foreach ($kv as $k => $n) {
            $t = (int) Db::kvGet($k, 0);
            $loops[] = $n . ' ' . ($t ? ago($t) : 'not yet');
        }
        $L[] = '';
        $L[] = "Last run on their own: " . self::h(implode(', ', $loops));
        $rows2 = $btn ? [array_slice($btn, 0, 3)] : [];
        $rows2[] = [["Everything on the website", 'url' => Agent::publicUrl('/agent')], ["Refresh", 'al']];
        $rows2[] = [["Behind the scenes", 'ag'], self::MENU];
        return [implode("\n", $L), $rows2];
    }

    private static function evalScreen(): array
    {
        $a = (array) json_decode((string) Db::kvGet('eval_verifier', '{}'), true);
        $b = (array) json_decode((string) Db::kvGet('eval_llm', '{}'), true);
        $L = ["<b>Honesty test</b>", '<i>Can I be tricked into writing a number that has no source?</i>', ''];
        if (!empty($a['ok'])) {
            $L[] = "Made-up numbers caught: <b>" . (int) $a['tally']['flag'][1] . ' of ' . (int) $a['tally']['flag'][0] . '</b>';
            $L[] = "True numbers kept: <b>" . (int) $a['tally']['pass'][1] . ' of ' . (int) $a['tally']['pass'][0] . '</b>';
            $L[] = "A known weak spot, shown on purpose: numbers written as words, like \"twelve\".";
            $L[] = '<i>' . count($a['cases']) . ' trick sentences made from a real ' . self::h(strtoupper((string) $a['symbol'])) . ' report, tested ' . self::h(ago($a['at'])) . '.</i>';
        } else {
            $L[] = 'Not run yet. It runs once a day.';
        }
        $L[] = '';
        $L[] = "Trick questions for the AI: " . (!empty($b['ok']) ? count($b['rows']) . ' asked' : 'waiting until an AI model is set up on the server.');
        return [implode("\n", $L), [[["Every test sentence", 'url' => Agent::publicUrl('/eval')]], [["Behind the scenes", 'ag'], self::MENU]]];
    }

    private static function recentScreen(): array
    {
        $L = ["<b>Latest reports</b>", '<i>Tap one to open it.</i>', ''];
        $rows = [];
        foreach (array_values(array_filter(Store::recent(12), function ($r) {
            return $r['kind'] !== 'wallet';
        })) as $i => $r) {
            if ($i >= 8) {
                break;
            }
            $L[] = '- ' . self::h(self::plainTitle($r['title'], $r['kind'])) . ' <i>' . self::h(ago($r['created_at'])) . '</i>';
            $rows[(int) floor($i / 2)][] = [self::btnTitle($r['title'], 22, $r['kind']), 'r:' . $r['id']];
        }
        $rows[] = [["Refresh", 'rc'], self::MENU];
        return [implode("\n", $L), $rows];
    }

    private static function agentsScreen(): array
    {
        $site = Agent::publicUrl('');
        $sol = rtrim(rtrim(number_format(Paywall::price() / 1e9, 9, '.', ''), '0'), '.');
        return ["<b>For developers and AI agents</b>\n\n"
            . "<b>MCP server</b>: " . count(Api::tools()) . " tools that AI apps such as Claude can call (token checks, check before you buy, test the rules, stablecoin check, the robots' trades and more):\n<code>claude mcp add --transport http proofhound " . self::h($site) . "/mcp</code>\n\n"
            . "<b>Pay per report</b> (x402): ask for a report without paying and you get a payment request (HTTP 402) with a Solana Pay reference. Pay " . self::h($sol) . " SOL on " . self::h(Paywall::network()) . ", send the request again with the <code>X-PAYMENT</code> header, and the report comes back.\n\n"
            . "<b>Blinks</b> (Solana Actions, links that open in a wallet): a buy that is checked first, and a one-tap sell.\n<b>JSON API</b>: <code>/api/guard?mint=...&amp;amount=1</code>", [
            [["Pay per report", 'url' => $site . '/pay'], ["Check a buy and Blinks", 'url' => $site . '/guard']],
            [["Behind the scenes", 'ag'], self::MENU],
        ]];
    }

    private static function dossierScreen(string $mint): array
    {
        $runs = Db::all("SELECT id, kind, title, symbol, risk_level, risk_score, created_at FROM runs WHERE mint = ? AND kind != 'wallet' AND " . Store::NOT_CHAT . " ORDER BY created_at DESC LIMIT 40", [$mint]);
        if (!$runs) {
            return ["No reports on <code>" . self::h(short_addr($mint, 6, 6)) . "</code> yet. Check it once and its history starts here.", [[["Check it now", 'k:' . $mint]], [self::MENU]]];
        }
        $sym = '';
        $scores = [];
        $latest = null;
        foreach ($runs as $r) {
            $sym = $sym ?: strtoupper((string) $r['symbol']);
            if ($r['kind'] === 'token' && !$latest) {
                $latest = $r;
            }
            if (in_array($r['kind'], ['token', 'trade'], true) && $r['risk_score'] !== null && count($scores) < 6) {
                $scores[] = (int) $r['risk_score'];
            }
        }
        $L = ["<b>Token history: " . self::h($sym) . '</b>', '<code>' . self::h(short_addr($mint, 6, 6)) . '</code>', ''];
        $L[] = count($runs) . ' report' . (count($runs) === 1 ? '' : 's') . ($latest ? '. Latest check: ' . self::h($latest['risk_level']) . ' risk (' . (int) $latest['risk_score'] . ' of 100), ' . self::h(ago($latest['created_at'])) : '');
        if (count($scores) > 1) {
            $L[] = "Risk score over time, oldest first: " . implode(', ', array_reverse($scores));
        }
        $outs = Db::all('SELECT kind, label, price0, p_1h, p_24h, p_7d, t0 FROM outcomes WHERE mint = ? ORDER BY t0 DESC LIMIT 5', [$mint]);
        if ($outs) {
            $L[] = '';
            $L[] = '<b>What the price did after each decision</b>';
            foreach ($outs as $o) {
                $after = $o['p_24h'] !== null ? ['24h', $o['p_24h']] : ($o['p_1h'] !== null ? ['1h', $o['p_1h']] : null);
                $L[] = "- " . self::h(self::outcomeName((string) $o['kind'], (string) $o['label'])) . ', ' . ($after ? self::h(Format::pct(((float) $after[1] / (float) $o['price0'] - 1) * 100)) . ' after ' . $after[0] : 'waiting for prices');
            }
        }
        $pos = Db::all('SELECT status, entry_price, sol_in, exit_sol, exit_reason, book FROM trader_positions WHERE mint = ? ORDER BY entry_at DESC LIMIT 3', [$mint]);
        foreach ($pos as $p) {
            $L[] = ($p['book'] === 'ai' ? 'AI robot' : 'Rule robot') . ': ' . ($p['status'] === 'open' ? 'still holding, bought at ' . self::h(Format::usd($p['entry_price'])) : 'sold, ' . self::h(Format::pct(($p['exit_sol'] / $p['sol_in'] - 1) * 100)) . ' (' . self::h((string) $p['exit_reason']) . ')');
        }
        $rows = [];
        foreach (array_slice($runs, 0, 4) as $i => $r) {
            $rows[(int) floor($i / 2)][] = [self::btnTitle($r['title'], 20, $r['kind']), 'r:' . $r['id']];
        }
        $rows[] = [["Check it again", 'k:' . $mint], ["Saved verdict", 'av:' . $mint]];
        $rows[] = [["Open on the website", 'url' => Agent::publicUrl('/t/' . $mint)], self::MENU];
        return [implode("\n", $L), $rows];
    }

    private static function verdictScreen(string $mint): array
    {
        try {
            $a = Attest::read($mint);
        } catch (\Throwable $e) {
            $a = ['ok' => false, 'error' => 'Could not read Solana right now.'];
        }
        $rows = [[["History", 'ds:' . $mint], ["Check it again", 'k:' . $mint]], [self::MENU]];
        if (empty($a['ok'])) {
            return ["<b>Verdict saved on Solana</b>\n" . self::h(isset($a['error']) ? $a['error'] : 'Not available.'), $rows];
        }
        if (empty($a['found'])) {
            return ["<b>Verdict saved on Solana</b>\n<code>" . self::h(short_addr($mint, 6, 6)) . "</code>\n\nI found no saved verdict from the last 8 days. After a token check I save one verdict per token per day, as long as my wallet has SOL to pay the network fee on " . self::h(Solana::anchorCluster()) . '.', $rows];
        }
        $v = $a['verdict'];
        array_unshift($rows, [["See it on Solana", 'url' => $a['explorer']]]);
        return ["<b>Verdict saved on Solana</b>, read back from the Solana Attestation Service\n\n"
            . '<b>' . self::h($v['level']) . ' risk</b>, score ' . (int) $v['score'] . " of 100\n"
            . (int) $v['traced'] . ' of ' . (int) $v['figures'] . " numbers came with their source\n"
            . self::h($a['date']) . ' on ' . self::h($a['cluster']) . "\n"
            . "Signed by <code>" . self::h(short_addr($a['signer'])) . "</code>\n\nAny app or bot can read it straight from Solana, without having to trust Proofhound.", $rows];
    }

    private static function verifyScreen(string $sig): array
    {
        $v = Anchor::verify(trim($sig));
        $rows = [[["Check another receipt", 'vr'], self::MENU]];
        if (empty($v['ok'])) {
            return ["<b>Was the report changed?</b>\n" . self::h(isset($v['error']) ? $v['error'] : 'Could not check it.'), $rows];
        }
        if (!empty($v['explorer'])) {
            array_unshift($rows, [["See it on Solana", 'url' => $v['explorer']]]);
        }
        if (!empty($v['report_id']) && Store::report((string) $v['report_id'])) {
            array_unshift($rows, [["The report", 'r:' . $v['report_id']]]);
        }
        return ["<b>Was the report changed?</b>\n\n" . (!empty($v['match']) ? "<b>No. It matches its receipt on Solana.</b> " : "<b>It does not match its receipt on Solana.</b> ") . self::h(isset($v['reason']) ? $v['reason'] : '') . "\n\nNetwork: " . self::h($v['cluster']) . (!empty($v['signer']) ? "\nSigned by <code>" . self::h(short_addr($v['signer'])) . '</code>' : ''), $rows];
    }

    private static function ordersScreen(string $account): array
    {
        $account = trim($account);
        if (!is_sol_address($account)) {
            return ["That is not a Solana wallet address.", [[["Try again", 'od'], self::MENU]]];
        }
        $l = Orders::list($account);
        $L = ["<b>Your orders</b> for <code>" . self::h(short_addr($account)) . '</code>', '<i>Buy later at a price (limit order) and buy in parts on a schedule (DCA), on Jupiter.</i>', ''];
        if (!$l['orders']) {
            $L[] = $l['ok'] ? 'No open limit or DCA orders on Jupiter.' : 'Jupiter did not answer. Try again in a minute.';
        }
        foreach ($l['orders'] as $o) {
            $v = $o['verdict'];
            $bad = $v && (in_array($v['risk_level'], ['High', 'Critical'], true) || $v['kind'] === 'postmortem' || guard_stopped($v['title']));
            $L[] = ($bad ? 'Flagged: ' : '') . ($o['kind'] === 'dca' ? 'Buying in parts (DCA)' : 'Buying at a price (limit)') . ': <code>' . self::h(short_addr($o['out'])) . '</code>' . ($v ? ', ' . self::h(self::plainTitle($v['title'])) : ', no report from me yet');
        }
        $L[] = '';
        $L[] = "= a newer report of mine warns about the token. To cancel an order, open the orders page and sign once with your wallet.";
        return [implode("\n", $L), [[["Open my orders", 'url' => Agent::publicUrl('/orders?account=' . $account)]], [["New order: at a price or in parts", 'url' => Agent::publicUrl('/guard#g-orders')], self::MENU]]];
    }

    private static function askExamples(): array
    {
        return ['Can I sell it back easily?', 'Who holds most of the supply?', 'Could the team mint more or freeze me?', 'What are the biggest risks?'];
    }

    private static function askReportPrompt(string $rid): array
    {
        $rows = [];
        foreach (self::askExamples() as $i => $q) {
            $rows[] = [[$q, 'aqx:' . $rid . ':' . $i]];
        }
        $rows[] = [["Back to the report", 'r:' . $rid], self::MENU];
        return ["<b>Ask about this report</b>\nTap a question, or send your own. I answer only from the facts in this report, each with its source.", $rows];
    }

    private static function answerScreen(array $rep, string $q): array
    {
        $a = Api::answerQuestion($rep, mb_substr($q, 0, 300));
        $g = $a['grounding'];
        $body = self::md($a['answer']);
        $foot = $a['mode'] === 'llm' ? (int) $g['grounded'] . ' of ' . (int) $g['total'] . ' numbers trace back to the report. Written by the AI model ' . self::h($a['model']) . '.' : 'Every line is copied from the facts in the report.';
        return ["<b>" . self::h(mb_substr($q, 0, 120)) . "</b>\n\n" . $body . "\n\n" . $foot,
            [[["Ask another", 'aq:' . $rep['id']], ["Back to the report", 'r:' . $rep['id']]], [self::MENU]]];
    }

    // ---------- Reports ----------

    private static function md(string $s): string
    {
        $s = preg_replace('/\s*\[(?:E\d+)(?:\s*,\s*E\d+)*\]/', '', $s);
        $s = str_replace(['⟦', '⟧', '⟪', '⟫'], '', $s);
        $s = preg_replace('#\[([^\]\[]{1,80})\]\((/[^)\s]*)\)#', '$1', $s);
        $s = self::h($s);
        return preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $s);
    }

    private static function ev(array $rep, string $label)
    {
        foreach ($rep['evidence'] as $e) {
            if ($e['label'] === $label) {
                return $e['display'];
            }
        }
        return null;
    }

    private static function evNum(array $rep, string $label)
    {
        foreach ($rep['evidence'] as $e) {
            if ($e['label'] === $label) {
                return num($e['value']);
            }
        }
        return null;
    }

    private static function issues(array $rep, int $max = 4): array
    {
        $out = [];
        foreach (['fail' => '[Fail]', 'warn' => '[Caution]'] as $st => $ic) {
            foreach ($rep['checks'] as $c) {
                if ($c['status'] === $st) {
                    $out[] = $ic . ' <b>' . self::h($c['label']) . '</b>: ' . self::md($c['detail']);
                }
            }
        }
        return array_slice($out, 0, $max);
    }

    private static function footer(array $rep): string
    {
        $g = $rep['grounding'];
        $n = (int) $g['total'];
        $src = $n > 0 ? "\n\n" . ((int) $g['grounded'] === $n ? 'All ' . $n . ' numbers come with their source' : (int) $g['grounded'] . ' of ' . $n . ' numbers come with their source') . (!empty($rep['anchor']['signature']) ? ", signed on Solana" : '') . '.' : "\n";
        return $src . "\n<i>Data by CoinGecko API. Research, not financial advice.</i>";
    }

    // Agents that take the same token or wallet, as button rows of two (the current one left out).
    const MORE_TOKEN = ['liquidity', 'traders', 'chart', 'swings', 'supply', 'whales'];
    const MORE_WALLET = ['trail', 'trades', 'coach'];

    private static function moreRows(string $what, string $arg, string $exclude): array
    {
        $btns = [];
        foreach ($what === 'wallet' ? self::MORE_WALLET : self::MORE_TOKEN as $k) {
            $rg = $k !== $exclude ? Skills\Registry::get($k) : null;
            if ($rg && strlen('rk:' . $k . ':' . $arg) <= 64) {
                $btns[] = [self::rgName($rg), 'rk:' . $k . ':' . $arg];
            }
        }
        return array_chunk($btns, 2);
    }

    // A post for X from one report: the text in a code block (tap to copy) and a button that opens X with it.
    private static function postScreen(array $rep): array
    {
        $back = ["Back to the report", 'r:' . $rep['id']];
        $p = Post::forReport($rep);
        if (!$p['ok']) {
            return [self::h($p['error']), [[$back, self::MENU]]];
        }
        $L = ["<b>A post with its sources</b>", 'Tap the text to copy it. Every number in it is a figure from the report, and the link opens its sources.', '', '<pre>' . self::h($p['post']) . '</pre>'];
        if ($p['thread']) {
            $L[] = '';
            $L[] = '<i>As a thread, the next posts:</i>';
            foreach (array_slice($p['thread'], 1) as $t) {
                $L[] = '<pre>' . self::h($t) . '</pre>';
            }
        }
        return [implode("\n", $L), [[["Post on X", 'url' => $p['intent']]], [$back, self::MENU]]];
    }

    // More checks on one token: each agent that reads a token, with what it answers.
    private static function moreChecksScreen(array $rep): array
    {
        $S = $rep['subject'];
        $sym = isset($S['symbol']) && $S['symbol'] !== '' ? strtoupper((string) $S['symbol']) : short_addr((string) $S['mint']);
        $L = ["<b>More checks on " . self::h($sym) . '</b>', 'Each one is a separate agent. Tap one to run it on this token.', ''];
        foreach (self::MORE_TOKEN as $k) {
            $rg = Skills\Registry::get($k);
            if ($rg && $k !== $rep['kind']) {
                $L[] = '<b>' . self::h(self::rgName($rg)) . '</b>: ' . self::h($rg['blurb']);
            }
        }
        $rows = self::moreRows('token', (string) $S['mint'], (string) $rep['kind']);
        $rows[] = [["Back", 'r:' . $rep['id']], self::MENU];
        return [implode("\n", $L), $rows];
    }

    public static function reportScreen(array $rep): array
    {
        if ($rep['kind'] === 'token' && !empty($rep['subject']['mint'])) {
            return self::tokenCard($rep);
        }
        $k = $rep['kind'];
        $d = $rep['data'];
        $S = $rep['subject'];
        $mint = isset($S['mint']) ? $S['mint'] : null;
        $sym = isset($S['symbol']) ? strtoupper((string) $S['symbol']) : '';
        $url = Agent::publicUrl('/r/' . $rep['id']);
        $ask = ["Ask about it", 'aq:' . $rep['id']];
        $L = [];
        $rows = [];
        if ($k === 'token' || ($k === 'trade' && isset($d['action']) && $d['action'] === 'buy')) {
            $lvl = isset($rep['risk']['level']) ? $rep['risk']['level'] : null;
            $L[] = "<b>" . self::h($sym) . '</b>  ' . self::h(isset($S['name']) ? $S['name'] : '');
            if ($k === 'trade') {
                $L[] = ($d['decision'] === 'BUY' ? "<b>Bought</b>" : "<b>Skipped</b>") . ' by the ' . (isset($d['book']) && $d['book'] === 'ai' ? 'AI robot' : 'rule robot');
            }
            if ($lvl) {
                $L[] = '<b>' . $lvl . ' risk</b>, score ' . (int) $rep['risk']['score'] . ' of 100, higher is riskier';
                $L[] = (int) $rep['risk']['passes'] . ' checks passed, ' . (int) $rep['risk']['warns'] . ' caution, ' . (int) $rep['risk']['fails'] . ' failed';
            }
            $px = self::ev($rep, 'Price');
            $liq = self::ev($rep, 'DEX liquidity across all pools');
            $vol = self::ev($rep, '24h DEX volume');
            if ($px) {
                $L[] = '';
                $L[] = 'Price ' . self::h($px) . ($liq ? ', ' . self::h($liq) . ' in its trading pools' : '') . ($vol ? "\n" . self::h($vol) . ' traded in 24h' : '');
            }
            $chg = [];
            foreach (['24h price change' => '24h', '7d price change' => '7d', '24h price change (deepest pool)' => '24h'] as $lab => $w) {
                $v = self::evNum($rep, $lab);
                if ($v !== null && !isset($chg[$w])) {
                    $chg[$w] = $w . ($v >= 0 ? ' up ' : ' down ') . Format::pct(abs($v), false);
                }
            }
            if ($chg) {
                $L[] = self::h(implode('   ', $chg));
            }
            if ($k === 'trade') {
                $L[] = '';
                $L[] = self::md($rep['summary']);
            }
            $issues = $k === 'token' ? self::issues($rep) : [];
            if ($issues) {
                $L[] = '';
                $L = array_merge($L, $issues);
            } elseif ($k === 'token' && $lvl) {
                $L[] = '';
                $L[] = "No check failed.";
            }
            $rows[] = [["Why it moved", 'y:' . $mint], ["Check a buy", 'g:1:' . $mint]];
            $rows[] = [["Test the rules", 'b:' . $mint], ["Alert me", 'w:' . $rep['id']], ["Sell", 'x:' . $rep['id']]];
            $rows[] = [$ask, ["History", 'ds:' . $mint], ["Saved verdict", 'av:' . $mint]];
        } elseif ($k === 'guard') {
            $dec = $d['decision'];
                        $L[] = "<b>Before you buy</b>: " . self::h(rtrim(rtrim(number_format($d['amount_sol'], 4, '.', ''), '0'), '.')) . ' SOL of <b>' . self::h($sym) . '</b>';
            $L[] = '<b>' . ['ALLOW' => 'Looks OK to buy', 'WARN' => 'Be careful', 'BLOCK' => 'Do not buy this'][$dec] . '</b>';
            $L[] = '';
            $L[] = self::md(preg_replace('/^\*\*Decision:[^*]*\*\*\s*/', '', $rep['summary']));
            $iss = self::issues($rep);
            if ($iss) {
                $L[] = '';
                $L = array_merge($L, $iss);
            }
            $rows[] = [["Full safety check", 'k:' . $mint], ["Sell", 'x:' . $rep['id']], $ask];
            if ($dec !== 'BLOCK') {
                $rows[] = [["Buy with my wallet", 'url' => 'https://dial.to/?action=solana-action:' . rawurlencode(Agent::publicUrl('/api/actions/guarded-swap?mint=' . $mint))], ["Buy later or in parts", 'url' => Agent::publicUrl('/guard?mint=' . $mint . '#g-orders')]];
            }
        } elseif ($k === 'wallet') {
            $lvl = isset($rep['risk']['level']) ? $rep['risk']['level'] : null;
            $pol = isset($d['policy']) ? $d['policy'] : null;
            $L[] = "<b>Wallet scan</b> <code>" . self::h(short_addr(isset($S['address']) ? $S['address'] : '', 5, 5)) . '</code>';
            if ($lvl) {
                $L[] = '<b>' . $lvl . ' risk</b>, score ' . (int) $rep['risk']['score'] . '/100 <i>(higher is riskier)</i>';
                if ($pol) {
                    $L[] = '<i>Measured against simple safety rules: at least ' . self::h((string) $pol['stable_min']) . '% in stablecoins, no token above ' . self::h((string) $pol['single_max']) . '% of the wallet, and no position bigger than ' . self::h((string) $pol['exit_max']) . "% of its token's trading pools.</i>";
                }
            }
            $L[] = '';
            $L[] = self::md($rep['summary']);
            if (!empty($d['holdings'])) {
                $L[] = '';
                $L[] = '<b>What it holds</b> <i>(tap a token to check it)</i>';
                foreach (array_slice($d['holdings'], 0, 8) as $hd) {
                    $name = self::h($hd['symbol']);
                    if (!empty($hd['mint']) && is_sol_address((string) $hd['mint']) && !in_array($hd['mint'], [Solana::WSOL, Solana::SYSTEM], true)) {
                        $name = '<a href="' . self::h(self::link('k_' . $hd['mint'])) . '">' . $name . '</a>';
                    }
                    $L[] = (!empty($hd['reasons']) ? 'Caution: ' : '') . '<b>' . $name . '</b> ' . self::h(Format::usd($hd['value'], true)) . ', ' . self::h(Format::pct($hd['share'], false)) . ' of the wallet' . (!empty($hd['reasons']) ? ' <i>' . self::h(implode(', ', $hd['reasons'])) . '</i>' : '');
                }
            }
            $iss = self::issues($rep, 3);
            if ($iss) {
                $L[] = '';
                $L = array_merge($L, $iss);
            }
            $rows[] = [["Alert me about this wallet", 'ww:' . $rep['id']], ["News on its tokens", 'nwa:' . $rep['id']]];
            $rows = array_merge($rows, self::moreRows('wallet', (string) $S['address'], 'wallet'));
            $rows[] = [["Alert me when it buys", 'cw:' . $S['address']]];
            $rows[] = [$ask];
            $rows[] = [["Rebalance plan for team wallets (Squads)", 'url' => $url]];
        } elseif ($k === 'compare' && !empty($d['tokens'])) {
            $byId = [];
            foreach ($rep['evidence'] as $e) {
                $byId[$e['id']] = $e['display'];
            }
            $L[] = "<b>" . self::h($rep['title']) . '</b>';
            $L[] = '';
            foreach ($d['tokens'] as $t) {
                $L[] = '<b>' . self::h($t['label']) . '</b> ' . self::h((string) $t['level']) . ' risk';
            }
            $L[] = '';
            foreach (array_slice($d['rows'], 0, 8) as $row) {
                $cells = [];
                foreach ($row['cells'] as $i => $c) {
                    $cells[] = self::h(isset($d['tokens'][$i]) ? $d['tokens'][$i]['label'] : '') . ' ' . self::h($c['e'] && isset($byId[$c['e']]) ? $byId[$c['e']] : 'no data') . ($row['winner'] === $i ? ' (better)' : '');
                }
                $L[] = "- <b>" . self::h($row['label']) . '</b>: ' . implode(', ', $cells);
            }
            $L[] = "<i>= safer or stronger</i>";
            foreach (array_slice($d['tokens'], 0, 3) as $t) {
                $rows[0][] = ['Check ' . $t['label'], 'k:' . $t['mint']];
            }
            $rows[] = [$ask];
        } elseif ($k === 'depeg') {
            $L[] = "<b>Stablecoin check</b>";
            $L[] = '<i>Are stablecoins still worth $1, and are staked SOL tokens (LSTs) still worth what they should be?</i>';
            $L[] = ['pass' => "Everything holds its value", 'warn' => "Something is drifting from its value", 'fail' => "Something has lost its value (it is off its peg)"][$d['worst']];
            $L[] = '';
            foreach ($rep['checks'] as $c) {
                $L[] = ['pass' => '[Pass]', 'warn' => '[Caution]', 'fail' => '[Fail]', 'unknown' => '[No data]'][$c['status']] . ' ' . self::md(preg_replace('/^([^:]+):/', '**$1**:', $c['detail']));
            }
            $rows[] = [["Check again", 'pg'], $ask];
        } elseif ($k === 'narrative') {
            $L[] = "<b>Hot themes</b>";
            $L[] = '<i>Themes are groups of tokens, such as memes or AI. Trading is the amount bought and sold in 24 hours.</i>';
            $L[] = '';
            $L[] = '<b>Heating up</b>';
            foreach (array_slice($d['hot'], 0, 5) as $c) {
                $L[] = self::h($c['name']) . ', trading ' . self::h(Format::pct($c['chg'])) . ' to ' . self::h(Format::usd($c['vol'], true));
            }
            $L[] = '';
            $L[] = '<b>Cooling</b>';
            foreach ($d['cold'] as $c) {
                $L[] = self::h($c['name']) . ', trading ' . self::h(Format::pct($c['chg']));
            }
            if (!empty($d['leaders'])) {
                $L[] = '';
                $L[] = '<b>Leading tokens on Solana</b>';
                $count = array_count_values(array_map(function ($x) {
                    return strtoupper((string) $x['symbol']);
                }, $d['leaders']));
                foreach (array_slice($d['leaders'], 0, 6) as $i => $x) {
                    $name = $x['symbol'] . ($count[strtoupper((string) $x['symbol'])] > 1 ? ' ' . short_addr($x['mint']) : '');
                    $L[] = '<b>' . self::h($name) . '</b> in ' . self::h($x['cat']) . (isset($x['live']) && !$x['live'] ? ', authorities revoked' : '');
                    $rows[(int) floor($i / 3)][] = ['Check ' . $name, 'k:' . $x['mint']];
                }
                $L[] = '<i>Authorities revoked: nobody can create more tokens or freeze yours.</i>';
            }
            $rows[] = [["Scan again", 'nr'], $ask];
        } elseif ($k === 'scout') {
            $L[] = "<b>New tokens, checked</b>";
            $L[] = '';
            $L[] = self::md($rep['summary']);
            $kept = array_values(array_filter(isset($d['pools']) ? $d['pools'] : [], function ($p) {
                return $p['verdict'] === 'keep';
            }));
            if ($kept) {
                $L[] = '';
                foreach (array_slice($kept, 0, 6) as $i => $p) {
                    $L[] = "<b>" . self::h($p['symbol']) . '</b> ' . self::h(Format::usd($p['liq'], true)) . ' in its pool, ' . self::h(Format::hours((time() - $p['created']) / 3600)) . ' old';
                    $rows[(int) floor($i / 3)][] = ['Check ' . $p['symbol'], 'k:' . $p['mint']];
                }
                $L[] = "<i>Passing my checks does not mean you should buy.</i>";
            }
            $rows[] = [["Check again", 'sc'], $ask];
        } elseif ($k === 'aitrade' || $k === 'autopilot') {
            $plain = function ($s, $n) {
                $s = str_replace(['**', '⟦', '⟧', '⟪', '⟫'], '', preg_replace('/\s*\[(?:E\d+)(?:\s*,\s*E\d+)*\]/', '', (string) $s));
                return self::h(mb_strimwidth(trim($s), 0, $n, '...'));
            };
            $L[] = $k === 'autopilot' ? "<b>Autopilot decision</b> for your practice account" : "<b>AI robot decision</b>";
            $L[] = '<i>Written by the AI model ' . self::h((string) $d['model']) . ' after looking up market data ' . count($d['tools']) . ' time' . (count($d['tools']) === 1 ? '' : 's') . '</i>';
            $L[] = '';
            $L[] = $d['view'] !== '' ? $plain($d['view'], 700) : '<i>The AI\'s view of the market was left out: it had a number I could not trace to a source.</i>';
            $L[] = '';
            if ($d['decisions']) {
                $L[] = '<b>Decisions</b>';
                                $ow = ['bought' => 'bought', 'sold' => 'sold', 'vetoed' => 'stopped by the buy rules', 'held' => 'held', 'rejected' => 'thrown out by the fact check', 'skipped' => 'not acted on', 'error' => 'failed'];
                $btn = [];
                foreach (array_slice($d['decisions'], 0, 5) as $x) {
                    $o = isset($x['outcome']) ? $x['outcome'] : 'held';
                    $name = $x['symbol'] ?: short_addr($x['mint']);
                    $L[] = '- <b>' . self::h(strtoupper($x['action']) . ' ' . $name) . '</b>, ' . (isset($ow[$o]) ? $ow[$o] : self::h($o));
                    if ($o !== 'rejected' && !empty($x['thesis'])) {
                        $L[] = '     <i>' . $plain($x['thesis'], 240) . '</i>';
                    }
                    if (!empty($x['run'])) {
                        $btn[] = [ucfirst($x['action']) . ' ' . $name, 'r:' . $x['run']];
                    }
                }
                foreach (array_chunk($btn, 2) as $chunk) {
                    $rows[] = $chunk;
                }
            } else {
                $L[] = 'No trade this run. Buying nothing is a decision too.';
            }
            $L[] = '';
            $L[] = '<i>The AI suggests. The fact check and the buy rules decide.</i>';
            $rows[] = $k === 'autopilot' ? [["Practice account", 'ac'], $ask] : [["AI robot", 'ta'], $ask];
        } elseif ($k === 'news') {
            $L[] = "<b>" . self::h(self::plainTitle($rep['title'])) . '</b>';
            $L[] = '';
            $L[] = self::md($rep['summary']);
            foreach (array_slice($rep['sections'], 0, 1) as $sec) {
                $lines = array_slice(array_filter(explode("\n", $sec['md'])), 0, 5);
                if ($lines) {
                    $L[] = '';
                    $L[] = '<b>' . self::h($sec['title']) . '</b>';
                    foreach ($lines as $ln) {
                        $L[] = self::md(preg_replace('/^\s*-\s*/', '', $ln));
                    }
                }
            }
            $rows[] = [["Refresh", !empty($S['address']) ? 'nwa:' . $rep['id'] : 'nw'], $ask];
        } elseif ($k === 'brief') {
            $L[] = "<b>Today's summary</b>  <i>the Solana market</i>";
            $L[] = '';
            $L[] = self::md($rep['summary']);
            if (!empty($d['trending'])) {
                $L[] = '';
                $L[] = '<b>Trending on Solana</b>';
                foreach (array_slice($d['trending'], 0, 5) as $i => $t) {
                    $L[] = '- <b>' . self::h($t['symbol']) . '</b>' . (!empty($t['live']) ? ', ' . implode(' and ', $t['live']) . ' authority still active' : '');
                    if ($i < 3 && !empty($t['mint'])) {
                        $rows[0][] = ['Check ' . $t['symbol'], 'k:' . $t['mint']];
                    }
                }
            }
            $rows[] = [["Refresh", 'br'], $ask];
        } else {
            $title = self::plainTitle($rep['title'], $k);
            if ($k === 'trade') {
                $title = preg_replace('/^(Practice robot|Rule robot): /', isset($d['book']) && $d['book'] === 'ai' ? 'AI robot: ' : 'Rule robot: ', $title);
            }
            $L[] = '<b>' . self::h($title) . '</b>';
            if (!empty($rep['risk']['level'])) {
                $L[] = $rep['risk']['level'] . ' risk, score ' . (int) $rep['risk']['score'] . ' of 100, higher is riskier';
            }
            $L[] = '';
            $L[] = self::md($rep['summary']);
            foreach (array_slice($rep['sections'], 0, 1) as $sec) {
                $lines = array_slice(array_filter(explode("\n", $sec['md'])), 0, 4);
                if ($lines) {
                    $L[] = '';
                    $L[] = '<b>' . self::h($sec['title']) . '</b>';
                    foreach ($lines as $ln) {
                        $L[] = "- " . self::md(preg_replace('/^\s*-\s*/', '', $ln));
                    }
                }
            }
            if ($mint && in_array($k, ['move', 'backtest', 'postmortem', 'trade'], true)) {
                $rows[] = [["Is it safe?", 'k:' . $mint], ["Check a buy", 'g:1:' . $mint]];
                $rows[] = [["Alert me", 'w:' . $rep['id']], ["Sell", 'x:' . $rep['id']], $ask];
            } elseif ($k === 'smart') {
                $rows[] = [["Smart money", 'sm'], $ask];
            } elseif ($k === 'swap') {
                $rows[] = [["Practice account", 'ac'], ["Another trade", 'acs']];
            } elseif (($rg = Skills\Registry::get($k)) && $rg['needs'] === 'token' && $mint) {
                $rows[] = [["Is it safe?", 'k:' . $mint], ["More checks", 'mc:' . $rep['id']], $ask];
            } elseif ($rg && $rg['needs'] === 'wallet' && !empty($S['address']) && is_sol_address((string) $S['address'])) {
                $rows = array_merge($rows, self::moreRows('wallet', (string) $S['address'], $k));
                if (in_array($k, ['trail', 'trades'], true)) {
                    $rows[] = [["Alert me when it buys", 'cw:' . $S['address']]];
                }
                $rows[] = [["Scan this wallet", 'xw:' . $S['address']], $ask];
            } elseif ($rg && ($rg['needs'] === 'none' || !empty($rg['optional']))) {
                $rows[] = [["Run again", 'rk:' . $k], ["All agents", 'sk'], $ask];
            } elseif ($rg) {
                $rows[] = [["All agents", 'sk'], $ask];
            } else {
                $rows[] = [$ask];
            }
        }
        $rows[] = Post::offered($rep) ? [["Full report", 'url' => $url], ["Share as a post", 'sp:' . $rep['id']], self::MENU] : [["Full report", 'url' => $url], self::MENU];
        return [implode("\n", $L) . self::footer($rep), $rows];
    }

    private static function symbolOf(string $arg): string
    {
        $flip = array_flip(self::QUICK);
        if (isset($flip[$arg])) {
            return $flip[$arg];
        }
        if (is_sol_address($arg)) {
            $r = Db::one('SELECT symbol FROM runs WHERE mint = ? AND symbol IS NOT NULL ORDER BY created_at DESC LIMIT 1', [$arg]);
            return $r ? strtoupper((string) $r['symbol']) : short_addr($arg);
        }
        return mb_substr($arg, 0, 40);
    }

    private static function mintOf(string $arg)
    {
        $arg = trim($arg);
        if (is_sol_address($arg)) {
            return $arg;
        }
        if (isset(self::QUICK[strtoupper(ltrim($arg, '$'))])) {
            return self::QUICK[strtoupper(ltrim($arg, '$'))];
        }
        $t = Resolver::resolve($arg, new Ctx(null));
        if ($t['type'] === 'choose') {
            return $t['options'][0]['mint'];
        }
        return $t['type'] === 'token' ? $t['mint'] : null;
    }

    // ---------- Running the bot ----------

    // Uploads the bot's profile photo (Bot API setMyProfilePhoto, multipart). Skipped when the file has not changed.
    public static function setProfilePhoto(string $path, bool $force = false): array
    {
        if (!is_file($path)) {
            return ['ok' => false, 'error' => 'No image at ' . $path];
        }
        $hash = md5_file($path);
        if (!$force && Db::kvGet('tg_avatar_md5') === $hash) {
            return ['ok' => true, 'skipped' => true];
        }
        $ch = curl_init(self::base() . '/bot' . env('TELEGRAM_BOT_TOKEN') . '/setMyProfilePhoto');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => [
                'photo' => json_enc(['type' => 'static', 'photo' => 'attach://avatar']),
                'avatar' => new \CURLFile($path, 'image/png', 'avatar.png'),
            ],
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        $j = json_decode((string) $body, true);
        $ok = is_array($j) && !empty($j['ok']);
        if ($ok) {
            Db::kvSet('tg_avatar_md5', $hash);
        }
        return ['ok' => $ok, 'error' => $ok ? null : (is_array($j) && isset($j['description']) ? $j['description'] : $err)];
    }

    // Commands, descriptions, the menu button and the profile photo, set once at startup.
    public static function setup(): array
    {
        $me = self::api('getMe', []);
        if ($me['ok'] && !empty($me['result']['username'])) {
            Db::kvSet('tg_username', $me['result']['username']);
        }
        $photo = self::setProfilePhoto(PH_ROOT . '/public/assets/img/tg-avatar.png');
        if (!$photo['ok']) {
            error_log('telegram profile photo: ' . $photo['error']);
        }
        $cmds = [
            ['command' => 'start', 'description' => 'Open the menu'],
            ['command' => 'check', 'description' => 'Is this token safe?'],
            ['command' => 'guard', 'description' => 'Check a buy before you make it'],
            ['command' => 'xray', 'description' => 'Scan a wallet'],
            ['command' => 'account', 'description' => 'Practice account with pretend money'],
            ['command' => 'watch', 'description' => 'Get an alert in this chat'],
            ['command' => 'list', 'description' => 'Your alerts'],
            ['command' => 'words', 'description' => 'Crypto words explained'],
            ['command' => 'why', 'description' => 'Why a token\'s price moved'],
            ['command' => 'vs', 'description' => 'Compare two or three tokens'],
            ['command' => 'ask', 'description' => 'Ask a question in your own words'],
            ['command' => 'pulse', 'description' => 'Prices right now'],
            ['command' => 'brief', 'description' => 'Today\'s market summary'],
            ['command' => 'news', 'description' => 'Headlines that move prices'],
            ['command' => 'narratives', 'description' => 'Themes getting popular'],
            ['command' => 'scout', 'description' => 'Brand-new tokens, checked'],
            ['command' => 'smart', 'description' => 'What successful wallets buy'],
            ['command' => 'peg', 'description' => 'Are stablecoins still worth $1?'],
            ['command' => 'dossier', 'description' => 'Every check I ran on a token'],
            ['command' => 'postmortem', 'description' => 'What happened to a token that crashed'],
            ['command' => 'backtest', 'description' => 'Test the robot\'s rules on a token'],
            ['command' => 'verdict', 'description' => 'The verdict saved on Solana'],
            ['command' => 'exit', 'description' => 'Sell a token from your wallet'],
            ['command' => 'orders', 'description' => 'Your open limit and DCA orders'],
            ['command' => 'trader', 'description' => 'The rule robot\'s practice trades'],
            ['command' => 'aitrader', 'description' => 'The AI robot\'s practice trades'],
            ['command' => 'track', 'description' => 'How my past calls turned out'],
            ['command' => 'log', 'description' => 'What I did on my own'],
            ['command' => 'recent', 'description' => 'Latest reports'],
            ['command' => 'verify', 'description' => 'Check a report was not changed'],
            ['command' => 'eval', 'description' => 'Honesty test: can I be tricked?'],
            ['command' => 'agents', 'description' => 'For developers and other AI agents'],
            ['command' => 'skills', 'description' => 'All agents'],
            ['command' => 'guide', 'description' => 'How every feature works, A to Z'],
            ['command' => 'help', 'description' => 'Everything I can do'],
        ];
        foreach (Skills\Registry::all() as $rm) {
            if (empty($rm['hidden'])) {
                $cmds[] = ['command' => $rm['cmd'], 'description' => mb_substr(self::rgName($rm), 0, 60)];
            }
        }
        $a = self::api('setMyCommands', ['commands' => $cmds]);
        // Groups see only the guard's commands.
        self::api('setMyCommands', ['scope' => ['type' => 'all_group_chats'], 'commands' => [
            ['command' => 'check', 'description' => 'Is this token safe? /check BONK'],
            ['command' => 'guard', 'description' => 'Automatic checks on or off (admins)'],
            ['command' => 'help', 'description' => 'What I do in this group'],
        ]]);
        self::api('setMyShortDescription', ['short_description' => 'Solana research with a receipt for every number. Send a token name and get a plain answer.']);
        self::api('setMyDescription', ['description' => "Proofhound is a Solana research agent with a receipt for every number. Send a token name like BONK and get a safety score, the warning signs in plain words, and the source of every number (CoinGecko and Solana).\n\nIt can also check a buy, scan a wallet, send price alerts and let you practise with pretend money.\n\nTap Start, or send a token name like BONK. Research, not financial advice."]);
        self::api('setChatMenuButton', ['menu_button' => ['type' => 'commands']]);
        return $a;
    }

    // Long polling for local use: php bin/proofhound.php telegram
    public static function pollOnce(int $timeout = 25): int
    {
        $offset = (int) Db::kvGet('tg_offset', 0);
        $r = self::api('getUpdates', ['offset' => $offset, 'timeout' => $timeout, 'allowed_updates' => ['message', 'callback_query', 'my_chat_member']], $timeout + 10);
        if (!$r['ok'] || !is_array($r['result'])) {
            return 0;
        }
        foreach ($r['result'] as $u) {
            Db::kvSet('tg_offset', (int) $u['update_id'] + 1);
            try {
                self::handleUpdate($u);
            } catch (\Throwable $e) {
                error_log('telegram: ' . $e->getMessage() . ' ' . $e->getFile() . ':' . $e->getLine());
            }
        }
        return count($r['result']);
    }

    public static function setWebhook(string $url): array
    {
        self::setup();
        return self::api('setWebhook', ['url' => rtrim($url, '/') . '/api/telegram', 'secret_token' => self::secret(), 'allowed_updates' => ['message', 'callback_query', 'my_chat_member']]);
    }
    // ---------- Registry skills and the demo account ----------

    // Whether a registry skill can run with no argument for this chat.
    private static function runsBare(array $rg, string $client): bool
    {
        return $rg['needs'] === 'none' || (!empty($rg['optional']) && $rg['needs'] !== 'token') || ($rg['needs'] === 'wallet' && Demo::has($client));
    }

    private static function registryPrompt($chat, array $rg): array
    {
        self::setState($chat, 'rk', $rg['kind']);
        $ask = ['token' => 'a token name or address', 'coin' => 'a coin name or address', 'wallet' => 'a Solana wallet address', 'query' => 'what you want to look at'];
        $picks = ['token' => ['BONK', 'JUP', 'WIF'], 'coin' => ['JUP', 'BONK', 'SOL'], 'wallet' => [], 'query' => $rg['example'] !== '' ? [$rg['example']] : []];
        $rows = [];
        foreach (isset($picks[$rg['needs']]) ? $picks[$rg['needs']] : [] as $x) {
            $cb = 'rk:' . $rg['kind'] . ':' . $x;
            if (strlen($cb) <= 64) {
                $rows[0][] = ['Run ' . $x, $cb];
            }
        }
        $rows[] = [["How it works", 'gu:' . $rg['kind']], ["Cancel", 'cx'], ["All agents", 'sk']];
        return ['<b>' . self::h(self::rgName($rg)) . "</b>\n" . self::h(self::rgBlurb($rg)) . "\n\nSend " . $ask[$rg['needs']] . ($rg['example'] !== '' ? ', for example <code>' . self::h($rg['example']) . '</code>' : '') . '.', $rows];
    }

    private static function skillsScreen(string $client): array
    {
        $rows = [];
        $i = 0;
        foreach (Skills\Registry::all() as $k => $m) {
            if (!empty($m['hidden'])) {
                continue;
            }
            $rows[(int) floor($i++ / 2)][] = [self::rgName($m), (self::runsBare($m, $client) ? 'rk:' : 'rp:') . $k];
        }
        $rows[] = [["How it works", 'gl'], ["Practice account", 'ac']];
        $rows[] = [self::MENU];
        return ["<b>All agents</b>\nHelpers that each answer one question. Tap one to run it; some ask for a token first. Every number comes with its source (CoinGecko, Solana or Jupiter). Some also run on their own and post here when something changes.", $rows];
    }

    private static function accountScreen(string $client): array
    {
        if (!Demo::has($client)) {
            return ["<b>Practice account</b>\nTrade with pretend money. Prices and safety checks are real, the money is not, so you cannot lose anything. Nothing is signed or sent.\n\nYou start with <b>" . self::h(rtrim(rtrim(number_format((float) env('DEMO_START_SOL', Demo::START_SOL), 2, '.', ','), '0'), '.')) . ' SOL</b> and <b>' . self::h(number_format((float) env('DEMO_START_USDC', Demo::START_USDC))) . ' USDC</b> (a stablecoin worth $1).', [[["Start my practice account", 'aco']], [self::MENU]]];
        }
        $p = Demo::portfolio($client);
        $sgn = function ($v) {
            return abs($v) < 0.005 ? '$0.00' : ($v > 0 ? '+' : "\u{2212}") . Format::usd(abs($v));
        };
        $L = ["<b>Practice account</b>  <i>pretend money, real prices</i>", ''];
        $L[] = "Worth <b>" . self::h(Format::usd($p['total'])) . '</b>' . ($p['total_sol'] ? ' (' . self::h(rtrim(rtrim(number_format($p['total_sol'], 3, '.', ','), '0'), '.')) . ' SOL)' : '') . ', profit or loss ' . self::h($sgn($p['pnl']));
        $L[] = '';
        foreach (array_slice($p['items'], 0, 8) as $it) {
            $L[] = '<b>' . self::h($it['symbol']) . '</b> ' . self::h(Format::amount($it['amount'])) . ' = ' . self::h(Format::usd($it['value'])) . ($it['chg24'] !== null ? ', ' . self::h(Format::pct($it['chg24'])) . ' in 24h' : '') . ($it['pnl'] !== null && abs($it['pnl']) >= 0.005 && !in_array($it['symbol'], ['SOL', 'USDC'], true) ? ', profit or loss ' . self::h($sgn($it['pnl'])) : '');
        }
        $M = Demo::mandate($client);
        $L[] = '';
        $L[] = "Robot trading: " . (!empty($M['on']) ? '<b>on</b>. Up to ' . self::h((string) $M['max_trade_sol']) . ' SOL per buy, at most ' . (int) $M['max_positions'] . ' tokens, ' . ($M['risk'] === 'Low' ? 'only Low' : 'Low or Moderate') . ' risk, and it sells at ' . self::h((string) $M['stop_loss']) . '% down or ' . self::h((string) $M['take_profit']) . '% up.' : 'off. Turn it on and a robot buys and sells in this account for you, within the limits shown here.');
        $L[] = '<i>This bot account is separate from the one on the website.</i>';
        return [implode("\n", $L), [
            [["Add 5 SOL", 'acf:SOL'], ["Add 500 USDC", 'acf:USDC']],
            [["Buy or sell", 'acs'], ["How am I doing?", 'rk:coach']],
            [[!empty($M['on']) ? "Stop the robot" : "Let a robot trade", 'apt'], ["Robot: trade now", 'apr']],
            [["Refresh", 'ac'], self::MENU],
        ]];
    }

    // "1 SOL to BONK", "200 USDC to JUP", "all BONK to SOL": a guarded dry-run swap in the chat's demo account.
    private static function accountSwap($chat, $msgId, string $client, string $text): void
    {
        if (!preg_match('/^\s*(all|max|[\d.,]+)\s*(\S+)\s+(?:to|for|into|->)\s+(\S+)\s*$/i', $text, $m)) {
            self::setState($chat, 'acs');
            self::edit($chat, $msgId, ["Send it like <code>1 SOL to BONK</code> or <code>all BONK to SOL</code>.", [[["Cancel", 'ac']]]]);
            return;
        }
        if (!Db::allowKey('tg-run:' . $chat, 15, 600)) {
            self::edit($chat, $msgId, ["<b>Slow down a little</b>\nUp to 15 checks per 10 minutes per chat.", [[["Practice account", 'ac']]]]);
            return;
        }
        if (!Demo::has($client)) {
            Demo::open($client);
        }
        $amount = (float) str_replace(',', '', $m[1]);
        if (in_array(strtolower($m[1]), ['all', 'max'], true)) {
            $a = Skills\Swap::asset(new Ctx(null), $m[2]);
            $amount = $a ? Demo::amountOf($client, $a['mint']) : 0;
        }
        try {
            $res = Agent::run('swap ' . $text, null, ['kind' => 'swap', 'client' => $client, 'mode' => 'demo', 'in' => $m[2], 'out' => $m[3], 'amount' => $amount, 'actor' => 'you', 'source' => 'telegram', 'no_llm' => true, 'no_anchor' => true]);
        } catch (\Throwable $e) {
            error_log('telegram swap: ' . $e->getMessage());
            $res = ['ok' => false, 'error' => 'Something went wrong with that trade on my side. It was logged.'];
        }
        if (!$res['ok']) {
            self::edit($chat, $msgId, ["<b>No trade</b>\n" . self::h($res['error']), [[["Try again", 'acs'], ["Practice account", 'ac']]]]);
            return;
        }
        self::edit($chat, $msgId, self::reportScreen($res['report']));
    }
    // ---------- The menu and the guides ----------

    // Says who the two traders are, how they are doing, what the market allows, and where the visitor stands.
    private static function menuText(string $client): string
    {
        $pct = function ($st) {
            if ($st['equity'] === null || !$st['bankroll']) {
                return '';
            }
            $r = ($st['equity'] / $st['bankroll'] - 1) * 100;
            return ' (' . Format::pct($r) . ')';
        };
        $sol = function ($v) {
            return rtrim(rtrim(number_format((float) $v, 3, '.', ','), '0'), '.') . ' SOL';
        };
        $open = function ($n) {
            return $n . ' open trade' . ($n === 1 ? '' : 's');
        };
        $tr = Trader::stats('rules');
        $L = ["<b>Proofhound</b>", '<i>Solana research agents with a receipt for every number.</i>', ''];
        $L[] = 'Send me a token name like <code>BONK</code>, or paste its address. In a few seconds you get a safety score from low to critical risk, the warning signs in plain words, and the source of every number (CoinGecko and Solana).';
        $L[] = '';
        $L[] = "<b>Two practice robots</b> trade with pretend money at real prices. Each started with " . self::h($sol($tr['bankroll'] ?: 10)) . ':';
        $L[] = "<b>Rule robot</b>: " . ($tr['equity'] !== null ? self::h($sol($tr['equity']) . $pct($tr)) : 'trading a real wallet') . ', ' . $open(count($tr['open'])) . '. It buys only when every safety check and buy rule passes.';
        if (Llm::available()) {
            $ai = Trader::stats('ai');
            $L[] = "<b>AI robot</b>: " . self::h(($ai['equity'] !== null ? $sol($ai['equity']) : $sol($ai['bankroll'] ?: 10)) . $pct($ai)) . ', ' . $open(count($ai['open'])) . '. An AI suggests trades, and the safety checks decide.';
        }
        $rg = json_decode((string) Db::kvGet('regime_state', ''), true);
        if (is_array($rg) && isset($rg['state']) && (int) $rg['at'] > time() - 3 * 3600) {
                        $mood = ['risk-on' => 'confident', 'neutral' => 'mixed', 'risk-off' => 'nervous'];
            $L[] = 'Market mood: <b>' . self::h(isset($mood[$rg['state']]) ? $mood[$rg['state']] : $rg['state']) . '</b> (' . self::h($rg['state']) . ')' . ($rg['state'] === 'risk-off' ? '. The robots are not buying until it improves.' : '.');
        }
        $L[] = '';
        if (Demo::has($client)) {
            $p = Demo::portfolio($client);
            $L[] = "<b>Your practice account</b>: worth " . self::h(Format::usd($p['total'])) . ', profit or loss ' . self::h(abs($p['pnl']) < 0.005 ? '$0.00' : ($p['pnl'] > 0 ? '+' : "\u{2212}") . Format::usd(abs($p['pnl']))) . '.';
        } else {
            $L[] = "<b>Your practice account</b>: not started. Tap Practice account to try trading with pretend money.";
        }
        $L[] = '';
        $L[] = "New to crypto? Tap Words explained. Research, not financial advice.";
        return implode("\n", $L);
    }

    private static function findGuide(string $q)
    {
        $q = strtolower(trim(str_replace('/', '', $q)));
        foreach (Catalog::all() as $e) {
            if ($q === $e['slug'] || $q === strtolower((string) $e['cmd']) || $q === strtolower($e['label'])) {
                return $e;
            }
        }
        foreach (Catalog::all() as $e) {
            if (strpos(strtolower($e['label']), $q) !== false) {
                return $e;
            }
        }
        return null;
    }

    private static function guidesScreen(): array
    {
        $rows = [];
        $i = 0;
        foreach (Catalog::all() as $e) {
            $rows[(int) floor($i++ / 2)][] = [mb_strimwidth($e['label'], 0, 24, '...'), 'gu:' . $e['slug']];
        }
        $rows[] = [["Words explained", 'gx'], ["All agents", 'sk'], self::MENU];
        return ["<b>How it works, A to Z</b>\nEvery feature explained: what it does, how to use it, and how to read the answer. Tap one, or send <code>/guide whales</code>.", $rows];
    }

    // The words the reports use, explained for people new to crypto.
    private static function wordsScreen($runId = null): array
    {
        // The same explanations as the website's /words and its tap-to-explain words (src/Glossary.php).
        $w = Glossary::forBot();
        $L = ["<b>Words explained</b>", ''];
        foreach ($w as $x) {
            $L[] = '<b>' . self::h($x[0]) . '</b>: ' . self::h($x[1]);
        }
        $L[] = '';
        $L[] = '<i>Research, not financial advice. Never put in money you cannot afford to lose.</i>';
        $rows = [];
        if ($runId && Store::report((string) $runId)) {
            $rows[] = [["Back to the token", 'r:' . $runId]];
        }
        $rows[] = [["How it works", 'gl'], self::MENU];
        return [implode("\n", $L), $rows];
    }

    // The button that runs or opens a catalog entry in the bot.
    private static function guideRun(array $e, string $client)
    {
        if ($e['registry']) {
            $rg = Skills\Registry::get($e['kind']);
            return $rg ? ['Run it', (self::runsBare($rg, $client) ? 'rk:' : 'rp:') . $e['kind']] : null;
        }
        $map = ['due-diligence' => 'ck', 'launch-forensics' => 'ck', 'why-it-moved' => 'wy', 'compare' => 'cpk', 'backtest' => 'btp', 'post-mortem' => 'pmp', 'pool-scout' => 'sc', 'market-brief' => 'br', 'narrative-radar' => 'nr', 'peg-check' => 'pg', 'news' => 'nw', 'trading-agent' => 'tr', 'ai-trader' => 'ta', 'smart-money' => 'sm', 'watchlist' => 'wl', 'treasury-watch' => 'wl', 'demo-account' => 'ac', 'autopilot' => 'ac', 'swap-guard' => 'gd', 'track-record' => 'tk', 'benchmark' => 'ev', 'agent-log' => 'al', 'mcp' => 'ai', 'dossier' => 'dsp', 'attestations' => 'avp', 'receipts' => 'vr', 'orders' => 'od', 'exit' => 'xp', 'wallet-xray' => 'xr', 'operator-agent' => 'as', 'market-pulse' => 'pu', 'telegram' => 'h'];
        return isset($map[$e['slug']]) ? ['Open it', $map[$e['slug']]] : null;
    }

    private static function guideScreen(array $e, string $client): array
    {
        $every = function ($n) {
            $n = (int) $n;
            return $n >= 1440 ? 'once a day' : ($n >= 60 ? 'every ' . ($n % 60 === 0 ? ($n / 60 === 1 ? 'hour' : ($n / 60) . ' hours') : $n . ' minutes') : 'every ' . $n . ' minutes');
        };
        $L = ['<b>' . self::h($e['label']) . '</b>  <i>' . self::h($e['cat']) . '</i>', self::h($e['does']), '', '<b>How to use it</b>'];
        foreach ($e['use'] as $x) {
            $L[] = "- " . self::h($x);
        }
        $L[] = '';
        $L[] = '<b>How to read the result</b>';
        foreach ($e['read'] as $x) {
            $L[] = "- " . self::h($x);
        }
        if (!empty($e['note'])) {
            $L[] = self::h($e['note']);
        }
        $where = [];
        if ($e['cmd']) {
            $where[] = 'Bot <code>/' . self::h($e['cmd']) . '</code>';
        }
        if ($e['mcp']) {
            $where[] = 'MCP <code>' . self::h($e['mcp']) . '</code>';
        }
        if (!empty($e['every'])) {
            $where[] = 'runs on its own ' . $every($e['every']);
        }
        if ($where) {
            $L[] = '';
            $L[] = implode(', ', $where);
        }
        $rows = [];
        $run = self::guideRun($e, $client);
        $rows[] = $run ? [$run, ["Full guide", 'url' => Agent::publicUrl('/skills/' . $e['slug'])]] : [["Full guide", 'url' => Agent::publicUrl('/skills/' . $e['slug'])]];
        $rows[] = [["All guides", 'gl'], self::MENU];
        return [implode("\n", $L), $rows];
    }
    // ---------- The token card: everything at a glance, every value from the report's evidence ----------

    // $0.0₄1048 for tiny prices, $1.26 for normal ones.
    private static function px($v, string $unit = '$'): string
    {
        if ($v === null) {
            return 'n/a';
        }
        $v = (float) $v;
        $pre = $unit === '$' ? '$' : '';
        $post = $unit === '$' ? '' : ' ' . $unit;
        if ($v > 0 && $v < 0.001) {
            $s = rtrim(number_format($v, 20, '.', ''), '0');
            $dec = substr($s, strpos($s, '.') + 1);
            $zeros = strlen($dec) - strlen(ltrim($dec, '0'));
            $sub = strtr((string) $zeros, ['0' => "\u{2080}", '1' => "\u{2081}", '2' => "\u{2082}", '3' => "\u{2083}", '4' => "\u{2084}", '5' => "\u{2085}", '6' => "\u{2086}", '7' => "\u{2087}", '8' => "\u{2088}", '9' => "\u{2089}"]);
            return $pre . '0.0' . $sub . substr(ltrim($dec, '0'), 0, 4) . $post;
        }
        $n = $v >= 1000 ? number_format($v, 0, '.', ',') : rtrim(rtrim(number_format($v, $v >= 1 ? 4 : 6, '.', ','), '0'), '.');
        return $pre . $n . $post;
    }

    private static function age($hours): string
    {
        if ($hours === null) {
            return 'n/a';
        }
        $m = (int) round((float) $hours * 60);
        return $m < 60 ? $m . 'm' : ($m < 1440 ? floor($m / 60) . 'h' : ($m < 43200 ? floor($m / 1440) . 'd' : ($m < 1051200 ? floor($m / 43200) . 'mo' : floor($m / 525600) . 'y')));
    }

    private static function tokenCard(array $rep): array
    {
        $d = $rep['data'];
        $S = $rep['subject'];
        $mint = $S['mint'];
        $by = [];
        foreach ($rep['evidence'] as $e) {
            $by[$e['label']] = $e;
        }
        $v = function ($label) use ($by) {
            return isset($by[$label]) ? num($by[$label]['value']) : null;
        };
        $dsp = function ($label, $fallback = 'n/a') use ($by) {
            return isset($by[$label]) ? $by[$label]['display'] : $fallback;
        };
        $pf = function ($label) use ($by) {
            foreach ($by as $k => $e) {
                if (strpos($k, $label) === 0) {
                    return $e;
                }
            }
            return null;
        };
        $h = function ($s) {
            return self::h($s);
        };
        $ok = function ($good) {
            return $good === null ? 'Unknown:' : ($good ? 'OK:' : 'Warning:');
        };
        $sym = strtoupper((string) $S['symbol']);
        $L = [];

        // Header: name, route, age, trending, watchers.
        $lp = isset($d['launchpad']) ? $d['launchpad'] : null;
        $dexes = isset($d['dexes']) ? $d['dexes'] : [];
        $pad = in_array('pump-fun', $dexes, true) || substr($mint, -4) === 'pump' ? 'Pump.fun' : (substr($mint, -4) === 'bonk' ? 'Bonk.fun' : ($lp ? 'Launchpad' : null));
        $route = $pad ? $pad . ($lp && $lp['completed'] ? ' to ' . Skills\Token::dexName(isset($lp['dex']) ? (string) $lp['dex'] : (isset($d['top_pool']['dex']) ? (string) $d['top_pool']['dex'] : '')) : ($lp ? ' ' . (int) $lp['progress'] . '% to graduation' : '')) : (isset($d['top_pool']['dex']) ? Skills\Token::dexName((string) $d['top_pool']['dex']) : 'Solana');
        $trend = $v('Rank in CoinGecko trending pools (Solana, 1h)');
        $L[] = "<b>" . $h(mb_strimwidth((string) $S['name'], 0, 40, '...')) . '</b> (<b>$' . $h($sym) . '</b>)' . ($trend ? "  #" . (int) $trend . ' trending' : '');
        $hdr = [$h($route), self::age($v('Age of the oldest active pool')) . ' old'];
        if ($v('CoinGecko users watching it')) {
            $hdr[] = $h(Format::count($v('CoinGecko users watching it'))) . ' watching';
        }
        if ($v('Market cap rank')) {
            $hdr[] = 'CoinGecko #' . (int) $v('Market cap rank');
        }
        $L[] = '- ' . implode(' | ', $hdr);
        $L[] = '<code>' . $h($mint) . '</code>';
        $L[] = '';

        // The answer first, in plain words.
        $risk = !empty($rep['risk']['level']) ? $rep['risk'] : null;
        $bad = [];
        foreach ($rep['checks'] as $ck) {
            if ($ck['status'] === 'fail') {
                $bad[] = $ck['label'];
            }
        }
        if ($risk) {
            $say = ['Low' => 'no serious warning signs found', 'Moderate' => 'some warning signs', 'High' => 'serious warning signs', 'Critical' => 'very serious warning signs'];
            $L[] = '<b>' . $h($risk['level']) . ' risk</b>: ' . $say[$risk['level']] . '. Score ' . (int) $risk['score'] . ' of 100, higher is riskier.';
            $L[] = $bad ? count($bad) . ' check' . (count($bad) === 1 ? '' : 's') . ' failed: ' . $h(implode(', ', array_slice($bad, 0, 4))) . (count($bad) > 4 ? ', and more' : '') : "No check failed.";
            $L[] = '';
        }

        // Price and trading.
        $chg = function ($x) {
            return $x === null ? 'n/a' : Format::pct($x);
        };
        $ch24 = $v('24h price change') !== null ? $v('24h price change') : $v('24h price change (deepest pool)');
        $st = [];
        $st[] = ['Price', '<b>' . $h(self::px($v('Price'))) . '</b> (' . $h($chg($ch24)) . ' in 24h)'];
        if ($v('Price in SOL') !== null) {
            $st[] = ['In SOL', $h(self::px($v('Price in SOL'), 'SOL'))];
        }
        $mc = $v('Market cap (onchain)') !== null ? $v('Market cap (onchain)') : $v('Market cap (all venues)');
        $fdv = $v('Fully diluted value');
        $st[] = $mc !== null ? ['Market cap', '<b>' . $h(Format::usd($mc, true)) . '</b>' . ($fdv !== null && abs($fdv - $mc) > 1 ? ' | all tokens ' . $h(Format::usd($fdv, true)) . ' (FDV)' : '')] : ['All tokens', '<b>' . $h($fdv !== null ? Format::usd($fdv, true) : 'n/a') . '</b>' . ($fdv !== null ? ' (FDV)' : '')];
        $st[] = ['Traded', $h($dsp('24h DEX volume')) . ' in 24h' . ($v('1h volume in the deepest pool') !== null ? ' | ' . $h($dsp('1h volume in the deepest pool')) . ' last hour' : '')];
        $st[] = ['Liquidity', $h($dsp('DEX liquidity across all pools')) . ($v('SOL side of the deepest pool, about half its liquidity') !== null ? ' | ' . $h(rtrim(rtrim(number_format($v('SOL side of the deepest pool, about half its liquidity'), 2, '.', ','), '0'), '.')) . ' SOL in the main pool' : '')];
        $st[] = ['Supply', $h($dsp('Total supply')) . ' tokens'];
        $moves = [];
        foreach (['5m' => '5m price change (deepest pool)', '1h' => '1h price change (deepest pool)', '6h' => '6h price change (deepest pool)'] as $k => $lab) {
            if ($v($lab) !== null) {
                $moves[] = $k . ' ' . $h(Format::pct($v($lab)));
            }
        }
        if ($moves) {
            $st[] = ['Moves', implode('  ', $moves)];
        }
        if ($v('1h buys in the deepest pool') !== null) {
            $st[] = ['Last hour', $h(Format::count($v('1h buys in the deepest pool'))) . ' buys, ' . $h(Format::count($v('1h sells in the deepest pool'))) . ' sells' . ($v('24h unique buyers (deepest pool)') !== null ? ' | ' . $h(Format::count($v('24h unique buyers (deepest pool)'))) . ' buyers in 24h' : '')];
        }
        if ($v('All-time high') !== null) {
            $st[] = ['Highest ever', $h(self::px($v('All-time high'))) . ($dsp('Date of the all-time high', '') !== '' ? ' on ' . $h($dsp('Date of the all-time high')) : '') . ', now ' . $h($chg($v('Distance from the all-time high'))) . ' from it'];
        } elseif ($v('Highest price in the daily candles') !== null) {
            $st[] = ['Recent high', $h(self::px($v('Highest price in the daily candles'))) . ($dsp('Day of that high', '') !== '' ? ' on ' . $h($dsp('Day of that high')) : '') . ', now ' . $h($chg($v('Distance from that high'))) . ' from it'];
        }
        $L[] = "<b>Price and trading</b>";
        foreach ($st as $i => $row) {
            $L[] = ($i === count($st) - 1 ? '- ' : '- ') . $row[0] . '  ' . $row[1];
        }
        $L[] = '';

        // Safety, each line a plain sentence.
        $L[] = "<b>Safety checks</b>";
        $mintOff = isset($by['Mint authority (onchain)']) ? $by['Mint authority (onchain)']['value'] === 'none' : (isset($by['Mint authority (CoinGecko)']) ? $by['Mint authority (CoinGecko)']['value'] === 'no' : null);
        $frzOff = isset($by['Freeze authority (onchain)']) ? $by['Freeze authority (onchain)']['value'] === 'none' : (isset($by['Freeze authority (CoinGecko)']) ? $by['Freeze authority (CoinGecko)']['value'] === 'no' : null);
        $hp = isset($by['Honeypot flag']) ? $by['Honeypot flag']['value'] !== 'yes' : null;
        $three = function ($good, $yes, $no, $unknown) {
            return $good === null ? 'Unknown: ' . $unknown : ($good ? 'OK: ' . $yes : 'Warning: ' . $no);
        };
        $sec = [];
        $sec[] = $three($mintOff, 'Nobody can create more tokens', 'The creator can still create more tokens', 'Could not read who can create more tokens');
        $sec[] = $three($frzOff, 'Nobody can freeze your tokens', 'The creator can freeze tokens in your wallet', 'Could not read whether tokens can be frozen');
        $sec[] = $three($hp, 'Not a honeypot: selling works', 'Flagged as a honeypot: you may not be able to sell', 'No honeypot data');
        $rt = $pf('Round-trip cost');
        $sec[] = $rt ? $ok((float) $rt['value'] < 10) . ' Buying and selling right away costs ' . $h($rt['display']) : "No way found to sell it right now";
        $ck = [];
        foreach ((array) $rep['checks'] as $c) {
            $ck[$c['key']] = $c['status'];
        }
        if (isset($ck['sell_sim']) && in_array($ck['sell_sim'], ['pass', 'fail'], true)) {
            $sec[] = $ck['sell_sim'] === 'pass' ? "A real holder's sale works (simulated on Solana, nothing sent)" : "A real holder's sale was stopped by the token itself";
        }
        $lk = $pf('Share of the main pool locked or burned');
        if (isset($ck['lp_lock'])) {
            if (!empty($d['launchpad']) && empty($d['launchpad']['completed'])) {
                $sec[] = "Still on its launchpad curve: nobody can pull the money out";
            } elseif ($lk && (float) $lk['value'] >= 90) {
                $sec[] = $h($lk['display']) . " of the pool's money is locked or burned";
            } elseif ($lk && in_array($ck['lp_lock'], ['warn', 'fail'], true)) {
                $sec[] = 'Warning: only ' . $h($lk['display']) . " of the pool's money is locked: it can be pulled out";
            }
        }
        $hc = $v('Holder count');
        $sec[] = "Top 10 wallets own " . $h($dsp('Supply held by the top 10 holders')) . ' | ' . $h($hc === null ? 'n/a' : ($hc >= 100000 ? rtrim(rtrim(number_format($hc / 1e6, 2, '.', ''), '0'), '.') . 'M' : Format::count($hc))) . ' holders';
        if (!empty($d['holders'])) {
            // Every number opens a scan of that holder's wallet.
            $th = [];
            foreach (array_slice($d['holders'], 0, 10) as $i => $x) {
                $t = $x['pct'] !== null ? rtrim(rtrim(number_format((float) $x['pct'], 2, '.', ''), '0'), '.') . '%' : '?';
                $th[] = !empty($x['address']) ? '<a href="' . self::h(self::link('h_' . $rep['id'] . '_' . $i)) . '">' . $h($t) . '</a>' : $h($t);
            }
            $sec[] = "Biggest holders, tap to scan: " . implode(' ', $th);
        }
        $devPct = $v('Deployer holding now') !== null ? $v('Deployer holding now') : $v('Developer wallet holding');
        $devSol = $v('Deployer SOL balance') !== null ? $v('Deployer SOL balance') : $v('Developer wallet SOL balance');
        if ($devPct !== null || $devSol !== null) {
            $sec[] = "Creator wallet " . ($devPct !== null ? 'holds ' . $h(Format::pct($devPct, false)) : 'holding n/a') . ($devSol !== null ? ' | ' . $h(rtrim(rtrim(number_format($devSol, $devSol >= 1 ? 2 : 4, '.', ','), '0'), '.')) . ' SOL' : '') . ($v('Other tokens in the deployer wallet') !== null ? ' | made ' . (int) $v('Other tokens in the deployer wallet') . ' other token' . ((int) $v('Other tokens in the deployer wallet') === 1 ? '' : 's') . ((int) $v("Deployer's other tokens with under \$1K liquidity") > 0 ? ', ' . (int) $v("Deployer's other tokens with under \$1K liquidity") . ' with under $1K left in their pools' : '') : '');
        }
        $bp = $pf('Supply bought in the first ');
        $bw = $pf('Wallets that bought in the first ');
        if ($bp) {
            $sec[] = "Bought right at launch: " . $h($bp['display']) . ' of the supply' . ($bw ? ' by ' . $h($bw['display']) . ' wallets' : '');
        }
        if ($v('Other Solana tokens using this ticker')) {
            $nc = (int) $v('Other Solana tokens using this ticker');
            $sec[] = $nc . ' other token' . ($nc === 1 ? ' uses' : 's use') . ' the same ticker (copycats)';
        }
        if ($v('GeckoTerminal trust score') !== null) {
            $sec[] = "GeckoTerminal trust score " . (int) round($v('GeckoTerminal trust score')) . '/100' . (!empty($d['gt_verified']) ? " verified" : '');
        }
        foreach ($sec as $i => $row) {
            $L[] = ($i === count($sec) - 1 ? '- ' : '- ') . $row;
        }
        $L[] = '';

        // First buyers.
        $fb = isset($d['launch']['first_buyers']) ? $d['launch']['first_buyers'] : null;
        if ($fb && !empty($fb['grid'])) {
            $c = $fb['counts'];
            $L[] = "<b>The first " . count($fb['grid']) . ' buyers</b>';
            $L[] = "- Bought " . $h($dsp('Supply the first buyers bought')) . ' of the supply, hold ' . $h($dsp('Supply the first buyers hold now')) . ' now';
            $L[] = "- " . (int) $fb['snipers'] . ' sniper' . ((int) $fb['snipers'] === 1 ? '' : 's') . ' (bought the moment it launched)';
            $L[] = '- H holding ' . (int) $c['hold'] . ', M bought more ' . (int) $c['add'] . ', S sold some ' . (int) $c['part'] . ', X sold all ' . (int) $c['out'];
            $icon = ['hold' => 'H', 'add' => 'M', 'part' => 'S', 'out' => 'X'];
            // Every letter opens that buyer: who it is, what it bought, what it holds now.
            $cells = [];
            foreach ($fb['grid'] as $i => $x) {
                $cells[] = !empty($fb['list']) ? '<a href="' . self::h(self::link('b_' . $rep['id'] . '_' . $i)) . '">' . $icon[$x] . '</a>' : $icon[$x];
            }
            foreach (array_chunk($cells, 10) as $chunk) {
                $L[] = implode(' ', $chunk);
            }
            if (!empty($fb['list'])) {
                $L[] = '<i>Tap a letter to see that buyer.</i>';
            }
            $L[] = '';
        } elseif (!empty($d['launch_skip'])) {
            $L[] = "<i>First buyers: " . $h(mb_strimwidth((string) $d['launch_skip'], 0, 90, '...')) . '</i>';
            $L[] = '';
        }

        // Socials and links.
        $so = isset($d['socials']) ? $d['socials'] : [];
        $tw = !empty($so['twitter']) ? 'https://x.com/' . ltrim((string) $so['twitter'], '@') : null;
        $tg = !empty($so['telegram']) ? 'https://t.me/' . ltrim((string) $so['telegram'], '@') : null;
        $web = !empty($so['website']) ? (string) $so['website'] : null;
        $lnk = function ($url, $text, $have) {
            return $have ? '<a href="' . self::h($url) . '">' . $text . '</a>' : $text . ' (none)';
        };
        $L[] = $lnk($tw, 'X', (bool) $tw) . '  ' . $lnk($tg, 'Telegram', (bool) $tg) . '  ' . $lnk($web, 'Website', (bool) $web);
        $pool = isset($d['top_pool']['address']) ? $d['top_pool']['address'] : null;
        $links = [];
        if ($pool) {
            $links[] = '<a href="https://www.geckoterminal.com/solana/pools/' . self::h($pool) . '">GeckoTerminal</a>';
        }
        if (!empty($S['coin_id'])) {
            $links[] = '<a href="https://www.coingecko.com/en/coins/' . self::h($S['coin_id']) . '">CoinGecko</a>';
        }
        $links[] = '<a href="https://dexscreener.com/solana/' . self::h($mint) . '">DexScreener</a>';
        $links[] = '<a href="https://birdeye.so/token/' . self::h($mint) . '?chain=solana">Birdeye</a>';
        $links[] = '<a href="https://solscan.io/token/' . self::h($mint) . '">Solscan</a>';
        $links[] = '<a href="https://app.bubblemaps.io/sol/token/' . self::h($mint) . '">Bubblemaps</a>';
        $links[] = '<a href="https://x.com/search?q=' . self::h($mint) . '">Search on X</a>';
        $L[] = implode(' | ', $links);

        // Where the numbers came from.
        $g = $rep['grounding'];
        $L[] = '';
        $L[] = ((int) $g['grounded'] === (int) $g['total'] ? 'All ' . (int) $g['total'] . ' numbers come with their source' : (int) $g['grounded'] . ' of ' . (int) $g['total'] . ' numbers come with their source') . ' (Full report)' . (!empty($rep['anchor']['signature']) ? ", signed on Solana" : '') . '.';
        $L[] = '<i>Data by CoinGecko API. Research, not financial advice.</i>';

        $rows = [];
        $rows[] = [["Refresh", 'k:' . $mint], ["Why it moved", 'y:' . $mint], ["Check a buy", 'g:1:' . $mint]];
        $rows[] = [["Whale watch", 'rk:whales:' . $mint], ["Test the rules", 'b:' . $mint], ["Alert me", 'w:' . $rep['id']]];
        $rows[] = [["Ask about it", 'aq:' . $rep['id']], ["History", 'ds:' . $mint], ["Sell", 'x:' . $rep['id']]];
        $rows[] = [["More checks", 'mc:' . $rep['id']], ["Words explained", 'gx:' . $rep['id']]];
        $rows[] = [["Full report", 'url' => Agent::publicUrl('/r/' . $rep['id'])], ["Share as a post", 'sp:' . $rep['id']], self::MENU];
        return [implode("\n", $L), $rows, !empty($S['image']) ? ['preview' => $S['image']] : []];
    }
    // One of a token's first buyers: the wallet, what it bought at launch and what it holds now.
    private static function buyerScreen(array $rep, int $i): array
    {
        $list = isset($rep['data']['launch']['first_buyers']['list']) ? $rep['data']['launch']['first_buyers']['list'] : [];
        if (!$list) {
            return ["This report has no first-buyer details. Refresh the token to read them.", [[["Back to the card", 'r:' . $rep['id']], self::MENU]]];
        }
        $i = max(0, min(count($list) - 1, $i));
        $b = $list[$i];
        $sym = strtoupper((string) $rep['subject']['symbol']);
        $amt = function ($v) {
            return Format::amount((float) $v);
        };
        $label = ['hold' => "Still holds what it bought", 'add' => "Bought more", 'part' => "Sold some", 'out' => "Sold everything"];
        $L = ["<b>First buyer #" . ($i + 1) . '</b> of <b>$' . self::h($sym) . '</b>  <i>' . ($i + 1) . ' of ' . count($list) . '</i>'];
        $L[] = '<code>' . self::h($b['wallet']) . '</code>';
        $L[] = '';
        $L[] = "- Bought  " . self::h($amt($b['bought'])) . ' ' . self::h($sym) . ($b['pct_bought'] !== null ? ' (' . self::h(rtrim(rtrim(number_format($b['pct_bought'], 3, '.', ''), '0'), '.')) . '% of supply)' : '');
        $L[] = "- When  " . ((int) $b['slot'] === 0 ? "the moment it launched (a sniper)" : (int) $b['slot'] . ' block' . ((int) $b['slot'] === 1 ? '' : 's') . ' after launch (about ' . rtrim(rtrim(number_format((int) $b['slot'] * 0.4, 1, '.', ''), '0'), '.') . ' seconds)');
        $L[] = "- Now  " . self::h($amt($b['now'])) . ' ' . self::h($sym) . ($b['pct_now'] !== null ? ' (' . self::h(rtrim(rtrim(number_format($b['pct_now'], 3, '.', ''), '0'), '.')) . '%)' : '');
        $L[] = "- Status  <b>" . $label[$b['status']] . '</b>';
        $L[] = '';
        $L[] = '<i>Read on Solana when the report was made, ' . self::h(ago($rep['created_at'])) . '.</i>';
        $nav = [];
        if ($i > 0) {
            $nav[] = ['Back: #' . $i, 'fb:' . $rep['id'] . ':' . ($i - 1)];
        }
        if ($i < count($list) - 1) {
            $nav[] = ['Next: #' . ($i + 2), 'fb:' . $rep['id'] . ':' . ($i + 1)];
        }
        $rows = [];
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [["Scan this wallet", 'xw:' . $b['wallet']], ["How it is doing", 'rk:coach:' . $b['wallet']]];
        $rows[] = [["Solscan", 'url' => 'https://solscan.io/account/' . $b['wallet']], ["Back to the card", 'r:' . $rep['id']]];
        $rows[] = [self::MENU];
        return [implode("\n", $L), $rows];
    }
}
