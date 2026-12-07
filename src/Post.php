<?php
namespace Proofhound;

// A post with its sources: a short text for X built from a report, with the report link, and an optional
// thread of up to three posts. The text comes from the report's own summary (evidence tags removed), behind
// a plain lead such as "Is $BONK safe to buy?", so every figure in it is one of the report's evidence values.
// Each post is checked by the Verifier against the report's ledger before it is offered; one that fails is refused.
// Length follows X's counting: a link counts as 23 characters, most symbols one and CJK or emoji two.
class Post
{
    const LIMIT = 280;
    const LINK = 23;
    const THREAD = 3;
    // Reports about one wallet or one person's account are never turned into posts.
    const PRIVATE_KINDS = ['wallet', 'coach', 'trail', 'trades', 'swap', 'autopilot'];

    // Tools of Ask a question that read one person's wallet or account.
    const WALLET_TOOLS = ['xray_wallet', 'wallet_xray', 'my_wallet', 'wallet_swap', 'portfolio_coach', 'money_trail', 'wallet_trades', 'account_portfolio', 'demo_swap'];

    public static function offered(array $rep): bool
    {
        $kind = isset($rep['kind']) ? (string) $rep['kind'] : '';
        if (empty($rep['id']) || in_array($kind, self::PRIVATE_KINDS, true) || (isset($rep['source']) ? (string) $rep['source'] : '') === 'chat'
            || trim((string) (isset($rep['summary']) ? $rep['summary'] : '')) === '') {
            return false;
        }
        // Anything about one wallet stays private: a report whose subject is a wallet address (the news for a wallet's
        // holdings, for example) and answers that read a wallet or an account.
        if (!empty($rep['subject']['address']) || ($kind === 'news' && !empty($rep['data']['address']))) {
            return false;
        }
        foreach ((array) (isset($rep['data']['tools']) ? $rep['data']['tools'] : []) as $t) {
            if (isset($t['name']) && in_array((string) $t['name'], self::WALLET_TOOLS, true)) {
                return false;
            }
        }
        return true;
    }

    // ['ok' => true, 'post' => text, 'thread' => [texts], 'chars' => n, 'url' => report link, 'intent' => X link]
    // or ['ok' => false, 'error' => why].
    public static function forReport(array $rep, $base = null): array
    {
        if (!self::offered($rep)) {
            return ['ok' => false, 'error' => 'Posts are not offered for this report: it is about one wallet, one account or a private chat.'];
        }
        $url = rtrim($base !== null ? (string) $base : Agent::publicUrl(''), '/') . '/r/' . $rep['id'];
        $tail = 'Every number links to its source: ' . $url;
        $L = Ledger::restore(isset($rep['evidence']) ? (array) $rep['evidence'] : [], isset($rep['calls']) ? (array) $rep['calls'] : []);
        $ok = function (string $t) use ($L) {
            return Verifier::check($t, $L)['ok'];
        };
        // Sentences of the summary that hold up on their own (each was verified with its report, this is a second look).
        $sents = array_values(array_filter(self::sentences(self::plain((string) $rep['summary'])), $ok));
        if (!$sents) {
            return ['ok' => false, 'error' => 'This report has no summary sentence that could be checked against its sources.'];
        }
        $lead = self::lead($rep);
        if ($lead !== '' && !$ok($lead)) {
            $lead = '';
        }
        $room = self::LIMIT - self::LINK - self::weight("\n\n" . 'Every number links to its source: ');

        // Post one: the lead and as many whole sentences as fit, then the link.
        $body = '';
        $used = 0;
        foreach ($sents as $i => $s) {
            $try = trim($body . ' ' . $s);
            $withLead = $lead !== '' ? $lead . ' ' . $try : $try;
            if (self::weight(self::show($withLead)) <= $room) {
                $body = $try;
                $used = $i + 1;
                continue;
            }
            break;
        }
        if ($used === 0) {
            // The first sentence alone is too long: drop the lead, then cut it at a word boundary.
            $lead = '';
            $body = self::cut($sents[0], $room);
            $used = 1;
        }
        $first = ($lead !== '' ? $lead . ' ' : '') . $body;
        if (!$ok($first)) {
            return ['ok' => false, 'error' => 'The post did not match the report\'s sources, so it is not offered.'];
        }
        $post = self::show($first) . "\n\n" . $tail;

        // The thread: post one, then the rest of the summary in up to two more posts.
        $thread = [$post];
        $rest = array_slice($sents, $used);
        $cur = '';
        foreach ($rest as $s) {
            if (count($thread) >= self::THREAD) {
                break;
            }
            $try = trim($cur . ' ' . $s);
            if (self::weight(self::show($try)) <= self::LIMIT) {
                $cur = $try;
                continue;
            }
            if ($cur !== '') {
                $thread[] = self::show($cur);
            }
            $cur = self::weight(self::show($s)) <= self::LIMIT ? $s : self::cut($s, self::LIMIT);
        }
        if ($cur !== '' && count($thread) < self::THREAD) {
            $thread[] = self::show($cur);
        }
        foreach ($thread as $i => $t) {
            if ($i > 0 && !$ok($t)) {
                $thread = array_slice($thread, 0, $i);
                break;
            }
        }
        return [
            'ok' => true,
            'post' => $post,
            'thread' => count($thread) > 1 ? $thread : [],
            'chars' => self::weight(self::show($first) . "\n\n" . 'Every number links to its source: ') + self::LINK,
            'url' => $url,
            'intent' => 'https://x.com/intent/post?text=' . rawurlencode($post),
        ];
    }

