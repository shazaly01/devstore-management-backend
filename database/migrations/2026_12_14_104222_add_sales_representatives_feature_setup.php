<?php

use App\Models\Account;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * تجهيز إعداد التفعيل والحسابات السيادية وصلاحيات نظام المناديب بشكل آمن لبيئة الإنتاج
     */
    public function up(): void
    {
        // 1. إضافة إعداد تفعيل/إلغاء نظام المناديب بقيمة افتراضية false لعزل العملاء الحاليين
        if (Schema::hasTable('settings')) {
            Setting::withTrashed()->updateOrCreate(
                ['key' => 'sales_enable_representatives'],
                [
                    'value'       => false,
                    'group'       => 'sales',
                    'type'        => 'boolean',
                    'label'       => 'تفعيل نظام مناديب المبيعات والعمولات',
                    'description' => 'تمكين إدارة مناديب المبيعات والمناطق وربطهم بالعملاء والفواتير وسندات القبض واحتساب عمولات التحصيل تلقائياً.',
                    'deleted_at'  => null,
                ]
            );
        }

        // 2. إضافة الحسابين السياديين لذمم ومصروف عمولات المناديب في شجرة الحسابات القائمة دون المساس بأي أرصدة
        if (Schema::hasTable('accounts')) {
            $currentLiabilities = Account::where('code', '21')->first();
            if ($currentLiabilities) {
                $repsLedger = Account::withTrashed()->where('code', '2105')->first();
                if ($repsLedger) {
                    if ($repsLedger->trashed()) {
                        $repsLedger->restore();
                    }
                } else {
                    Account::create([
                        'code'            => '2105',
                        'parent_id'       => $currentLiabilities->id,
                        'name'            => 'حساب ذمم ومستحقات مناديب المبيعات الإجمالي',
                        'type'            => 'system',
                        'nature'          => 'credit',
                        'opening_balance' => 0.00,
                        'current_balance' => 0.00,
                    ]);
                }
            }

            $operatingExpenses = Account::where('code', '41')->first();
            if ($operatingExpenses) {
                $repsExpense = Account::withTrashed()->where('code', '4105')->first();
                if ($repsExpense) {
                    if ($repsExpense->trashed()) {
                        $repsExpense->restore();
                    }
                } else {
                    Account::create([
                        'code'            => '4105',
                        'parent_id'       => $operatingExpenses->id,
                        'name'            => 'حساب مصروف عمولات مناديب المبيعات',
                        'type'            => 'expense',
                        'nature'          => 'debit',
                        'opening_balance' => 0.00,
                        'current_balance' => 0.00,
                    ]);
                }
            }
        }

        // 3. إضافة صلاحيات إدارة مناديب المبيعات وربطها بالأدوار القائمة
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            $guardName = 'api';
            $permissions = [
                'sales_representative.view',
                'sales_representative.create',
                'sales_representative.update',
                'sales_representative.delete',
            ];

            foreach ($permissions as $permissionName) {
                Permission::firstOrCreate([
                    'name'       => $permissionName,
                    'guard_name' => $guardName,
                ]);
            }

            $adminRole = Role::where('name', 'Admin')
                ->where('guard_name', $guardName)
                ->first();

            if ($adminRole) {
                $adminRole->givePermissionTo($permissions);
            }

            $auditorRole = Role::where('name', 'Auditor')
                ->where('guard_name', $guardName)
                ->first();

            if ($auditorRole) {
                $auditorRole->givePermissionTo('sales_representative.view');
            }

            $dataEntryRole = Role::where('name', 'Data Entry')
                ->where('guard_name', $guardName)
                ->first();

            if ($dataEntryRole) {
                $dataEntryRole->givePermissionTo('sales_representative.view');
            }

            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        }
    }

    /**
     * التراجع الآمن عن إعدادات وصلاحيات نظام المناديب
     */
    public function down(): void
    {
        if (Schema::hasTable('permissions')) {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();

            Permission::where('guard_name', 'api')
                ->whereIn('name', [
                    'sales_representative.view',
                    'sales_representative.create',
                    'sales_representative.update',
                    'sales_representative.delete',
                ])
                ->delete();

            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        }

        if (Schema::hasTable('settings')) {
            Setting::withTrashed()
                ->where('key', 'sales_enable_representatives')
                ->forceDelete();
        }

        if (Schema::hasTable('accounts')) {
            foreach (['2105', '4105'] as $code) {
                $account = Account::withTrashed()->where('code', $code)->first();
                if ($account && !$account->journalLines()->exists()) {
                    $account->forceDelete();
                }
            }
        }
    }
};
