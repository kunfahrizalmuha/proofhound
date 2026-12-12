<?php
// Security checks on the app code, with no network and a throwaway database:
//   php tests/security_unit.php
// Each check matches a finding in AUDIT.md (the number in brackets).
$db = sys_get_temp_dir() . '/proofhound-security-' . getmypid() . '.sqlite';
putenv('DB_PATH=' . $db);
require dirname(__DIR__) . '/src/bootstrap.php';

use Proofhound\Agent;
use Proofhound\Db;
use Proofhound\Markdown;
use Proofhound\Paywall;
use Proofhound\Store;
use Proofhound\Telegram;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = '')
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    fwrite(STDOUT, ($ok ? '  ok    ' : '  FAIL  ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n");
}
function with_server(array $vars, callable $fn)
{
    $keep = $_SERVER;
    foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_HOST', 'HTTP_HOST'] as $k) {
        unset($_SERVER[$k]);
    }
    $_SERVER = $vars + $_SERVER;
    $r = $fn();
    $_SERVER = $keep;
    return $r;
}

// [1] The bot's client IDs are keyed with the server secret, and old IDs move over with their rows.
$old = substr(hash('sha256', 'tg:123456789'), 0, 32);
$new = Telegram::clientFor('123456789');
check('[1] a chat\'s client ID is not the plain hash of the public Telegram user ID', $new !== $old && preg_match('/^[a-f0-9]{32}$/', $new) === 1);
Db::exec('DELETE FROM tg_chats');
Db::exec('INSERT INTO tg_chats (client, chat_id, created_at) VALUES (?, ?, ?)', [$old, '123456789', time()]);
Db::exec("INSERT INTO watch (client, mint, symbol, rules, created_at) VALUES (?, 'So11111111111111111111111111111111111111112', 'SOL', '{}', ?)", [$old, time()]);
Db::kvSet('tg_client_v2', '');
$after = Telegram::clientFor('123456789');
$moved = Db::one('SELECT client FROM watch WHERE symbol = ?', ['SOL']);
check('[1] an old-style client ID is migrated with its alerts', $after === $new && $moved && $moved['client'] === $new && !Db::one('SELECT 1 FROM tg_chats WHERE client = ?', [$old]));
$web = str_repeat('ab', 16);
check('[1] a website\'s alerts link to the first chat', Telegram::linkWebClient($web, '111'));
check('[1] another chat cannot take over that link', !Telegram::linkWebClient($web, '222') && Db::one('SELECT chat_id FROM tg_chats WHERE client = ?', [$web])['chat_id'] === '111');
check('[1] another chat cannot take over a chat\'s own client ID', !Telegram::linkWebClient($new, '222'));

// [2] Links never take their host from X-Forwarded-Host.
$ref = new ReflectionProperty('Proofhound\Env', 'vars');
$ref->setAccessible(true);
$vars = $ref->getValue();
$ref->setValue(array_merge($vars, ['APP_URL' => '']));
$u = with_server(['HTTP_HOST' => 'proofhound.example', 'HTTP_X_FORWARDED_HOST' => 'evil.example'], function () {
    return base_url();
});
$ref->setValue($vars);
check('[2] base_url ignores X-Forwarded-Host', strpos($u, 'evil.example') === false && strpos($u, 'proofhound.example') !== false, $u);

// [3] The webhook secret cannot be computed from public defaults.
$sec = Telegram::secret();
check('[3] the webhook secret is not the old default', strlen($sec) >= 16 && $sec !== substr(hash('sha256', 'tg-webhook|proofhound'), 0, 40) && $sec !== substr(hash('sha256', 'tg-webhook|' . env('CRON_SECRET', '')), 0, 40));

// [4] "ai trader" in free text meets the same hourly budget as the button. The budget applies only when a model
// is configured, so a placeholder key stands in for one; no model is called.
$hadKey = getenv('LLM_API_KEY');
putenv('LLM_API_KEY=placeholder-for-the-budget-test');
$first = Agent::heavyRefusal('aitrade');
$second = Agent::heavyRefusal('aitrade');
check('[4] the AI robot allows one person-started run, then refuses for ten minutes', $first === null && is_string($second));
$res = Agent::run('run the ai trader', null, ['source' => 'mcp', 'no_anchor' => true]);
check('[4] free text from MCP reaches the same refusal (no model call)', !$res['ok'] && strpos((string) $res['error'], 'AI robot') !== false, isset($res['error']) ? $res['error'] : '');
putenv($hadKey === false ? 'LLM_API_KEY' : 'LLM_API_KEY=' . $hadKey);

