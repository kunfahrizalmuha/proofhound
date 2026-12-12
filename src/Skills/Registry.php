<?php
namespace Proofhound\Skills;

// Skills that plug in through one interface (meta, collect, memo, title, optional alert).
// The agent, the website, the Telegram bot, the MCP server, the schedule and the language-model
// agents all read this list, so a skill added here is usable everywhere at once.
class Registry
{
    const CLASSES = ['Swap', 'Regime', 'Derivs', 'Listings', 'Launchpad', 'Graduated', 'Dexes', 'Network', 'Venues', 'XStocks', 'Treasuries', 'Whales', 'Liquidity', 'Traders', 'Chart', 'Swings', 'Supply', 'Nft', 'Coach', 'Trail', 'Trades', 'TimeMachine'];
    const FILLER = ['of', 'for', 'on', 'in', 'the', 'show', 'me', 'check', 'run', 'please', 'what', 'whats', "what's", 'is', 'are', 'who', 'about', 'token', 'coin', 'a', 'an', 'to', 'and', 'my', 'do', 'does', 'how', 'with', 'tell', 'give', 'get', 'now', 'today', 'right', 'at', 'it', 'its'];

    private static $all = null;

    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        $out = [];
        // Auto-discovery: every class in this folder with a static meta() is a skill. A new file is listed everywhere at once.
        $found = [];
        foreach ((array) glob(__DIR__ . '/*.php') as $file) {
            $c = basename($file, '.php');
            if ($c === 'Registry' || !preg_match('/public static function meta\(\)/', (string) @file_get_contents($file))) {
                continue;
            }
            $found[] = $c;
        }
        $order = array_flip(self::CLASSES);
        usort($found, function ($a, $b) use ($order) {
            $ia = isset($order[$a]) ? $order[$a] : 999;
            $ib = isset($order[$b]) ? $order[$b] : 999;
            return $ia === $ib ? strcmp($a, $b) : $ia <=> $ib;
        });
        foreach ($found as $c) {
            $fq = __NAMESPACE__ . '\\' . $c;
            try {
                // A skill with a broken file is skipped, never allowed to take the agent down.
                if (!class_exists($fq) || !method_exists($fq, 'meta')) {
                    continue;
                }
                $m = $fq::meta();
            } catch (\Throwable $e) {
                error_log('registry ' . $c . ': ' . $e->getMessage());
                continue;
            }
            $m['class'] = $fq;
            $m += ['optional' => false, 'every' => null, 'example' => '', 'emoji' => "\u{1F916}", 'blurb' => '', 'plan' => 'Plan: run the ' . strtolower($m['label']) . '.'];
            $out[$m['kind']] = $m;
        }
        return self::$all = $out;
    }

    public static function get(string $kind)
    {
        $a = self::all();
        return isset($a[$kind]) ? $a[$kind] : null;
    }

    public static function byField(string $field, string $value)
    {
        foreach (self::all() as $m) {
            if (isset($m[$field]) && $m[$field] === $value) {
                return $m;
            }
        }
        return null;
    }

    // The registry skill a free-text request asks for, or null.
    public static function intent(string $q)
    {
        $l = strtolower($q);
        $hasAddr = (bool) \Proofhound\Resolver::extractAddress($q);
        foreach (self::all() as $k => $m) {
            if (empty($m['match']) || ($hasAddr && $m['needs'] === 'none')) {
                continue;
            }
            if (@preg_match($m['match'], $l)) {
                return $k;
            }
        }
        return null;
    }

    // The argument for a skill from a free-text request: an address, a ticker or the remaining text.
    public static function argFrom(string $q, array $m): string
    {
        if ($m['needs'] === 'none') {
            return '';
        }
        $addr = \Proofhound\Resolver::extractAddress($q);
        if ($addr && $m['needs'] !== 'query') {
            return $addr;
        }
        if ($m['needs'] === 'wallet') {
            return $addr ?: '';
        }
        $re = $m['match'];
        $ci = substr($re, -1) === 'i' ? $re : $re . 'i';
        $rest = trim(preg_replace('/\s+/', ' ', (string) @preg_replace($ci, ' ', $q)), " \t?!.,");
        if ($m['needs'] === 'query') {
            // "Futures bets on SOL" leaves "on SOL": the leading small words are not part of the query.
            $words = preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY);
            while (count($words) > 1 && in_array(strtolower($words[0]), self::FILLER, true)) {
                array_shift($words);
            }
            return implode(' ', $words);
        }
        // "Whale watch on BONK" leaves "watch on BONK": the chat planner's term finder skips feature words such
        // as "watch" and prefers what looks like a ticker.
        $terms = Ask::planTerms($rest);
        if ($terms) {
            return trim((string) $terms[0], " \t?!.,'\"");
        }
        foreach (preg_split('/\s+/', $rest) as $w) {
            $w = trim($w, " \t?!.,'\"");
            if ($w !== '' && !in_array(strtolower($w), self::FILLER, true)) {
                return $w;
            }
        }
        return '';
    }

    // What someone typed for an agent they chose. A bare ticker, address or query stays as it is; a sentence such
    // as "Where to sell JUP?" is reduced to its argument, the same way as a free-text request.
    public static function cleanArg(string $q, array $m): string
    {
        $q = trim($q);
        if ($m['needs'] === 'none') {
            return '';
        }
        $words = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) <= 1) {
            return trim($q, " \t?!.,");
        }
        $re = $m['match'];
        $hit = (bool) @preg_match(substr($re, -1) === 'i' ? $re : $re . 'i', $q);
        if (!$hit && !in_array(strtolower($words[0]), self::FILLER, true)) {
            return $q;
        }
        $a = self::argFrom($q, $m);
        return $a !== '' ? $a : $q;
    }

    // JSON schema for the skill's one argument, for MCP and language-model tools.
    public static function schema(array $m): array
    {
        $props = new \stdClass();
        $req = [];
        $names = ['token' => ['token', 'Ticker or Solana mint address'], 'coin' => ['coin', 'Ticker, CoinGecko coin id or Solana mint'], 'wallet' => ['wallet', 'Solana wallet address'], 'query' => ['query', 'What to look at' . ($m['example'] !== '' ? ', for example: ' . $m['example'] : '')]];
        if (isset($names[$m['needs']])) {
            $n = $names[$m['needs']];
            $props = [$n[0] => ['type' => 'string', 'description' => $n[1]]];
            if (empty($m['optional'])) {
                $req[] = $n[0];
            }
        }
        return ['type' => 'object', 'properties' => $props, 'required' => $req];
    }

    public static function argName(array $m)
    {
        $names = ['token' => 'token', 'coin' => 'coin', 'wallet' => 'wallet', 'query' => 'query'];
        return isset($names[$m['needs']]) ? $names[$m['needs']] : null;
    }
}
