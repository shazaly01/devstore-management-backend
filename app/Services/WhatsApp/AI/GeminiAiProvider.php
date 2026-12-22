<?php

namespace App\Services\WhatsApp\AI;

use App\Services\WhatsApp\AI\Contracts\WhatsAppAiProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiAiProvider implements WhatsAppAiProviderInterface
{
    public const API_REVISION = '2026-05-20';

    public function getName(): string
    {
        return 'gemini';
    }

    public function supportsMedia(): bool
    {
        return true;
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.gemini.key', '')) !== '';
    }

    public function parse(
        string $systemPrompt,
        string $userPayload,
        ?array $media = null,
        int $maxTokens = 2500
    ): ?array {
        $apiKey   = trim((string) config('services.gemini.key', ''));
        $model    = trim((string) config('services.gemini.model', 'gemini-3.5-flash-lite'));
        $endpoint = trim((string) config('services.gemini.url', 'https://generativelanguage.googleapis.com/v1beta/interactions'));

        if ($apiKey === '') {
            Log::warning('⚠️ [WA-AI][Gemini] مفتاح GEMINI_API_KEY غير مهيأ.');
            return null;
        }

        $inputParts = [
            ['type' => 'text', 'text' => $userPayload],
        ];

        if ($media !== null) {
            $mediaPart = $this->buildMediaInputPart($media);
            if ($mediaPart === null) {
                Log::warning('⚠️ [WA-AI][Gemini] تعذر تجهيز محتوى الوسائط للطلب', [
                    'category'  => $media['category'] ?? null,
                    'mime_type' => $media['mime_type'] ?? null,
                ]);
                return null;
            }
            $inputParts[] = $mediaPart;
        }

        $effectiveMaxTokens = max($maxTokens, $media !== null ? 4096 : 2048);

        $payload = [
            'model'              => $model !== '' ? $model : 'gemini-3.5-flash-lite',
            'system_instruction' => $systemPrompt,
            'input'              => $inputParts,
            'generation_config'  => [
                'thinking_level'    => 'low',
                'max_output_tokens' => $effectiveMaxTokens,
            ],
            'response_format'    => [
                'type'      => 'text',
                'mime_type' => 'application/json',
                'schema'    => $this->getIntentJsonSchema(),
            ],
        ];

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type'   => 'application/json',
                'Api-Revision'   => self::API_REVISION,
            ])->timeout(30)->post($endpoint, $payload);

            if (!$response->successful()) {
                Log::error('❌ [WA-AI][Gemini] فشل استجابة Gemini Interactions API', [
                    'status' => $response->status(),
                    'model'  => $payload['model'],
                    'body'   => mb_substr($response->body(), 0, 500),
                ]);
                return null;
            }

            $rawText = $this->extractOutputText($response->json());

            return $this->decodeJsonContent($rawText);
        } catch (Throwable $e) {
            Log::error('❌ [WA-AI][Gemini] استثناء أثناء الاتصال بـ Gemini API', [
                'model' => $payload['model'],
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * تجهيز جزء الوسائط بصيغة Interactions API مع تنظيف الـ mime_type (مثل إزالة ; codecs=opus).
     *
     * @param  array{path?: string, mime_type: string, category: string, filename?: string, contents?: string}  $media
     * @return array<string, string>|null
     */
    protected function buildMediaInputPart(array $media): ?array
    {
        $bytes = null;

        if (isset($media['contents']) && is_string($media['contents']) && $media['contents'] !== '') {
            $bytes = $media['contents'];
        } elseif (!empty($media['path']) && is_file($media['path']) && is_readable($media['path'])) {
            $read = file_get_contents($media['path']);
            $bytes = $read === false ? null : $read;
        }

        if ($bytes === null || $bytes === '') {
            return null;
        }

        $cleanMime = $this->cleanMimeType((string) ($media['mime_type'] ?? ''));
        $partType  = $this->resolvePartType((string) ($media['category'] ?? ''), $cleanMime);

        if ($partType === null || $cleanMime === '') {
            return null;
        }

        return [
            'type'      => $partType,
            'data'      => base64_encode($bytes),
            'mime_type' => $cleanMime,
        ];
    }

    protected function cleanMimeType(string $rawMime): string
    {
        $base = strtolower(trim((string) strtok($rawMime, ';')));

        return match ($base) {
            'audio/opus'                 => 'audio/ogg',
            'audio/mpeg'                 => 'audio/mp3',
            'audio/x-wav'                => 'audio/wav',
            'audio/mp4', 'audio/x-m4a'   => 'audio/aac',
            'image/jpg'                  => 'image/jpeg',
            default                      => $base,
        };
    }

    protected function resolvePartType(string $category, string $cleanMime): ?string
    {
        if ($category === 'audio' || str_starts_with($cleanMime, 'audio/')) {
            return 'audio';
        }

        if ($category === 'image' || str_starts_with($cleanMime, 'image/')) {
            return 'image';
        }

        if ($cleanMime === 'application/pdf') {
            return 'document';
        }

        return null;
    }

    /**
     * استخراج النص من استجابة Interactions API (يدعم steps/model_output وoutput_text وoutputs).
     *
     * @param  mixed  $responseJson
     */
    protected function extractOutputText(mixed $responseJson): string
    {
        if (!is_array($responseJson)) {
            return '';
        }

        if (isset($responseJson['output_text']) && is_string($responseJson['output_text'])) {
            return $responseJson['output_text'];
        }

        // صيغة Api-Revision: 2026-05-20 الفعلية: steps[].type === "model_output" -> content[].text
        $steps = $responseJson['steps'] ?? [];
        if (is_array($steps)) {
            $stepTexts = [];
            foreach ($steps as $step) {
                if (!is_array($step) || ($step['type'] ?? '') !== 'model_output') {
                    continue;
                }
                $contents = $step['content'] ?? [];
                if (!is_array($contents)) {
                    continue;
                }
                foreach ($contents as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'text' && isset($part['text']) && is_string($part['text'])) {
                        $stepTexts[] = $part['text'];
                    }
                }
            }
            if (!empty($stepTexts)) {
                return implode("\n", $stepTexts);
            }
        }

        $outputs = $responseJson['outputs'] ?? [];
        if (is_array($outputs)) {
            $texts = [];
            foreach ($outputs as $output) {
                if (is_array($output) && ($output['type'] ?? '') === 'text' && isset($output['text']) && is_string($output['text'])) {
                    $texts[] = $output['text'];
                }
            }
            if (!empty($texts)) {
                return implode("\n", $texts);
            }
        }

        return '';
    }

    /**
     * مخطط JSON موحد للنيات متوافق 100% مع IntentParsingService والـ Handlers.
     *
     * @return array<string, mixed>
     */
    protected function getIntentJsonSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'intent' => [
                    'type' => 'string',
                    'enum' => [
                        'sales_report',
                        'liquidity_summary',
                        'expenses_summary',
                        'top_creditors',
                        'top_debtors',
                        'party_balance',
                        'item_stock',
                        'rep_item_inquiry',
                        'batch_report',
                        'low_stock',
                        'latest_invoice',
                        'rep_customers',
                        'rep_statement',
                        'create_sale_draft',
                        'create_purchase_draft',
                        'create_draft_ambiguous',
                        'create_item_draft',
                        'draft_session_confirm',
                        'draft_session_cancel',
                        'draft_session_edit',
                        'draft_session_remove',
                        'draft_session_update',
                        'help_menu',
                        'small_talk',
                        'unknown',
                    ],
                ],
                'cost_center' => [
                    'type' => ['string', 'null'],
                ],
                'period' => [
                    'type' => ['string', 'null'],
                ],
                'date' => [
                    'type' => ['string', 'null'],
                ],
                'item_name' => [
                    'type' => ['string', 'null'],
                ],
                'batch_number' => [
                    'type' => ['string', 'null'],
                ],
                'batch_filter' => [
                    'type' => ['string', 'null'],
                ],
                'warning_days' => [
                    'type' => ['integer', 'null'],
                ],
                'rep_name' => [
                    'type' => ['string', 'null'],
                ],
                'rep_section' => [
                    'type' => ['string', 'null'],
                ],
                'party_name' => [
                    'type' => ['string', 'null'],
                ],
                'party_type' => [
                    'type' => 'string',
                    'enum' => ['customer', 'supplier', 'all'],
                ],
                'customer_name' => [
                    'type' => ['string', 'null'],
                ],
                'supplier_name' => [
                    'type' => ['string', 'null'],
                ],
                'currency_code' => [
                    'type' => ['string', 'null'],
                ],
                'category_name' => [
                    'type' => ['string', 'null'],
                ],
                'barcode' => [
                    'type' => ['string', 'null'],
                ],
                'unit_name' => [
                    'type' => ['string', 'null'],
                ],
                'cost' => [
                    'type' => ['number', 'null'],
                ],
                'selling_price' => [
                    'type' => ['number', 'null'],
                ],
                'expiry_date' => [
                    'type' => ['string', 'null'],
                ],
                'item_type' => [
                    'type' => ['string', 'null'],
                ],
                'payment_type' => [
                    'type' => ['string', 'null'],
                ],
                'transcript' => [
                    'type' => ['string', 'null'],
                ],
                'target_item' => [
                    'type' => ['string', 'null'],
                ],
                'target_qty' => [
                    'type' => ['number', 'null'],
                ],
                'clarify_question' => [
                    'type' => ['string', 'null'],
                ],
                'edits' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'action'       => [
                                'type' => 'string',
                                'enum' => ['remove', 'replace', 'update_qty'],
                            ],
                            'target'       => ['type' => 'string'],
                            'new_name'     => ['type' => ['string', 'null']],
                            'new_alt_name' => ['type' => ['string', 'null']],
                            'new_qty'      => ['type' => ['number', 'null']],
                            'new_unit'     => ['type' => ['string', 'null']],
                        ],
                        'required' => ['action', 'target'],
                    ],
                ],
                'items' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'name'         => ['type' => 'string'],
                            'alt_name'     => ['type' => ['string', 'null']],
                            'qty'          => ['type' => 'number'],
                            'unit'         => ['type' => ['string', 'null']],
                            'unit_cost'    => ['type' => ['number', 'null']],
                            'batch_number' => ['type' => ['string', 'null']],
                            'expiry_date'  => ['type' => ['string', 'null']],
                        ],
                        'required' => ['name', 'qty'],
                    ],
                ],
            ],
            'required' => ['intent'],
        ];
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