    // The plain lead for a report kind: a question or a label naming the token.
    public static function lead(array $rep): string
    {
        $t = self::cashtag($rep);
        switch (isset($rep['kind']) ? $rep['kind'] : '') {
            case 'token':
                return $t !== '' ? 'Is ' . $t . ' safe to buy?' : 'A token check:';
            case 'move':
                return $t !== '' ? 'Why did ' . $t . ' move?' : 'Why did it move?';
            case 'guard':
                return $t !== '' ? 'Checked a buy of ' . $t . ' before signing.' : 'Checked a buy before signing.';
            case 'liquidity':
                return $t !== '' ? 'Rug pull watch on ' . $t . '.' : 'Rug pull watch.';
            case 'chart':
                return $t !== '' ? 'Chart check on ' . $t . '.' : '';
            case 'traders':
                return $t !== '' ? 'Who made money on ' . $t . '?' : '';
            case 'swings':
                return $t !== '' ? 'How wild is ' . $t . '\'s price?' : '';
            case 'supply':
                return $t !== '' ? 'Supply check on ' . $t . '.' : '';
            case 'whales':
                return $t !== '' ? 'Whale watch on ' . $t . '.' : '';
            case 'postmortem':
                return $t !== '' ? 'What happened to ' . $t . '?' : '';
            default:
                // The report title without its date and time, as a label.
                $title = function_exists('title_plain') ? title_plain(isset($rep['title']) ? $rep['title'] : '') : (string) (isset($rep['title']) ? $rep['title'] : '');
                $title = trim(preg_replace('/,?\s*(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+\d{1,2},\s*\d{1,2}:\d{2}\s*UTC\s*$/', '', self::plain($title)));
                // "Market mood: risk-off" leads with its label only; the summary says the rest.
                $title = trim(explode(':', $title)[0]);
                return $title === '' ? '' : rtrim($title, '.,') . ':';
        }
    }

    // "$BONK" for a plain ASCII symbol, otherwise the symbol or name as written.
    private static function cashtag(array $rep): string
    {
        $sym = ltrim(trim((string) (isset($rep['subject']['symbol']) ? $rep['subject']['symbol'] : '')), '$');
        $sym = self::plain($sym);
        if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,9}$/', $sym) && !in_array(strtoupper($sym), ['ASK', 'SCOUT', 'BRIEF', 'GRADUATED', 'LISTINGS', 'LAUNCHPAD'], true)) {
            return '$' . strtoupper($sym);
        }
        $name = self::plain((string) (isset($rep['subject']['name']) ? $rep['subject']['name'] : ''));
        return $sym !== '' && mb_strlen($sym) <= 20 ? $sym : (mb_strlen($name) <= 30 ? $name : '');
    }

    // Report markdown as plain text: no evidence tags, no bold, links as their text, no bidirectional or
    // zero-width marks. Rule values keep their ⟦ ⟧ marks here so the Verifier can tell them from data.
    public static function plain(string $md): string
    {
        $s = preg_replace('/\s*\[(?:E\d+)(?:\s*,\s*E\d+)*\]/', '', $md);
        $s = preg_replace('/\[([^\]\[]+)\]\([^)]*\)/', '$1', $s);
        $s = str_replace(['**', '__', '`'], '', $s);
        $s = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return trim((string) $s);
    }

    // The text as people see it: rule marks dropped, quoted headlines in plain quotes.
    public static function show(string $s): string
    {
        return str_replace(['⟦', '⟧', '⟪', '⟫'], ['', '', '"', '"'], $s);
    }

    public static function sentences(string $s): array
    {
        $out = [];
        // The Verifier's own rule: a sentence ends at . ! or ? before a space and anything but a lower-case letter.
        foreach (preg_split('/(?<=[.!?])\s+(?=[^a-z])/u', $s) as $x) {
            $x = trim($x);
            if ($x !== '') {
                $out[] = $x;
            }
        }
        return $out;
    }

    // X's character weight: most Latin text counts one per character, CJK and emoji count two.
    public static function weight(string $s): int
    {
        $n = 0;
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            $cp = self::codepoint($ch);
            $n += ($cp <= 4351 || ($cp >= 8192 && $cp <= 8205) || ($cp >= 8208 && $cp <= 8223) || ($cp >= 8242 && $cp <= 8247)) ? 1 : 2;
        }
        return $n;
    }

    private static function codepoint(string $ch): int
    {
        $u = mb_convert_encoding($ch, 'UCS-4BE', 'UTF-8');
        $a = unpack('N', $u);
        return $a ? (int) $a[1] : 0;
    }

    // A sentence cut at a word boundary to fit, with an ellipsis; numbers stay whole.
    private static function cut(string $s, int $room): string
    {
        $words = explode(' ', $s);
        $out = '';
        foreach ($words as $w) {
            $try = $out === '' ? $w : $out . ' ' . $w;
            if (self::weight(self::show($try)) + 1 > $room) {
                break;
            }
            $out = $try;
        }
        return rtrim($out, ' ,;:') . "\u{2026}";
    }
}
