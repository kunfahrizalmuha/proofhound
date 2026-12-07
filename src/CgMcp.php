<?php
namespace Proofhound;

// Client for CoinGecko's official MCP server (https://docs.coingecko.com/ai-integration/mcp-server).
// The server runs in "code mode": two tools, search_docs and execute, where execute runs a TypeScript
// function `async function run(client) { ... }` against the CoinGecko SDK on CoinGecko's side.
// The default is the keyless server, so no key of ours leaves this app; its shared limits are lower and its
// data can lag the Pro API slightly. Transport: Streamable HTTP, with replies sent as server-sent events
// ("event: message" then "data: {json}"). The session ID from initialize goes on every later request.
//
// Every execute call is recorded in the evidence ledger as a call (source coingecko-mcp, the code as its
// params), and the numeric leaves of its result become evidence with JSON paths, so the existing verifier
// traces any figure an answer takes from it.
class CgMcp
{
    const DEFAULT_URL = 'https://mcp.api.coingecko.com/mcp';
    const PROTOCOL = '2025-06-18';
    const MAX_EXECUTE = 2;      // execute calls per run
    const MAX_FACTS = 40;       // numeric leaves turned into evidence per call
    const MAX_RAW = 200000;     // bytes of a result kept for the ledger
    const MAX_REPLY = 2000000;  // bytes read from the server at most

    private $ledger;
    private $sid = null;
    private $executed = 0;

    public function __construct($ledger = null)
    {
        $this->ledger = $ledger;
    }

    public static function url(): string
    {
        return rtrim((string) env('CG_MCP_URL', self::DEFAULT_URL), '/');
    }

    public static function enabled(): bool
    {
        return env('CG_MCP', '1') !== '0';
    }

