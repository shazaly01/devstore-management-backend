<?php

namespace App\Services\WhatsApp;

use App\Models\User;

/**
 * شخصية ردود الواتساب: صياغات ودّية بلهجة سودانية خفيفة مع تنويع ثابت (غير عشوائي) لكل رسالة.
 */
class WhatsAppPersonaService
{
    /**
     * كلمات الموافقة الموحدة (أوامر التأكيد في الجلسة والإجراءات المعلقة).
     */
    public const CONFIRM_PATTERN = '/^(تأكيد|تاكيد|أكد|اكد|نعم|ايوه|أيوه|ايوا|أيوا|اي|أي|موافق|اعتماد|اعتمد|حفظ|احفظ|تم|تمام|ماشي|أكيد|اكيد|انتهيت|خلاص|اوك|أوك|yes|ok|okay|confirm|save)$/iu';

    /**
     * كلمات الإلغاء الموحدة.
     */
    public const CANCEL_PATTERN = '/^(إلغاء|الغاء|الغي|ألغي|تراجع|لا|لأ|كنسل|cancel|no)$/iu';

    /**
     * اختيار صياغة ثابتة من مجموعة بدائل حسب بذرة (رقم الرسالة أو نصها) لتنويع الرد دون عشوائية.
     *
     * @param  array<int, string>  $options
     */
    public function pick(array $options, string $seed = ''): string
    {
        $options = array_values($options);
        if (empty($options)) {
            return '';
        }

        $index = $seed === '' ? 0 : (int) (crc32($seed) % count($options));

        return $options[$index];
    }

    /**
     * الاسم الأول للمستخدم للمخاطبة الودية.
     */
    public function firstName(?User $user): string
    {
        $full = trim((string) ($user?->full_name ?? ''));
        if ($full === '') {
            return '';
        }

        $parts = preg_split('/\s+/u', $full) ?: [];

        return (string) ($parts[0] ?? '');
    }

    /**
     * لاحقة النداء " يا أحمد" أو فارغة عند عدم معرفة الاسم.
     */
    public function vocative(?User $user): string
    {
        $name = $this->firstName($user);

        return $name !== '' ? " يا {$name}" : '';
    }

    /**
     * تصنيف رسائل المجاملة القصيرة (0 توكن). يعيد null إذا لم تكن مجاملة.
     */
    public function detectSmallTalk(string $text): ?string
    {
        $clean = trim((string) preg_replace('/[\s!.،,؟?]+/u', ' ', $text));
        $clean = trim(str_replace(['أ', 'إ', 'آ'], 'ا', $clean));

        return match (true) {
            (bool) preg_match('/^(السلام عليكم|سلام عليكم|السلام عليكم ورحمه الله|السلام عليكم ورحمة الله|السلام عليكم ورحمه الله وبركاته|السلام عليكم ورحمة الله وبركاته|سلام)$/u', $clean) => 'salam',
            (bool) preg_match('/^(صباح الخير|صباح النور|صباحو|صباح الفل)$/u', $clean) => 'morning',
            (bool) preg_match('/^(مساء الخير|مساء النور|مساء الفل)$/u', $clean) => 'evening',
            (bool) preg_match('/^(مرحبا|مرحبتين|هلا|هلا والله|اهلا|اهلين|هاي|hi|hello)$/iu', $clean) => 'hello',
            (bool) preg_match('/^(كيفك|كيف الحال|كيف حالك|ازيك|إزيك|كيفنك|عامل كيف|عاملة كيف|اخبارك شنو|اخبارك)$/u', $clean) => 'how_are_you',
            (bool) preg_match('/^(شكرا|شكرا ليك|شكرا جزيلا|شكرا كتير|تسلم|تسلمي|تسلم يا غالي|مشكور|مشكورة|يعطيك العافية|الله يعطيك العافية|جزاك الله خير|thanks|thank you)$/iu', $clean) => 'thanks',
            (bool) preg_match('/^(مع السلامة|باي|في امان الله|bye)$/iu', $clean) => 'bye',
            (bool) preg_match('/^(تمام|ماشي|اوك|ok|okay|تمام شكرا|تمام تسلم|خلاص تمام|👍|👌)$/iu', $clean) => 'ok',
            (bool) preg_match('/^(منو معاي|من انت|انت منو|مين معاي|انت شنو)$/u', $clean) => 'who',
            default => null,
        };
    }

