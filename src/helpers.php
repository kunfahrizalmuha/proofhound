<?php
// Global helpers. Polyfills keep the code identical on PHP 7.2 and 8.x.

if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return $needle === '' || strpos((string) $haystack, (string) $needle) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle)
    {
        $needle = (string) $needle;
        return $needle === '' || substr((string) $haystack, -strlen($needle)) === $needle;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle)
    {
        return $needle === '' || strpos((string) $haystack, (string) $needle) !== false;
    }
}

function env(string $key, $default = null)
{
    return Proofhound\Env::get($key, $default);
}

function e($s): string
{
    // Keyboard characters only on screen: figures stored before 1.5.14 used the typographic minus sign.
    return htmlspecialchars(str_replace("\u{2212}", '-', (string) $s), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_enc($data): string
{
    $out = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    return $out === false ? 'null' : $out;
}

function now_ms(): int
{
    return (int) round(microtime(true) * 1000);
}

function iso_time($ts = null): string
{
    if ($ts === null) {
        $ts = time();
    }
    return gmdate('Y-m-d\TH:i:s\Z', (int) $ts);
}

function rid(int $bytes = 6): string
{
    $alphabet = '23456789abcdefghjkmnpqrstuvwxyz';
    $out = '';
    $raw = random_bytes($bytes * 2);
    for ($i = 0; $i < strlen($raw) && strlen($out) < $bytes * 2; $i++) {
        $out .= $alphabet[ord($raw[$i]) % strlen($alphabet)];
    }
    return $out;
}

// Read a nested value with a dot path: dig($arr, 'data.attributes.price_usd').
function dig($arr, string $path, $default = null)
{
    if ($path === '') {
        return $arr;
    }
    foreach (explode('.', $path) as $seg) {
        if (is_array($arr) && array_key_exists($seg, $arr)) {
            $arr = $arr[$seg];
        } else {
            return $default;
        }
    }
    return $arr;
}

// Numeric value or null. Accepts numeric strings from the APIs.
function num($v)
{
    if ($v === null || $v === '' || is_bool($v)) {
        return null;
    }
    if (is_int($v) || is_float($v)) {
        return is_finite((float) $v) ? $v + 0 : null;
    }
    if (is_string($v) && is_numeric(trim($v))) {
        $f = (float) trim($v);
        return is_finite($f) ? $f : null;
    }
    return null;
}

function clamp($v, $min, $max)
{
    return max($min, min($max, $v));
}

// A public internet address: not private, loopback, link-local, reserved or carrier-grade NAT (100.64.0.0/10,
// which proxies such as Railway's use inside their network).
function ip_is_public($ip): bool
{
    $ip = trim((string) $ip);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return false;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $n = ip2long($ip);
        return !($n >= ip2long('100.64.0.0') && $n <= ip2long('100.127.255.255'));
    }
    return !preg_match('/^(?:f[cd]|fe[89ab])/i', $ip);
}

// The visitor's address, for rate limits. A direct connection is taken as is and no header is trusted.
// Behind Cloudflare Tunnel (loopback) Cloudflare's edge sets CF-Connecting-IP itself. Behind a private proxy
// (Railway) the right-most public entry of X-Forwarded-For is the one the proxy added; entries to its left
// come from the client and can be forged, so they are never used.
function client_ip(): string
{
    $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
    if (ip_is_public($remote)) {
        return $remote;
    }
    if (in_array($remote, ['127.0.0.1', '::1'], true) && !empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var(trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']), FILTER_VALIDATE_IP)) {
        return trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        foreach (array_reverse(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])) as $ip) {
            if (ip_is_public($ip)) {
                return trim($ip);
            }
        }
    }
    return $remote;
}

// A random secret made once and kept in the database. It salts visitor hashes and the bot's client IDs and
// signs the Telegram webhook, so none of them can be computed from outside, even when CRON_SECRET is empty.
function server_secret(): string
{
    static $s = null;
    if ($s === null) {
        $s = (string) Proofhound\Db::kvGet('server_secret', '');
        if (strlen($s) < 32) {
            Proofhound\Db::exec('INSERT OR IGNORE INTO kv (k, v) VALUES (?, ?)', ['server_secret', bin2hex(random_bytes(32))]);
            $s = (string) Proofhound\Db::kvGet('server_secret', '');
        }
    }
    return $s;
}

