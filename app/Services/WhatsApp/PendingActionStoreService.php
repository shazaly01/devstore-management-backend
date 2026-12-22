<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;

class PendingActionStoreService
{
    public const TTL_SECONDS = 300; // 5 دقائق

    public function put(string $senderPhone, array $action): void
    {
        Cache::put($this->cacheKey($senderPhone), $action, self::TTL_SECONDS);
    }

    public function has(string $senderPhone): bool
    {
        return Cache::has($this->cacheKey($senderPhone));
    }

    public function get(string $senderPhone): ?array
    {
        $action = Cache::get($this->cacheKey($senderPhone));

        return is_array($action) ? $action : null;
    }

    public function pull(string $senderPhone): ?array
    {
        $action = Cache::pull($this->cacheKey($senderPhone));

        return is_array($action) ? $action : null;
    }

    public function forget(string $senderPhone): void
    {
        Cache::forget($this->cacheKey($senderPhone));
    }

    public function isConfirmCommand(string $text): bool
    {
        return app(WhatsAppPersonaService::class)->isConfirmWord($this->normalizeCommand($text));
    }

    public function isCancelCommand(string $text): bool
    {
        return app(WhatsAppPersonaService::class)->isCancelWord($this->normalizeCommand($text));
    }

    protected function normalizeCommand(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    protected function cacheKey(string $senderPhone): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $senderPhone);

        return 'wa_pending_action:' . ($digits !== '' ? $digits : md5($senderPhone));
    }
}
