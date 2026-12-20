<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * إضافة صلاحيات المسودة والاعتماد لسندات الصرف والقبض بشكل تراكمي آمن لبيئة الإنتاج
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $newPermissions = [
            'payment_voucher.draft',
            'payment_voucher.confirm',
            'receipt_voucher.draft',
            'receipt_voucher.confirm',
        ];

        foreach ($newPermissions as $permissionName) {
            Permission::firstOrCreate([
                'name'       => $permissionName,
                'guard_name' => $guardName,
            ]);
        }

        // منح الصلاحيات الجديدة لدور Admin فقط دون المساس بتخصيصات الأدوار الأخرى في الإنتاج
        $adminRole = Role::where('name', 'Admin')
            ->where('guard_name', $guardName)
            ->first();

        if ($adminRole) {
            $adminRole->givePermissionTo($newPermissions);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن الصلاحيات المضافة عند عمل Rollback
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')
            ->whereIn('name', [
                'payment_voucher.draft',
                'payment_voucher.confirm',
                'receipt_voucher.draft',
                'receipt_voucher.confirm',
            ])
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
