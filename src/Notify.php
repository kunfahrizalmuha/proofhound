<?php
namespace Proofhound;

// Posts agent output to Telegram and Discord when they are configured.
class Notify
{
    public static function enabled(): array
    {
        return [
            'telegram' => (bool) (env('TELEGRAM_BOT_TOKEN') && env('TELEGRAM_CHAT_ID')),
            'discord' => (bool) env('DISCORD_WEBHOOK_URL'),
        ];
    }

    public static function send(string $title, string $body, string $url = ''): array
    {
        $sent = [];
        $text = $title . "\n\n" . mb_substr($body, 0, 1500) . ($url ? "\n\n" . $url : '') . "\n\nData by CoinGecko API";
        if (env('TELEGRAM_BOT_TOKEN') && env('TELEGRAM_CHAT_ID')) {
            $r = Http::request('POST', 'https://api.telegram.org/bot' . env('TELEGRAM_BOT_TOKEN') . '/sendMessage', ['Content-Type: application/json'], json_enc([
                'chat_id' => env('TELEGRAM_CHAT_ID'),
                'text' => $text,
                'disable_web_page_preview' => true,
            ]), 10);
            $sent['telegram'] = $r['status'] === 200;
        }
        if (env('DISCORD_WEBHOOK_URL')) {
            $r = Http::request('POST', env('DISCORD_WEBHOOK_URL'), ['Content-Type: application/json'], json_enc([
                'username' => 'Proofhound',
                'content' => mb_substr($text, 0, 1900),
                // Token names come from outside: "@everyone" in a name must not ping anyone.
                'allowed_mentions' => ['parse' => []],
            ]), 10);
            $sent['discord'] = $r['status'] >= 200 && $r['status'] < 300;
        }
        return $sent;
    }
}