function ip_hash(): string
{
    return substr(hash_hmac('sha256', client_ip(), server_secret()), 0, 16);
}

function base_url(): string
{
    $fixed = env('APP_URL');
    if ($fixed) {
        return rtrim($fixed, '/');
    }
    // The Host header only: X-Forwarded-Host is set by whoever sends the request, so it could plant another site's
    // address in links the bot sends later.
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', $host);
    $proto = 'http';
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || isset($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false) {
        $proto = 'https';
    }
    return $proto . '://' . $host;
}

function asset(string $path): string
{
    $file = PH_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr((string) filemtime($file), -6) : PH_VERSION;
    return '/assets/' . ltrim($path, '/') . '?v=' . $v;
}

// A report title with today's feature names (docs/VOCABULARY.md). Reports written before the rename
// carry older names; this maps them to the same wording new reports get, so every list matches.
function title_plain($title): string
{
    static $map = [
        '/^Swap guard: ALLOW buying (.+) with ([\d.]+) SOL$/' => 'Check before you buy: looks OK, $2 SOL of $1',
        '/^Swap guard: WARN buying (.+) with ([\d.]+) SOL$/' => 'Check before you buy: be careful, $2 SOL of $1',
        '/^Swap guard: BLOCK buying (.+) with ([\d.]+) SOL$/' => 'Check before you buy: do not buy, $2 SOL of $1',
        '/^Trading agent: /' => 'Rule robot: ',
        '/^Wallet X-ray /' => 'Wallet scan ',
        '/^New pool scout, /' => 'New tokens checked, ',
        '/^Solana market brief, /' => 'Today\'s Solana summary, ',
        '/^Narrative radar, /' => 'Hot themes, ',
        '/^AI trader decision, /' => 'AI robot decision, ',
        '/^Autopilot for a demo account, /' => 'Autopilot for a practice account, ',
        '/^Stablecoin and LST peg check, /' => 'Stablecoin check, ',
        '/^Backtest of the trading rules on /' => 'Test of the robot\'s rules on ',
        '/^Post-mortem: what happened to /' => 'Why it crashed: what happened to ',
        '/^Demo swap: /' => 'Practice trade: ',
        '/^Swap blocked: /' => 'Trade stopped: ',
        '/^Market regime(:| turned)/' => 'Market mood$1',
        '/^Funding radar\b/' => 'Futures bets',
        '/ funding and basis, /' => ' futures bets, ',
        '/^Listing radar\b/' => 'New coins',
        '/^Where to trade /' => 'Best place to sell ',
        '/^Tokenized stocks on Solana\b/' => 'Stocks on Solana',
        '/^SOL treasuries\b/' => 'Companies holding SOL',
        '/^Whale tracker\b/' => 'Whale watch',
        '/ NFT due diligence\b/' => ' NFT check',
        '/^Time machine, /' => 'What if I had bought: ',
        '/ due diligence$/' => ' token check',
        '/one-tap exit of /' => 'one-tap sale of ',
    ];
    // Titles written before 1.5.8 shortened addresses with an ellipsis character ("9xTJ\u{2026}e6MC"); they read
    // with three dots like new ones. Only the display changes: the stored report and its receipt hash stay as they are.
    return str_replace(["\u{2026}", "\u{2212}"], ['...', '-'], (string) preg_replace(array_keys($map), array_values($map), (string) $title));
}

// A report title without its feature prefix, for short lists. Older reports use the older names.
function title_short(string $t): string
{
    return (string) preg_replace('/^(Trading agent|Rule robot|Swap guard|Check before you buy): /', '', $t);
}

// Whether a guard report stopped the buy, in the old title style ("Swap guard: BLOCK ...") or the new one.
function guard_stopped($title): bool
{
    $t = (string) $title;
    return strpos($t, 'Swap guard: BLOCK') === 0 || strpos($t, 'Check before you buy: do not buy') === 0;
}

