<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * تشغيل تغذية الصلاحيات والأدوار في النظام.
     */
    public function run(): void
    {
        // 1. إعادة تعيين ذاكرة الصلاحيات المؤقتة لضمان تطبيق التغييرات فوراً دون تعليق المؤشرات
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';

        // 2. القائمة الشاملة والكاملة لكافة صلاحيات النظام
        $permissions = [
            // لوحة التحكم
            'dashboard.view',    // الصلاحية الأساسية لفتح النظام
            'dashboard.manager', // صلاحية المدير لرؤية الإحصائيات الحساسة

            // إدارة المستخدمين والأدوار
            'user.view', 'user.create', 'user.update', 'user.delete',
            'role.view', 'role.create', 'role.update', 'role.delete',

            // إدارة شجرة الحسابات الرئيسية
            'account.view', 'account.create', 'account.update', 'account.delete',

            // إدارة الخزائن المالية
            'treasury.view', 'treasury.create', 'treasury.update', 'treasury.delete',

            // إدارة البنوك والحسابات المصرفية
            'bank.view', 'bank.create', 'bank.update', 'bank.delete',

            // إدارة حسابات العملاء
            'customer.view', 'customer.create', 'customer.update', 'customer.delete',

            // إدارة حسابات الموردين
            'supplier.view', 'supplier.create', 'supplier.update', 'supplier.delete',

            // إدارة حسابات الموظفين
            'employee.view', 'employee.create', 'employee.update', 'employee.delete',
            'employee.payroll', // ترحيل الرواتب الشهرية وصرفها جماعياً وإلغاء الترحيل

            // إدارة مناديب المبيعات والعمولات
            'sales_representative.view', 'sales_representative.create', 'sales_representative.update', 'sales_representative.delete',

            // بوابة المندوب على الجوال (معزولة عن نقاط المبيعات والسندات العامة، والأسعار تُحتسب في الخادم)
            'rep_portal.access',        // دخول تطبيق المندوب وقراءة عملائه وكشوفاته فقط
            'rep_portal.sale_draft',    // إنشاء وتعديل مسودات فواتيره بانتظار اعتماد مسؤول المبيعات
            'rep_portal.receipt_draft', // إنشاء وتعديل مسودات تحصيلاته بانتظار تأكيد المحاسب

            // إدارة بنود المصروفات التشغيلية
            'expense.view', 'expense.create', 'expense.update', 'expense.delete',

            // إدارة المخازن والمستودعات
            'store.view', 'store.create', 'store.update', 'store.delete',

            // إدارة مجموعات الأصناف
            'category.view', 'category.create', 'category.update', 'category.delete',

            // إدارة وحدات القياس
            'unit.view', 'unit.create', 'unit.update', 'unit.delete',

            // إدارة فئات أسعار البيع
            'price_list.view', 'price_list.create', 'price_list.update', 'price_list.delete',

            // إدارة دليل الأصناف والخدمات والتشغيلات
            'item.view', 'item.create', 'item.update', 'item.delete',
            'batch.view',

            // موديول فواتير المشتريات ومردوداتها (مع فصل صلاحية المسودة والاعتماد)
            'purchase.view', 'purchase.create', 'purchase.draft', 'purchase.confirm', 'purchase.update', 'purchase.delete',

            // موديول فواتير المبيعات ومردوداتها ملاءمة خامات الورشة والخصم (مع فصل صلاحية المسودة والاعتماد)
            'sale.view', 'sale.create', 'sale.draft', 'sale.confirm', 'sale.update', 'sale.delete', 'sale.swap_raw_materials', 'sale.discount',

            // موديول جدولة الأقساط وتحصيل السدادات
            'installment.view', 'installment.collect',

            // موديول تفكيك وتجزئة الأصناف المخزنية
            'disassembly.view', 'disassembly.create', 'disassembly.delete',

            // إدارة موديول وسياسات التسعير والعملات
            'pricing.bulk-reprice',          // صلاحية معاينة وتطبيق إعادة التسعير الجماعي
            'pricing.view-radar',            // صلاحية استعراض رادار تآكل الهوامش
            'pricing.rollback',              // صلاحية التراجع عن دفعات الأسعار
            'pricing.manage-exchange-rates', // صلاحية تسجيل أسعار الصرف اليومية

            // إدارة سندات الصرف والقبض (مفصولة الصلاحيات مع دورة المسودة والاعتماد)
            'payment_voucher.view', 'payment_voucher.create', 'payment_voucher.draft', 'payment_voucher.confirm', 'payment_voucher.update', 'payment_voucher.delete',
            'receipt_voucher.view', 'receipt_voucher.create', 'receipt_voucher.draft', 'receipt_voucher.confirm', 'receipt_voucher.update', 'receipt_voucher.delete',

            // إدارة التسويات الجردية المخزنية (مع فصل صلاحية المسودة والاعتماد)
            'stock_adjustment.view', 'stock_adjustment.create', 'stock_adjustment.draft', 'stock_adjustment.confirm', 'stock_adjustment.update', 'stock_adjustment.delete',

            // إدارة التحويلات بين المخازن (مع فصل صلاحية المسودة والاعتماد)
            'stock_transfer.view', 'stock_transfer.create', 'stock_transfer.draft', 'stock_transfer.confirm', 'stock_transfer.update', 'stock_transfer.delete',

            // بضاعة أول المدة (الأرصدة الافتتاحية للمخزن مع فصل صلاحية المسودة والاعتماد)
            'opening_stock.view', 'opening_stock.create', 'opening_stock.draft', 'opening_stock.confirm', 'opening_stock.update', 'opening_stock.delete',

            // إدارة القيود اليومية المركبة
            'journal_entry.view', 'journal_entry.create', 'journal_entry.update', 'journal_entry.delete',

            // إدارة السنوات المالية
            'fiscal_year.view', 'fiscal_year.create', 'fiscal_year.update', 'fiscal_year.delete',

            // إدارة مراكز التكلفة
            'cost_center.view', 'cost_center.create', 'cost_center.update', 'cost_center.delete',

            // --- قسم التقارير الموحد المعزول (لكل تقرير صلاحيته المستقلة) ---
            // استعلامات الواتساب فقط (لا تفتح أي شاشة تقرير)
            'report.financial',           // استعلامات الواتساب المالية (مبيعات، سيولة، مصروفات، مديونيات)
            'report.inventory',           // استعلامات الواتساب المخزنية (أرصدة، نواقص، تشغيلات)

            // تقارير المبيعات
            'report.item_sales',          // مبيعات الأصناف
            'report.representatives',     // أداء المناديب والعمولات

            // تقارير المخازن
            'report.current_stock',       // المخزون الحالي
            'report.stock_card',          // كارت الصنف
            'report.stock_valuation',     // تقييم المخزون
            'report.adjustments_summary', // ملخص التسويات الجردية

            // التقارير المالية والختامية
            'report.account_statement',   // دفتر الأستاذ العام (كشف الحساب الرئيسي للشجرة)
            'report.sub_ledger',          // كشف الحساب المساعد
            'report.sub_ledger_summary',  // أرصدة الأستاذ المساعد
            'report.trial_balance',       // ميزان المراجعة
            'report.income_statement',    // قائمة الدخل
            'report.profit_and_loss',     // حساب الأرباح والخسائر
            'report.balance_sheet',       // قائمة المركز المالي
            'report.cash_flow',           // قائمة التدفقات النقدية

            // النسخ الاحتياطي والإعدادات العامة
            'backup.view', 'backup.create', 'backup.delete', 'backup.download', 'backup.restore',
            'setting.view', 'setting.update', 'setting.reset',
        ];

        // 3. إنبات وإنشاء الصلاحيات ذرياً في قاعدة البيانات مع تتبع المستجد منها فقط
        $newlyCreatedPermissions = [];
        foreach ($permissions as $permission) {
            $permissionModel = Permission::firstOrCreate(['name' => $permission, 'guard_name' => $guardName]);
            if ($permissionModel->wasRecentlyCreated) {
                $newlyCreatedPermissions[] = $permissionModel->name;
            }
        }

        // --- 4. إنشاء الأدوار وتوزيع الصلاحيات بأمان (تأسيس كامل لأول مرة، وإضافة المستجد فقط لاحقاً) ---

        // أ. دور الـ Super Admin السيادي
        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => $guardName]);

        // ب. دور الـ Admin (يرث كافة الصلاحيات ما عدا الصلاحيات السيادية الحساسة، ويُمنح المستجد منها فقط عند إعادة التشغيل)
        $restrictedPermissions = ['setting.reset'];
        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => $guardName]);
        $allPermissionNames = Permission::where('guard_name', $guardName)
            ->whereNotIn('name', $restrictedPermissions)
            ->pluck('name')
            ->all();
        $this->applyRolePermissionsSafely($adminRole, $allPermissionNames, $newlyCreatedPermissions);

        // ج. دور مدخل البيانات (Data Entry)
        $dataEntryRole = Role::firstOrCreate(['name' => 'Data Entry', 'guard_name' => $guardName]);
        $dataEntryPermissions = [
            'dashboard.view',
            'treasury.view', 'treasury.create',
            'bank.view', 'bank.create',
            'customer.view', 'customer.create', 'customer.update',
            'supplier.view', 'supplier.create', 'supplier.update',
            'employee.view', 'employee.create', 'employee.update',
            'sales_representative.view',
            'expense.view', 'expense.create',
            'store.view', 'store.create',
            'category.view',
            'unit.view',
            'item.view', 'item.create',
            'journal_entry.view', 'journal_entry.create',
            'cost_center.view',
            'report.sub_ledger',
        ];
        $this->applyRolePermissionsSafely($dataEntryRole, $dataEntryPermissions, $newlyCreatedPermissions);

        // د. دور المراجع (Auditor)
        $auditorRole = Role::firstOrCreate(['name' => 'Auditor', 'guard_name' => $guardName]);
        $viewPermissions = Permission::where('guard_name', $guardName)
            ->where(function ($query) {
                $query->where('name', 'like', '%.view')
                    ->orWhere('name', 'like', 'report.%');
            })
            ->pluck('name')
            ->all();
        $this->applyRolePermissionsSafely($auditorRole, $viewPermissions, $newlyCreatedPermissions);

        // هـ. دور مندوب المبيعات (بوابة الجوال فقط دون أي صلاحية على الشاشات العامة)
        $salesRepRole = Role::firstOrCreate(['name' => 'Sales Representative', 'guard_name' => $guardName]);
        $salesRepPermissions = [
            'rep_portal.access',
            'rep_portal.sale_draft',
            'rep_portal.receipt_draft',
        ];
        $this->applyRolePermissionsSafely($salesRepRole, $salesRepPermissions, $newlyCreatedPermissions);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * مزامنة الصلاحيات الافتراضية عند إنشاء الدور لأول مرة فقط،
     * وإضافة الصلاحيات الجديدة المستحدثة فقط دون المساس بتخصيصات العميل في الإنتاج.
     *
     * @param  array<int, string>  $defaultPermissionNames
     * @param  array<int, string>  $newlyCreatedPermissions
     */
    private function applyRolePermissionsSafely(
        Role $role,
        array $defaultPermissionNames,
        array $newlyCreatedPermissions
    ): void {
        if ($role->wasRecentlyCreated) {
            $role->syncPermissions($defaultPermissionNames);

            return;
        }

        $permissionsToGrant = array_values(array_intersect($defaultPermissionNames, $newlyCreatedPermissions));
        if (! empty($permissionsToGrant)) {
            $role->givePermissionTo($permissionsToGrant);
        }
    }
}