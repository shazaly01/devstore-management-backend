<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * صلاحيات بوابة المندوب على الجوال
     *
     * @var array<int, string>
     */
    private array $permissions = [
        'rep_portal.access',
        'rep_portal.sale_draft',
        'rep_portal.receipt_draft',
    ];

    /**
     * إضافة صلاحيات بوابة المندوب ودور مندوب المبيعات بشكل آمن لبيئة الإنتاج
     * (دون المساس بتخصيصات الأدوار القائمة لدى العملاء)
     */
    public function up(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';

        foreach ($this->permissions as $permissionName) {
            Permission::firstOrCreate([
                'name'       => $permissionName,
                'guard_name' => $guardName,
            ]);
        }

        // دور مندوب المبيعات: بوابة الجوال فقط دون أي صلاحية على الشاشات العامة
        $salesRepRole = Role::firstOrCreate([
            'name'       => 'Sales Representative',
            'guard_name' => $guardName,
        ]);
        if ($salesRepRole->wasRecentlyCreated) {
            $salesRepRole->syncPermissions($this->permissions);
        }

        // دور الـ Admin يرث كافة الصلاحيات المستجدة كالمعتاد في النظام
        $adminRole = Role::where('name', 'Admin')
            ->where('guard_name', $guardName)
            ->first();

        if ($adminRole) {
            $adminRole->givePermissionTo($this->permissions);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع الآمن عن صلاحيات بوابة المندوب ودوره
     */
    public function down(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $salesRepRole = Role::where('name', 'Sales Representative')
            ->where('guard_name', 'api')
            ->first();

        // لا يُحذف الدور إن كان مسنداً لمستخدمين فعليين
        if ($salesRepRole && !$salesRepRole->users()->exists()) {
            $salesRepRole->delete();
        }

        Permission::where('guard_name', 'api')
            ->whereIn('name', $this->permissions)
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
