<?php

namespace App\Services\WhatsApp\AI;

use App\Services\WhatsApp\AI\Contracts\WhatsAppAiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeepSeekAiProvider implements WhatsAppAiProviderInterface
{
    public function getName(): string
    {
        return 'deepseek';
    }

    public function supportsMedia(): bool
    {
        return false;
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.deepseek.key', '')) !== '';
    }

    public function parse(
        string $systemPrompt,
        string $userPayload,
        ?array $media = null,
        int $maxTokens = 900
    ): ?array {
        if ($media !== null) {
            return null;
        }

        $apiKey  = trim((string) config('services.deepseek.key', ''));
        $baseUrl = (string) config('services.deepseek.url', 'https://api.deepseek.com');

        if ($apiKey === '') {
            Log::warning('⚠️ [WA-AI][DeepSeek] مفتاح DEEPSEEK_API_KEY غير مهيأ.');
            return null;
        }

        $endpoint = str_contains($baseUrl, 'chat/completions')
            ? $baseUrl
            : rtrim($baseUrl, '/') . '/chat/completions';

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type'  => 'application/json',
            ])->timeout(20)->post($endpoint, [
                'model'           => 'deepseek-chat',
                'messages'        => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPayload],
                ],
                'temperature'     => 0.0,
                'max_tokens'      => $maxTokens,
                'response_format' => ['type' => 'json_object'],
            ]);

            if (!$response->successful()) {
                Log::error('❌ [WA-AI][DeepSeek] فشل استجابة DeepSeek API', [
                    'status' => $response->status(),
                    'body'   => mb_substr($response->body(), 0, 500),
                ]);
                return null;
            }

            $content = (string) ($response->json('choices.0.message.content') ?? '');

            return $this->decodeJsonContent($content);
        } catch (Throwable $e) {
            Log::error('❌ [WA-AI][DeepSeek] استثناء أثناء الاتصال بـ DeepSeek', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function decodeJsonContent(string $content): ?array
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '```')) {
            $trimmed = (string) preg_replace('/^```(?:json)?\s*|\s*```$/iu', '', $trimmed);
        }

        $decoded = json_decode(trim($trimmed), true);

        return is_array($decoded) ? $decoded : null;
    }
}
