<?php

namespace App\Services\Telegram;

use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramClient
{
    private string $baseUrl;

    private string $token;

    public function __construct(?string $botToken = null)
    {
        $this->token = (string) ($botToken ?? config('services.telegram.bot_token'));
        $this->baseUrl = "https://api.telegram.org/bot{$this->token}";
    }

    /**
     * @return array{ok: bool, message_id: int|null, error: string|null, uncertain?: bool}
     */
    public function sendMessage(string $chatId, string $text, array $options = []): array
    {
        try {
            $response = Http::asJson()->post("{$this->baseUrl}/sendMessage", array_merge($options, [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
            ]));

            if ($response->successful() && $response->json('ok')) {
                return [
                    'ok' => true,
                    'message_id' => $response->json('result.message_id'),
                    'error' => null,
                ];
            }

            Log::warning('Telegram sendMessage failed', ['response' => $response->json()]);

            return [
                'ok' => false, 'message_id' => null,
                'error' => $response->json('description', 'unknown error'),
                'uncertain' => $response->json('ok') !== false,
            ];
        } catch (\Throwable $e) {
            // Transport errors can include the bot token in the URL. A timeout
            // also does not tell us whether Telegram accepted the message.
            Log::error('Telegram sendMessage exception', ['type' => $e::class]);

            $cause = $e->getPrevious() ?? $e;
            $errno = $cause instanceof ConnectException ? ($cause->getHandlerContext()['errno'] ?? null) : null;
            // cURL could not resolve or connect to the host. No request was sent.
            $notConnected = in_array($errno, [6, 7], true);

            return [
                'ok' => false, 'message_id' => null,
                'error' => $notConnected ? 'Could not connect to Telegram' : 'Telegram delivery unconfirmed',
                'uncertain' => ! $notConnected,
            ];
        }
    }

    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null): void
    {
        $payload = ['callback_query_id' => $callbackQueryId];

        if ($text !== null) {
            $payload['text'] = $text;
        }

        try {
            Http::asJson()->post("{$this->baseUrl}/answerCallbackQuery", $payload);
        } catch (\Throwable $e) {
            Log::warning('Telegram answerCallbackQuery exception', ['message' => $e->getMessage()]);
        }
    }

    public function isChatAdmin(string $chatId, int|string $userId): bool
    {
        $configuredAdminIds = array_map('strval', config('services.telegram.admin_ids', []));

        if (in_array((string) $userId, $configuredAdminIds, true)) {
            return true;
        }

        try {
            $response = Http::get("{$this->baseUrl}/getChatMember", [
                'chat_id' => $chatId,
                'user_id' => $userId,
            ]);

            return $response->successful()
                && $response->json('ok')
                && in_array($response->json('result.status'), ['creator', 'administrator'], true);
        } catch (\Throwable $e) {
            Log::warning('Telegram getChatMember exception', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Best-effort download of the user's current Telegram profile photo (its
     * largest available size) as raw image bytes. Returns null if the user has
     * no photo, has it hidden by privacy settings, or any API call fails —
     * never throws, so callers can treat it as an optional enhancement.
     */
    public function fetchUserProfilePhoto(int|string $userId): ?string
    {
        try {
            $photos = Http::get("{$this->baseUrl}/getUserProfilePhotos", [
                'user_id' => $userId,
                'limit' => 1,
            ]);

            // result.photos is a list of photos, each a list of size variants
            // ordered small→large. Take the first (current) photo, largest size.
            $sizes = $photos->json('result.photos.0');

            if (! is_array($sizes) || $sizes === []) {
                return null;
            }

            $fileId = end($sizes)['file_id'] ?? null;

            if (! $fileId) {
                return null;
            }

            $filePath = Http::get("{$this->baseUrl}/getFile", ['file_id' => $fileId])
                ->json('result.file_path');

            if (! $filePath) {
                return null;
            }

            $download = Http::get("https://api.telegram.org/file/bot{$this->token}/{$filePath}");

            return $download->successful() ? $download->body() : null;
        } catch (\Throwable $e) {
            Log::warning('Telegram profile photo fetch failed', ['message' => $e->getMessage()]);

            return null;
        }
    }
}