    /**
     * رد المجاملة المناسب بلهجة سودانية خفيفة.
     */
    public function smallTalkReply(string $kind, ?User $user, string $seed = ''): string
    {
        $v = $this->vocative($user);

        $offer = $this->pick([
            'أخدمك بشنو؟',
            'أقدر أساعدك في شنو؟',
            'قول لي الدايرو وأنا حاضر 👌',
        ], $seed);

        return match ($kind) {
            'salam'       => "وعليكم السلام ورحمة الله{$v} 👋\n{$offer}",
            'morning'     => "صباح النور{$v} ☀️\n{$offer}",
            'evening'     => "مساء النور{$v} 🌙\n{$offer}",
            'hello'       => "أهلاً وسهلاً{$v} 👋\n{$offer}",
            'how_are_you' => "الحمد لله بخير{$v} 🙏\n{$offer}",
            'thanks'      => $this->pick([
                "العفو{$v} 🌹 أنا موجود أي وقت.",
                "ولا يهمك{$v} 🌹 أي وقت.",
                "تسلم{$v} 🌹 لو احتجت أي حاجة رسّل لي.",
            ], $seed),
            'bye'         => "مع السلامة{$v} 👋 في أمان الله.",
            'ok'          => "تمام{$v} 👌 لو احتجت أي حاجة رسّل لي.",
            'who'         => "أنا مساعد النظام في الواتساب 🤖\nبجيب ليك التقارير وبجهّز مسودات الفواتير من النص أو الصوت أو الصورة.\n{$offer}",
            default       => $offer,
        };
    }

    /**
     * تحية حسب وقت اليوم لبداية الرسائل الترحيبية.
     */
    public function timeGreeting(?User $user): string
    {
        $hour = (int) now()->format('G');
        $v    = $this->vocative($user);

        return $hour < 12 ? "صباح الخير{$v} ☀️" : "مساء الخير{$v} 🌙";
    }

    /**
     * رمز مرجعي قصير للأخطاء يُطبع في السجل ويُعطى للمستخدم لإبلاغ الإدارة.
     */
    public function errorReference(): string
    {
        return 'E-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }

    /**
     * رد ودّي عند فشل الحفظ بدون كشف تفاصيل تقنية.
     */
    public function saveFailedReply(string $reference): string
    {
        return "⚠️ معليش، حصلت مشكلة وما اتحفظ أي شي.\n"
            . "جرّب تاني بعد شوية، ولو اتكررت كلّم الإدارة وأديهم الرمز: `{$reference}`";
    }

    /**
     * رد ودّي عند خطأ عام في المعالجة.
     */
    public function genericFailureReply(): string
    {
        return "⚠️ معليش، حصل عطل مؤقت وما قدرت أكمّل طلبك.\nجرّب تاني بعد شوية 🙏";
    }

    /**
     * رد عدم الفهم المختصر مع أمثلة قليلة (بدل القائمة الكاملة).
     *
     * @param  array<int, string>  $examples
     */
    public function notUnderstoodReply(array $examples, string $seed = ''): string
    {
        $lead = $this->pick([
            'ما فهمت قصدك تماماً 🤔',
            'معليش، ما وصلني طلبك بوضوح 🤔',
            'ما قدرت أفهم الطلب ده 🤔',
        ], $seed);

        $lines = [$lead];
        if (!empty($examples)) {
            $lines[] = 'جرّب مثلاً: ' . implode(' · ', array_slice($examples, 0, 3));
        }
        $lines[] = 'أو رسّل *الأوامر* عشان تشوف كل الحاجات المتاحة ليك.';

        return implode("\n", $lines);
    }

    public function isConfirmWord(string $text): bool
    {
        return (bool) preg_match(self::CONFIRM_PATTERN, $this->normalizeCommand($text));
    }

    public function isCancelWord(string $text): bool
    {
        return (bool) preg_match(self::CANCEL_PATTERN, $this->normalizeCommand($text));
    }

    protected function normalizeCommand(string $text): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));

        return trim((string) preg_replace('/[!.،,]+$/u', '', $clean));
    }
}
