<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * إضافة إعدادات قالب الفاتورة المؤطرة. القالب معطّل افتراضياً فتبقى فواتير العملاء الحاليين كما هي،
     * ولا تُعدَّل قيمة أي إعداد موجود مسبقاً.
     */
    public function up(): void
    {
        foreach ($this->settings() as $setting) {
            Setting::withTrashed()->firstOrCreate(
                ['key' => $setting['key']],
                $setting + ['group' => 'printing']
            );
        }
    }

    /**
     * التراجع عن الإضافة وحذف سجلات القالب فقط نهائياً.
     */
    public function down(): void
    {
        Setting::withTrashed()
            ->whereIn('key', array_column($this->settings(), 'key'))
            ->get()
            ->each(fn (Setting $setting) => $setting->forceDelete());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function settings(): array
    {
        return [
            [
                'key' => 'print_bordered_invoice_enabled',
                'value' => false,
                'type' => 'boolean',
                'label' => 'تفعيل قالب الفاتورة المؤطرة',
                'description' => 'طباعة فاتورة المبيعات A4 / A5 بإطار ملوّن على شكل دفتر الفواتير. عند التعطيل تبقى الفاتورة بالشكل المعتاد.',
            ],
            [
                'key' => 'print_business_activity',
                'value' => null,
                'type' => 'string',
                'label' => 'وصف النشاط (القالب المؤطر)',
                'description' => 'سطر يظهر أسفل اسم المنشأة. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_manager_line',
                'value' => null,
                'type' => 'string',
                'label' => 'سطر الإدارة (القالب المؤطر)',
                'description' => 'يُطبع كما تكتبه، مثال: إدارة : اسم المدير. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_payment_line',
                'value' => null,
                'type' => 'string',
                'label' => 'سطر بيانات الدفع (القالب المؤطر)',
                'description' => 'يُطبع كما تكتبه، مثال: رقم بنكك : 0000000. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_primary_color',
                'value' => '#f97316',
                'type' => 'color',
                'label' => 'اللون الأساسي (القالب المؤطر)',
                'description' => 'لون خلفية الإطار الخارجي للفاتورة.',
            ],
            [
                'key' => 'print_secondary_color',
                'value' => '#334155',
                'type' => 'color',
                'label' => 'اللون الثانوي (القالب المؤطر)',
                'description' => 'لون حدود البطاقات وشريط عنوان الفاتورة.',
            ],
            [
                'key' => 'print_amount_in_words',
                'value' => true,
                'type' => 'boolean',
                'label' => 'إظهار الجملة كتابةً (القالب المؤطر)',
                'description' => 'طباعة إجمالي الفاتورة بالكلمات بجانب المبلغ.',
            ],
        ];
    }
};
