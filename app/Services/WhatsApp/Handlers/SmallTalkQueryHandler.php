<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppPersonaService;
use Illuminate\Support\Facades\Cache;

/**
 * الرد على التحيات والشكر والمجاملات برد إنساني قصير بدل قائمة الأوامر الكاملة.
 * أمثلة الأوامر المختصرة تظهر مع أول تحية في اليوم فقط.
 */
class SmallTalkQueryHandler implements QueryHandlerInterface
{
    /**
     * أنواع المجاملات التي تُعتبر بداية محادثة (تُرفق بها الأمثلة أول مرة في اليوم).
     *
     * @var array<int, string>
     */
    protected const OPENING_KINDS = ['salam', 'morning', 'evening', 'hello', 'how_are_you', 'who'];

    public function __construct(
        protected WhatsAppPersonaService $persona,
        protected HelpQueryHandler $help
    ) {}

    public function getIntentName(): string
    {
        return 'small_talk';
    }

    public function getDescription(): string
    {
        return 'الرد الودّي على التحيات والشكر والمجاملات.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user    = $parsedIntent['user'] ?? null;
        $raw     = (string) ($parsedIntent['raw_message'] ?? '');
        $phone   = (string) ($parsedIntent['sender_phone'] ?? '');
        $kind    = (string) ($parsedIntent['small_talk_kind'] ?? '');
        $kind    = $kind !== '' ? $kind : ($this->persona->detectSmallTalk($raw) ?? 'hello');
        $seed    = $raw . '|' . now()->format('Y-m-d H');

        $reply = $this->persona->smallTalkReply($kind, $user, $seed);

        if (in_array($kind, self::OPENING_KINDS, true) && $this->isFirstGreetingToday($phone)) {
            $examples = $this->help->compactExamples($user);
            if (!empty($examples)) {
                $reply .= "\n\nمثلاً: " . implode(' · ', $examples)
                    . "\nوللقائمة الكاملة رسّل *الأوامر*";
            }
        }

        return $reply;
    }

    protected function isFirstGreetingToday(string $phone): bool
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $phone);
        if ($digits === '') {
            return true;
        }

        $secondsLeft = max(60, now()->endOfDay()->diffInSeconds(now(), true));

        return Cache::add('wa_greeted:' . $digits . ':' . now()->format('Y-m-d'), true, (int) $secondsLeft);
    }
}
