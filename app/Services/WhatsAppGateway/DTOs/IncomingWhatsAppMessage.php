<?php

namespace App\Services\WhatsAppGateway\DTOs;

final class IncomingWhatsAppMessage
{
    /**
     * @param  array{
     *     category: string,
     *     mime_type: string,
     *     filename?: string,
     *     size?: int,
     *     inline_contents?: string,
     *     source?: array<string, mixed>,
     *     rejected_reason?: string
     * }|null  $media
     */
    public function __construct(
        public readonly string $messageId,
        public readonly string $rawFrom,
        public readonly string $replyTo,
        public readonly ?string $phoneHint,
        public readonly ?string $lid,
        public readonly string $text,
        public readonly bool $isGroup = false,
        public readonly bool $fromMe = false,
        public readonly ?array $media = null,
    ) {}
}
