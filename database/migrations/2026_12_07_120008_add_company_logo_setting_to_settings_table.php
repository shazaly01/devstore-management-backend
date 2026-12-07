<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * إضافة إعداد شعار المنشأة إلى جدول الإعدادات العامة.
     */
    public function up(): void
    {
        Setting::withTrashed()->updateOrCreate(
            ['key' => 'company_logo'],
            [
                'value' => null,
                'group' => 'general',
                'type' => 'image',
                'label' => 'شعار المنشأة / الشركة',
                'description' => 'الشعار الرسمي للمنشأة الذي يظهر في ترويسة الفواتير والتقارير المطبوعة (PNG, JPG, WEBP).',
                'deleted_at' => null,
            ]
        );
    }

    /**
     * التراجع عن الإضافة وحذف السجل نهائياً.
     */
    public function down(): void
    {
        Setting::withTrashed()
            ->where('key', 'company_logo')
            ->forceDelete();
    }
};