// [5] Rate limits see the real visitor behind a proxy, never a forged header.
$ip = function (array $s) {
    return with_server($s, 'client_ip');
};
check('[5] a direct connection ignores forwarding headers', $ip(['REMOTE_ADDR' => '8.8.8.8', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1']) === '8.8.8.8');
check('[5] behind a private proxy, the right-most public X-Forwarded-For entry counts', $ip(['REMOTE_ADDR' => '100.64.0.7', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 1.1.1.1']) === '1.1.1.1');
check('[5] a forged left part does not change the visitor', $ip(['REMOTE_ADDR' => '10.0.0.3', 'HTTP_X_FORWARDED_FOR' => '4.4.4.4, 1.1.1.1']) === $ip(['REMOTE_ADDR' => '10.0.0.3', 'HTTP_X_FORWARDED_FOR' => '5.5.5.5, 1.1.1.1']));
check('[5] Railway\'s carrier-grade NAT range is treated as a proxy, not a visitor', !ip_is_public('100.64.1.2') && !ip_is_public('10.1.2.3') && !ip_is_public('fd12::1') && ip_is_public('8.8.8.8'));
check('[5] behind Cloudflare Tunnel, CF-Connecting-IP counts', $ip(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '1.0.0.1']) === '1.0.0.1');

// [7] Reports about one wallet and chat answers stay out of public lists.
foreach (['chat' => ['ask', 'chat'], 'wal' => ['trail', 'web'], 'tok' => ['token', 'web']] as $id => $kv) {
    Db::exec("INSERT INTO runs (id, kind, query, title, status, source, created_at, report) VALUES (?, ?, 'q', ?, 'done', ?, ?, '{}')", [$id . 'xyzab', $kv[0], 'T ' . $id, $kv[1], time()]);
}
$ids = array_column(Store::recent(20), 'id');
check('[7] public lists leave out chat answers and wallet reports', !in_array('chatxyzab', $ids, true) && !in_array('walxyzab', $ids, true) && in_array('tokxyzab', $ids, true));

// [8] One payment buys one report.
Db::exec("INSERT INTO payments (reference, q, lamports, pay_to, created_at, status, signature, payer) VALUES ('REF1', 'BONK', 1000, 'x', ?, 'paid', 'sig', 'payer')", [time()]);
$a = Paywall::claim('REF1');
$b = Paywall::claim('REF1');
check('[8] a payment is claimed once, a second claim fails', $a && !$b);
Paywall::release('REF1');
check('[8] a failed report gives the payment back for one retry', Paywall::claim('REF1') && !Paywall::claim('REF1'));

// [9] Markdown links stay on the site.
$h = Markdown::inline('[open](//evil.example/x) [b](/\\evil.example) [ok](/r/abc123)');
check('[9] "//host" and "/\\host" links are refused, internal links kept', strpos($h, 'href="//') === false && strpos($h, 'evil.example"') === false && strpos($h, 'href="/r/abc123"') !== false, $h);

// [12] Rate limits are atomic and windows restart.
$k = 'unit-limit-' . mt_rand();
$r = [];
for ($i = 0; $i < 4; $i++) {
    $r[] = Db::allowKey($k, 3, 60);
}
check('[12] a limit of 3 allows 3 and refuses the 4th', $r === [true, true, true, false]);
Db::exec('UPDATE hits SET reset_at = ? WHERE k = ?', [time() - 1, $k]);
check('[12] a new window starts again at one', Db::allowKey($k, 3, 60) && (int) Db::one('SELECT n FROM hits WHERE k = ?', [$k])['n'] === 1);

// Storage: automatic reports give up raw responses after a few days, reports people asked for keep them.
Db::exec("INSERT INTO runs (id, kind, query, title, status, source, created_at, report) VALUES ('autoold01', 'scout', 'q', 'S', 'done', 'cron', ?, '{}'), ('webold001', 'token', 'q', 'T', 'done', 'web', ?, '{}')", [time() - 10 * 86400, time() - 10 * 86400]);
Db::exec("INSERT INTO calls (run_id, call_id, body) VALUES ('autoold01', 'C1', 'x'), ('webold001', 'C1', 'x')");
Store::prune(5);
check('storage: pruning removes old automatic raw responses only', !Db::one("SELECT 1 FROM calls WHERE run_id = 'autoold01'") && Db::one("SELECT 1 FROM calls WHERE run_id = 'webold001'"));

// UTF-8 symbols survive upper-casing (the container and Windows start PHP in different locales).
check('locale: strtoupper keeps a UTF-8 symbol intact', strtoupper("\u{5927}a") === "\u{5927}A");

fwrite(STDOUT, "\n$pass passed, $fail failed\n");
@unlink($db);
@unlink($db . '-wal');
@unlink($db . '-shm');
exit($fail ? 1 : 0);
