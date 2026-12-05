<?php

namespace App\Services\Alerts;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * The platform's Telegram bot: one bot for every shop, each shop's people link
 * their chat to it from the counter. Without a token it stays quiet.
 */
class TelegramClient
{
    public function enabled(): bool
    {
        return filled(config('services.telegram.token')) && filled(config('services.telegram.username'));
    }

    /**
     * Link that opens the bot in Telegram with a start code.
     */
    public function startLink(string $code): string
    {
        return 'https://t.me/'.config('services.telegram.username').'?start='.$code;
    }

    /**
     * Send a message; a failure is logged, never thrown (an alert must not break anything else).
     */
    public function send(int|string $chatId, string $text): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        try {
            $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => true]);

            return true;
        } catch (ConnectionException|RequestException $e) {
            logger()->warning('Telegram message not sent', ['chat_id' => $chatId, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Messages people sent to the bot since the last call.
     *
     * @return list<array<string, mixed>>
     */
    public function updates(int $offset): array
    {
        return $this->call('getUpdates', ['offset' => $offset, 'timeout' => 0, 'allowed_updates' => ['message']])['result'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws ConnectionException|RequestException
     */
    private function call(string $method, array $params): array
    {
        return Http::timeout(10)
            ->post('https://api.telegram.org/bot'.config('services.telegram.token').'/'.$method, $params)
            ->throw()
            ->json();
    }
}