// A check label inside a sentence: lower-case its first letter, unless it starts with a name
// such as CoinGecko, GeckoTerminal, SOL, USDC or Jupiter, which keep their spelling.
function label_lc(string $s): string
{
    $w = (string) strtok($s, ' ');
    if (preg_match('/^(?:[A-Z]{2,}\w*|[A-Z][a-z]+[A-Z]\w*|Jupiter|Solana|Bitcoin|Pyth|Squads|Ethereum|Pump\.fun)$/', rtrim($w, ',:;'))) {
        return $s;
    }
    return lcfirst($s);
}

function short_addr($a, int $head = 4, int $tail = 4): string
{
    $a = (string) $a;
    if (strlen($a) <= $head + $tail + 1) {
        return $a;
    }
    return substr($a, 0, $head) . '...' . substr($a, -$tail);
}

function ago($ts): string
{
    $d = max(0, time() - (int) $ts);
    if ($d < 60) {
        return $d . 's ago';
    }
    if ($d < 3600) {
        return floor($d / 60) . 'm ago';
    }
    if ($d < 86400) {
        return floor($d / 3600) . 'h ago';
    }
    return floor($d / 86400) . 'd ago';
}

// ---- Base58 (Bitcoin alphabet, as used by Solana). Pure PHP, no gmp/bcmath needed. ----

const PH_B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

function b58_encode(string $bytes): string
{
    if ($bytes === '') {
        return '';
    }
    $digits = [0];
    $len = strlen($bytes);
    for ($i = 0; $i < $len; $i++) {
        $carry = ord($bytes[$i]);
        for ($j = 0; $j < count($digits); $j++) {
            $carry += $digits[$j] << 8;
            $digits[$j] = $carry % 58;
            $carry = intdiv($carry, 58);
        }
        while ($carry > 0) {
            $digits[] = $carry % 58;
            $carry = intdiv($carry, 58);
        }
    }
    while ($digits && $digits[count($digits) - 1] === 0) {
        array_pop($digits);
    }
    $out = '';
    for ($i = 0; $i < $len && $bytes[$i] === "\0"; $i++) {
        $out .= '1';
    }
    for ($i = count($digits) - 1; $i >= 0; $i--) {
        $out .= PH_B58[$digits[$i]];
    }
    return $out;
}

function b58_decode(string $str)
{
    if ($str === '') {
        return '';
    }
    // Addresses, signatures and blockhashes are at most 90 characters. The loop below is quadratic, so a long
    // string from a visitor could hold a worker for minutes: anything past 128 characters is refused.
    if (strlen($str) > 128) {
        return null;
    }
    $bytes = [0];
    $len = strlen($str);
    for ($i = 0; $i < $len; $i++) {
        $val = strpos(PH_B58, $str[$i]);
        if ($val === false) {
            return null;
        }
        $carry = $val;
        for ($j = 0; $j < count($bytes); $j++) {
            $carry += $bytes[$j] * 58;
            $bytes[$j] = $carry & 0xff;
            $carry >>= 8;
        }
        while ($carry > 0) {
            $bytes[] = $carry & 0xff;
            $carry >>= 8;
        }
    }
    $out = '';
    for ($i = 0; $i < $len && $str[$i] === '1'; $i++) {
        $out .= "\0";
    }
    for ($i = count($bytes) - 1; $i >= 0; $i--) {
        $out .= chr($bytes[$i]);
    }
    // A single leading zero byte appears from the initial [0] seed when input had no leading '1'.
    $lead = 0;
    while ($lead < $len && $str[$lead] === '1') {
        $lead++;
    }
    $body = ltrim(substr($out, $lead), "\0");
    return str_repeat("\0", $lead) . $body;
}

function is_sol_address($s): bool
{
    if (!is_string($s) || !preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $s)) {
        return false;
    }
    $raw = b58_decode($s);
    return $raw !== null && strlen($raw) === 32;
}
