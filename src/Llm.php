<?php
namespace Proofhound;

// Optional language model for the analyst note. Any OpenAI-compatible chat
// completions API works (Groq, OpenRouter, Gemini's OpenAI endpoint, Cerebras).
// Proofhound runs fully without it; the note is extra, and it is verified.
class Llm
{
    public static function providers(): array
    {
        $out = [];
        if (env('LLM_API_KEY')) {
            $out[] = ['base' => rtrim(env('LLM_BASE_URL', 'https://api.groq.com/openai/v1'), '/'), 'key' => env('LLM_API_KEY'), 'model' => env('LLM_MODEL', 'openai/gpt-oss-120b')];
        }
        if (env('LLM_FALLBACK_API_KEY')) {
            $out[] = ['base' => rtrim(env('LLM_FALLBACK_BASE_URL', 'https://openrouter.ai/api/v1'), '/'), 'key' => env('LLM_FALLBACK_API_KEY'), 'model' => env('LLM_FALLBACK_MODEL', 'meta-llama/llama-3.3-70b-instruct:free')];
        }
        return $out;
    }

    // Seconds to wait from a rate-limit message: "try again in 585ms", "12.5s" or "3m9.2s".
    public static function waitSeconds(string $msg)
    {
        if (!preg_match('/try again in (?:(\d+)m(?!s))?([\d.]+)(ms|s)\b/i', $msg, $w)) {
            return null;
        }
        return (int) $w[1] * 60 + (float) $w[2] / (strtolower($w[3]) === 'ms' ? 1000 : 1);
    }

    public static function available(): bool
    {
        return (bool) self::providers();
    }

    // Model prose as keyboard characters before anyone reads it: dashes, curly quotes, non-breaking hyphens
    // and the ellipsis character become their plain forms. The minus sign in figures is left alone.
    public static function tidy(string $s): string
    {
        // An em dash with spaces around it becomes a comma right after the word, never " , ".
        $t = preg_replace('/[ \t]*\x{2014}[ \t]*/u', ', ', $s);
        $s = $t !== null ? $t : str_replace("\u{2014}", ', ', $s);
        return trim(str_replace(
            ["\u{2013}", "\u{2010}", "\u{2011}", "\u{2212}", "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}", "\u{2026}"],
            ['-', '-', '-', '-', "'", "'", '"', '"', '...'],
            $s
        ));
    }

    public static function chat(array $messages, array $opt = []): array
    {
        $last = 'No language model configured';
        $errors = [];
        foreach (self::providers() as $p) {
            $body = [
                'model' => $p['model'],
                'messages' => $messages,
                'temperature' => isset($opt['temperature']) ? $opt['temperature'] : 0.2,
                'max_tokens' => isset($opt['max_tokens']) ? $opt['max_tokens'] : 700,
            ];
            // Reasoning models spend tokens thinking before they answer: give them room, keep the thinking short and out of the reply.
            if (stripos($p['model'], 'gpt-oss') !== false) {
                $body['max_tokens'] = max($body['max_tokens'], 4000);
                $body['reasoning_effort'] = 'low';
                $body['include_reasoning'] = false;
            }
            if (!empty($opt['json'])) {
                $body['response_format'] = ['type' => 'json_object'];
            }
            if (!empty($opt['tools'])) {
                $body['tools'] = $opt['tools'];
                $body['tool_choice'] = 'auto';
            }
            $r = Http::request('POST', $p['base'] . '/chat/completions', [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $p['key'],
            ], json_enc($body), 40);
            $j = json_decode($r['body'], true);
            // A per-minute token limit that clears within seconds: wait and try the same model again.
            // Background jobs (the AI trader) pass a longer max_wait and more retries.
            $maxWait = isset($opt['max_wait']) ? (float) $opt['max_wait'] : 15.0;
            $retries = isset($opt['retries']) ? (int) $opt['retries'] : 1;
            while ($retries-- > 0 && $r['status'] === 429 && ($wait = self::waitSeconds((string) dig($j, 'error.message'))) !== null && $wait <= $maxWait) {
                usleep((int) (($wait + 0.5) * 1e6));
                $r = Http::request('POST', $p['base'] . '/chat/completions', [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $p['key'],
                ], json_enc($body), 40);
                $j = json_decode($r['body'], true);
            }
            // Reasoning models now and then end a turn with an empty reply, or garble a tool name so the
            // provider rejects the call ("tool call validation failed"). One more try usually answers.
            $empty = $r['status'] === 200 && trim((string) dig($j, 'choices.0.message.content')) === '' && !dig($j, 'choices.0.message.tool_calls');
            $garbled = $r['status'] === 400 && stripos((string) dig($j, 'error.message'), 'tool call validation') !== false;
            if ($empty || $garbled) {
                $r = Http::request('POST', $p['base'] . '/chat/completions', [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $p['key'],
                ], json_enc($body), 40);
                $j = json_decode($r['body'], true);
            }
            $text = dig($j, 'choices.0.message.content');
            $calls = dig($j, 'choices.0.message.tool_calls');
            if ($r['status'] === 200 && is_array($calls) && $calls) {
                return ['ok' => true, 'text' => is_string($text) ? trim($text) : '', 'tool_calls' => $calls, 'message' => dig($j, 'choices.0.message'), 'model' => $p['model'], 'ms' => $r['ms']];
            }
            if ($r['status'] === 200 && is_string($text) && trim($text) !== '') {
                return ['ok' => true, 'text' => trim($text), 'tool_calls' => [], 'model' => $p['model'], 'ms' => $r['ms']];
            }
            $raw = (string) (dig($j, 'error.message') ?: ($r['error'] ?: ($r['status'] === 200 ? 'an empty reply (finish reason ' . dig($j, 'choices.0.finish_reason', 'unknown') . ')' : 'HTTP ' . $r['status'])));
            if ($r['status'] !== 200) {
                error_log('llm ' . $p['model'] . ' HTTP ' . $r['status'] . ': ' . mb_substr($raw, 0, 300));
            }
            $last = $p['model'] . ': ' . self::plainError((int) $r['status'], $raw);
            $errors[] = $last;
        }
        return ['ok' => false, 'error' => $errors ? implode(' | ', $errors) : $last];
    }

    // A provider's error in words a person can read. Reports show it, so account ids and links are left out;
    // the full text goes to the server log above.
    public static function plainError(int $status, string $raw): string
    {
        if ($status === 429) {
            return preg_match('/per day|TPD|RPD|daily/i', $raw) ? 'its free daily limit is used up, it resets within a day' : 'it is busy (rate limited), try again in a minute';
        }
        if ($status === 401 || $status === 403) {
            return 'the provider refused the key';
        }
        if ($status === 0) {
            return 'no answer from the provider';
        }
        if ($status >= 500) {
            return 'the provider had a server error';
        }
        $s = preg_replace(['/\borg_[A-Za-z0-9]+/', '#https?://\S+#', '/\s+/'], ['the account', '', ' '], $raw);
        return trim(mb_substr((string) $s, 0, 140));
    }
}
