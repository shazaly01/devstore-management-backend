<?php

namespace App\Services\WhatsAppGateway\DTOs;

final class IncomingWhatsAppMessage
{
    public function __construct(
        public readonly string $messageId,
        public readonly string $rawFrom,
        public readonly string $replyTo,
        public readonly ?string $phoneHint,
        public readonly ?string $lid,
        public readonly string $text,
        public readonly bool $isGroup = false,
        public readonly bool $fromMe = false,
    ) {}
}
