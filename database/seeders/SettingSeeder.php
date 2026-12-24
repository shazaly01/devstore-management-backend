<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;

class SettingSeeder extends Seeder
{
    /**
     * تشغيل بذور الإعدادات الافتراضية للنظام.
     */
    public function run(): void
    {
        $settings = [
            // -------------------------------------------------------------
            // 1. الإعدادات العامة وبيانات المنشأة (General Information)
            // -------------------------------------------------------------
            [
                'key' => 'company_name',
                'value' => 'مؤسسة باندا التجارية',
                'group' => 'general',
                'type' => 'string',
                'label' => 'اسم المنشأة / الشركة',
                'description' => 'الاسم التجاري الذي يظهر في الفواتير والترويسة والتقارير.',
            ],
            [
                'key' => 'company_logo',
                'value' => null,
                'group' => 'general',
                'type' => 'image',
                'label' => 'شعار المنشأة / الشركة',
                'description' => 'الشعار الرسمي للمنشأة الذي يظهر في ترويسة الفواتير والتقارير المطبوعة (PNG, JPG, WEBP).',
            ],
            [
                'key' => 'company_phones',
                'value' => ['0123456789'],
                'group' => 'general',
                'type' => 'json',
                'label' => 'أرقام هواتف التواصل',
                'description' => 'قائمة أرقام الهواتف التابعة للمنشأة والمطبوعة على الفاتورة.',
            ],
            [
                'key' => 'company_address',
                'value' => 'السودان - الخرطوم',
                'group' => 'general',
                'type' => 'string',
                'label' => 'عنوان المنشأة',
                'description' => 'العنوان الفعلي للمقر الرئيسي أو المعرض.',
            ],
            [
                'key' => 'company_tax_number',
                'value' => null,
                'group' => 'general',
                'type' => 'string',
                'label' => 'الرقم الضريبي / السجل التجاري',
                'description' => 'الرقم التعريفي الضريبي أو رقم السجل للمنشأة.',
            ],

            // -------------------------------------------------------------
            // 2. إعدادات نقطة البيع والكاشير (POS & Cashier Controls)
            // -------------------------------------------------------------
            [
                'key' => 'pos_allow_negative_sale',
                'value' => false,
                'group' => 'pos',
                'type' => 'boolean',
                'label' => 'السماح بالبيع بالسالب',
                'description' => 'إتاحة إتمام فاتورة البيع حتى وإن كانت الكمية غير متوفرة في المخزن.',
            ],
            [
                'key' => 'pos_warn_low_stock',
                'value' => true,
                'group' => 'pos',
                'type' => 'boolean',
                'label' => 'تنبيه وصول حد الطلب',
                'description' => 'إظهار تنبيه للكاشير عند وصول الصنف إلى حد إعادة الطلب.',
            ],
            [
                'key' => 'pos_allow_custom_discount',
                'value' => true,
                'group' => 'pos',
                'type' => 'boolean',
                'label' => 'السماح بتعديل الخصم يدوياً',
                'description' => 'تمكين الكاشير من إدخال نسبة أو قيمة خصم أثناء البيع.',
            ],

            // -------------------------------------------------------------
            // 3. إعدادات طباعة وتصميم الفاتورة (Printing & Invoice Layout)
            // -------------------------------------------------------------
            [
                'key' => 'print_invoice_footer_text',
                'value' => 'شكراً لتعاملكم معنا، البضاعة المباعة ترد وتستبدل خلال 3 أيام بموجب الفاتورة.',
                'group' => 'printing',
                'type' => 'string',
                'label' => 'تذييل الفاتورة المطبوعة',
                'description' => 'ملاحظات أو سياسة الاسترجاع المطبوعة أسفل الفاتورة.',
            ],
            [
                'key' => 'print_show_tax_number',
                'value' => false,
                'group' => 'printing',
                'type' => 'boolean',
                'label' => 'إظهار الرقم الضريبي في الفاتورة',
                'description' => 'طباعة الرقم الضريبي في ترويسة فاتورة الكاشير.',
            ],
            [
                'key' => 'print_show_phone',
                'value' => true,
                'group' => 'printing',
                'type' => 'boolean',
                'label' => 'إظهار أرقام الهواتف في الفاتورة',
                'description' => 'طباعة أرقام هواتف المنشأة في الفاتورة.',
            ],
            [
                'key' => 'print_receipt_width',
                'value' => 80,
                'group' => 'printing',
                'type' => 'integer',
                'label' => 'عرض ورق الطباعة الحرارية (ملم)',
                'description' => 'مقاس ورق طابعة الإيصالات الحرارية (غالباً 80 أو 57 ملم).',
            ],
            [
                'key' => 'print_bordered_invoice_enabled',
                'value' => false,
                'group' => 'printing',
                'type' => 'boolean',
                'label' => 'تفعيل قالب الفاتورة المؤطرة',
                'description' => 'طباعة فاتورة المبيعات A4 / A5 بإطار ملوّن على شكل دفتر الفواتير. عند التعطيل تبقى الفاتورة بالشكل المعتاد.',
            ],
            [
                'key' => 'print_business_activity',
                'value' => null,
                'group' => 'printing',
                'type' => 'string',
                'label' => 'وصف النشاط (القالب المؤطر)',
                'description' => 'سطر يظهر أسفل اسم المنشأة. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_manager_line',
                'value' => null,
                'group' => 'printing',
                'type' => 'string',
                'label' => 'سطر الإدارة (القالب المؤطر)',
                'description' => 'يُطبع كما تكتبه، مثال: إدارة : اسم المدير. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_payment_line',
                'value' => null,
                'group' => 'printing',
                'type' => 'string',
                'label' => 'سطر بيانات الدفع (القالب المؤطر)',
                'description' => 'يُطبع كما تكتبه، مثال: رقم بنكك : 0000000. اتركه فارغاً لإخفائه.',
            ],
            [
                'key' => 'print_primary_color',
                'value' => '#f97316',
                'group' => 'printing',
                'type' => 'color',
                'label' => 'اللون الأساسي (القالب المؤطر)',
                'description' => 'لون خلفية الإطار الخارجي للفاتورة.',
            ],
            [
                'key' => 'print_secondary_color',
                'value' => '#334155',
                'group' => 'printing',
                'type' => 'color',
                'label' => 'اللون الثانوي (القالب المؤطر)',
                'description' => 'لون حدود البطاقات وشريط عنوان الفاتورة.',
            ],
            [
                'key' => 'print_amount_in_words',
                'value' => true,
                'group' => 'printing',
                'type' => 'boolean',
                'label' => 'إظهار الجملة كتابةً (القالب المؤطر)',
                'description' => 'طباعة إجمالي الفاتورة بالكلمات بجانب المبلغ.',
            ],

            // -------------------------------------------------------------
            // 4. إعدادات المخزون والتشغيلات (Inventory & Batch Tracking)
            // -------------------------------------------------------------
            [
                'key' => 'inventory_enable_batches',
                'value' => false,
                'group' => 'inventory',
                'type' => 'boolean',
                'label' => 'تفعيل نظام التشغيلات (Batches) وتواريخ الصلاحية',
                'description' => 'تتبع أرقام التشغيلات وتواريخ الصلاحية والصرف حسب الأقرب انتهاءً (FEFO) في المشتريات والمبيعات والجرد.',
            ],
            [
                'key' => 'inventory_expiry_warning_days',
                'value' => 90,
                'group' => 'inventory',
                'type' => 'integer',
                'label' => 'فترة التنبيه قبل انتهاء الصلاحية (بالأيام)',
                'description' => 'عدد الأيام التي يبدأ قبلها تنبيه النظام بقرب انتهاء صلاحية التشغيلة.',
            ],
            [
                'key' => 'inventory_block_expired_sale',
                'value' => true,
                'group' => 'inventory',
                'type' => 'boolean',
                'label' => 'منع بيع التشغيلات منتهية الصلاحية',
                'description' => 'حظر صرف أو بيع أي تشغيلة انتهى تاريخ صلاحيتها تلقائياً في شاشة المبيعات.',
            ],
            [
                'key' => 'inventory_blind_count',
                'value' => false,
                'group' => 'inventory',
                'type' => 'boolean',
                'label' => 'تفعيل الجرد الأعمى (إخفاء الرصيد الدفتري أثناء العدّ)',
                'description' => 'إخفاء الرصيد الدفتري عن الموظف أثناء الجرد السريع وإظهار الفروقات فقط في شاشة المراجعة والاعتماد.',
            ],

            // -------------------------------------------------------------
            // 5. إعدادات المبيعات الآجلة وجدولة الأقساط (Sales Installments)
            // -------------------------------------------------------------
            [
                'key' => 'sales_enable_installments',
                'value' => false,
                'group' => 'sales',
                'type' => 'boolean',
                'label' => 'تفعيل نظام جدولة الأقساط وتحصيل السدادات',
                'description' => 'تمكين تقسيم فواتير المبيعات الآجلة إلى دفعات مجدولة ومتابعة استحقاقاتها اليومية وتقرير المديونيات الأسبوعي.',
            ],
            [
                'key' => 'sales_installment_default_interval_days',
                'value' => 7,
                'group' => 'sales',
                'type' => 'integer',
                'label' => 'الفاصل الزمني الافتراضي بين الأقساط (بالأيام)',
                'description' => 'عدد الأيام الافتراضي بين كل دفعة والتي تليها عند توليد جدول الأقساط تلقائياً (مثلاً 7 أيام لأسبوعي).',
            ],
            [
                'key' => 'sales_enable_representatives',
                'value' => false,
                'group' => 'sales',
                'type' => 'boolean',
                'label' => 'تفعيل نظام مناديب المبيعات والعمولات',
                'description' => 'تمكين إدارة مناديب المبيعات والمناطق وربطهم بالعملاء والفواتير وسندات القبض واحتساب عمولات التحصيل تلقائياً.',
            ],
        ];

        foreach ($settings as $settingData) {
            Setting::firstOrCreate(
                ['key' => $settingData['key']],
                $settingData
            );
        }
    }
}