    // One JSON-RPC message. Returns ok, status, json (the decoded reply, or null for a notification), error.
    private function post(array $body, int $timeout = 60): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', 'User-Agent: Proofhound/' . PH_VERSION];
        if ($this->sid !== null) {
            $headers[] = 'mcp-session-id: ' . $this->sid;
            $headers[] = 'mcp-protocol-version: ' . self::PROTOCOL;
        }
        $sid = null;
        $buf = '';
        $ch = curl_init(self::url());
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_enc($body),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $timeout,
            // A reply larger than MAX_REPLY bytes is cut off: the transfer stops and the call fails cleanly.
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf) {
                if (strlen($buf) + strlen($chunk) > self::MAX_REPLY) {
                    return 0;
                }
                $buf .= $chunk;
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$sid) {
                if (stripos($line, 'mcp-session-id:') === 0) {
                    $sid = trim(substr($line, strlen('mcp-session-id:')));
                }
                return strlen($line);
            },
        ]);
        $t0 = microtime(true);
        curl_exec($ch);
        $raw = $buf;
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($sid !== null && $sid !== '') {
            $this->sid = $sid;
        }
        $raw = is_string($raw) ? $raw : '';
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if (!isset($body['id'])) {
            return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'json' => null, 'error' => $err ?: null, 'ms' => $ms];
        }
        $json = self::decode($raw);
        $ok = $status >= 200 && $status < 300 && is_array($json) && !isset($json['error']);
        $msg = null;
        if (!$ok) {
            $msg = $err ?: (is_array($json) && isset($json['error']['message']) ? (string) $json['error']['message'] : 'HTTP ' . $status);
        }
        return ['ok' => $ok, 'status' => $status, 'json' => $json, 'error' => $msg, 'ms' => $ms];
    }

    // A reply is plain JSON or server-sent events; the last "data:" line holds the JSON-RPC message.
    public static function decode(string $raw)
    {
        $raw = trim($raw);
        if ($raw !== '' && $raw[0] === '{') {
            return json_decode($raw, true);
        }
        $last = null;
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            if (strpos($line, 'data:') === 0) {
                $j = json_decode(trim(substr($line, 5)), true);
                if (is_array($j)) {
                    $last = $j;
                }
            }
        }
        return $last;
    }

    // initialize, then the initialized notification. Safe to call again: it does nothing once connected.
    public function connect(): array
    {
        if ($this->sid !== null) {
            return ['ok' => true];
        }
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => self::PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'proofhound', 'version' => PH_VERSION]]], 20);
        if (!$r['ok'] || $this->sid === null) {
            return ['ok' => false, 'error' => 'The CoinGecko MCP server did not open a session: ' . ($r['error'] ?: 'no session ID')];
        }
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], 15);
        return ['ok' => true];
    }

    // The text a tool call returned (its content blocks joined).
    private static function toolText(array $json): string
    {
        $out = '';
        foreach ((array) dig($json, 'result.content', []) as $c) {
            if (is_array($c) && isset($c['text'])) {
                $out .= (string) $c['text'];
            }
        }
        return $out;
    }

    // Searches the SDK documentation; returns ok and text (trimmed for a model's context).
    public function searchDocs(string $query): array
    {
        $c = $this->connect();
        if (!$c['ok']) {
            return $c;
        }
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'search_docs', 'arguments' => ['query' => mb_substr($query, 0, 200), 'language' => 'typescript']]], 40);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => $r['error']];
        }
        return ['ok' => true, 'text' => mb_substr(self::toolText($r['json']), 0, 3000)];
    }

    // Runs SDK code on CoinGecko's server. Returns ok, result (decoded), text, call (ledger ID), error.
    // The only code accepted: one SDK call with literal arguments whose result is returned as it is, for example
    //   async function run(client) { return await client.simple.price.get({ ids: 'bitcoin', vs_currencies: 'usd' }); }
    // Code that computes or returns values of its own could make up numbers that would then look sourced, so the
    // figures Proofhound records always come from a CoinGecko API response. Returns null when the code is acceptable.
    public static function checkCode(string $code)
    {
        $c = trim($code);
        if (!preg_match('/^async\s+function\s+run\s*\(\s*client\s*\)\s*\{\s*return\s+(?:await\s+)?client((?:\.[A-Za-z][A-Za-z0-9]*){1,5})\s*\((.*)\)\s*;?\s*\}$/s', $c, $m)) {
            return 'Write exactly one SDK call whose result is returned as it is, for example: async function run(client) { return await client.simple.price.get({ ids: \'bitcoin\', vs_currencies: \'usd\' }); }. Use the fields argument to pick the numbers you need.';
        }
        // Arguments: string, number, boolean and null literals, object keys, brackets and commas. Nothing that runs.
        $args = preg_replace('/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"/', '""', $m[2]);
        $args = preg_replace('/\b[A-Za-z_][A-Za-z0-9_]*\s*:/', '"k":', $args);
        $args = preg_replace('/\b(?:true|false|null)\b|-?\d+(?:\.\d+)?/', '0', $args);
        if (preg_match('/[^\s"0k:,{}\[\]]/', str_replace(['"k"', '""'], ['', ''], $args))) {
            return 'Only literal arguments are allowed (text, numbers, true or false, objects and lists of those).';
        }
        return null;
    }

    public function execute(string $code, string $intent = ''): array
    {
        if ($this->executed >= self::MAX_EXECUTE) {
            return ['ok' => false, 'error' => 'At most ' . self::MAX_EXECUTE . ' CoinGecko SDK calls per answer.'];
        }
        $bad = self::checkCode($code);
        if ($bad !== null) {
            return ['ok' => false, 'error' => $bad];
        }
        $c = $this->connect();
        if (!$c['ok']) {
            return $c;
        }
        $this->executed++;
        $r = $this->post(['jsonrpc' => '2.0', 'id' => 10 + $this->executed, 'method' => 'tools/call', 'params' => ['name' => 'execute', 'arguments' => ['code' => mb_substr($code, 0, 4000), 'intent' => mb_substr($intent !== '' ? $intent : 'Proofhound answer', 0, 200)]]], 90);
        $text = $r['ok'] ? self::toolText($r['json']) : '';
        $isError = $r['ok'] && dig($r['json'], 'result.isError') === true;
        $decoded = $text !== '' ? json_decode($text, true) : null;
        // The server wraps the function's return value as {"result": ...}; logs, when any, come alongside.
        $result = is_array($decoded) && array_key_exists('result', $decoded) ? $decoded['result'] : $decoded;
        $ok = $r['ok'] && !$isError && $result !== null && !(is_array($decoded) && isset($decoded['error']) && !isset($decoded['result']));
        $error = $ok ? null : ($r['error'] ?: mb_substr($text !== '' ? $text : 'The code returned nothing.', 0, 600));
        $call = null;
        if ($this->ledger) {
            $call = $this->ledger->addCall([
                'source' => 'coingecko-mcp',
                'label' => 'CoinGecko MCP server: ' . ($intent !== '' ? mb_substr($intent, 0, 80) : 'SDK code'),
                'method' => 'POST',
                'endpoint' => 'tools/call execute',
                'url' => (string) parse_url(self::url(), PHP_URL_SCHEME) . '://' . (string) parse_url(self::url(), PHP_URL_HOST) . '/mcp',
                'docs' => 'https://docs.coingecko.com/ai-integration/mcp-server',
                'status' => $r['status'],
                'ok' => $ok,
                'error' => $error,
                'ms' => $r['ms'],
                'cached' => false,
                'fetched_at' => iso_time(),
                'age' => 0,
                'params' => ['code' => mb_substr($code, 0, 4000)],
            ], $ok ? (strlen($text) > self::MAX_RAW ? ['proofhound_note' => 'Result too large to store.', 'bytes' => strlen($text)] : $result) : ['error' => $error]);
        }
        return ['ok' => $ok, 'result' => $result, 'text' => $text, 'call' => $call, 'error' => $error];
    }

    // The numeric leaves of a result as evidence, at most MAX_FACTS, each with its JSON path and a unit read from its key.
    public static function facts(Ledger $L, $call, $result, string $prefix = 'CoinGecko SDK', array $fields = []): array
    {
        $out = [];
        $fields = array_values(array_filter(array_map(function ($f) {
            return trim(preg_replace('/\[(\d+)\]/', '.$1', (string) $f), '. ');
        }, $fields), 'strlen'));
        $wanted = function (string $path) use ($fields) {
            if (!$fields) {
                return true;
            }
            foreach ($fields as $f) {
                if ($path === $f || strpos($path, $f . '.') === 0) {
                    return true;
                }
            }
            return false;
        };
        $walk = function ($v, string $path) use (&$walk, &$out, $L, $call, $prefix, $wanted) {
            if (count($out) >= self::MAX_FACTS) {
                return;
            }
            if (is_array($v)) {
                foreach ($v as $k => $x) {
                    $walk($x, $path === '' ? (string) $k : $path . '.' . $k);
                    if (count($out) >= self::MAX_FACTS) {
                        return;
                    }
                }
                return;
            }
            if (is_bool($v) || $v === null) {
                return;
            }
            $n = is_int($v) || is_float($v) ? $v : (is_string($v) && is_numeric($v) && strlen($v) < 40 ? (float) $v : null);
            if ($n === null || !$wanted($path)) {
                return;
            }
            $id = $L->add($call, $prefix . ': ' . str_replace(['.', '_'], [' ', ' '], $path), $n, self::unitFor($path, $n), $path);
            if ($id) {
                $out[] = $id;
            }
        };
        $walk($result, '');
        return $out;
    }

    // Dollars for price, value and volume keys, percent for change keys, a count for whole numbers, an amount otherwise.
    public static function unitFor(string $path, $n): string
    {
        $k = strtolower($path);
        $last = strtolower((string) substr(strrchr('.' . $k, '.'), 1));
        // Changes are signed percents (usd_24h_change, *_change_percentage_*); price_change_24h is a dollar amount.
        // Shares are plain percents (dominance, market_cap_percentage.btc).
        if (preg_match('/(_change$|change_percentage|percentage_change)/', $last)) {
            return 'pct';
        }
        $parent = strtolower((string) preg_replace('/\.[^.]*$/', '', $k));
        if (preg_match('/(percent|percentage|_pct|dominance|apy|apr)/', $last) || preg_match('/percentage$/', $parent)) {
            return 'pct_abs';
        }
        if (preg_match('/(rank|count)$/', $last) && floor((float) $n) == (float) $n) {
            return 'count';
        }
        if (preg_match('/(^|_)(usd|price|market_cap|total_volume|volume|fdv|fully_diluted_valuation|reserve|liquidity|value|ath|atl|high|low)(_|$)/', $last) || preg_match('/\.usd$|^usd$/', $k)) {
            return abs((float) $n) >= 100000 ? 'usd_c' : 'usd';
        }
        if (preg_match('/(rank|count|holders|supply|timestamp|_at$|^[0-9]+$)/', $last) && floor((float) $n) == (float) $n) {
            return preg_match('/(supply)/', $last) ? 'amount' : 'count';
        }
        return 'amount';
    }
}
