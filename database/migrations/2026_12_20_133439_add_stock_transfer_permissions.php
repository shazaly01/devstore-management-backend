<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * إضافة صلاحيات موديول التحويل بين المخازن بشكل تراكمي آمن لبيئة الإنتاج
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $newPermissions = [
            'stock_transfer.view',
            'stock_transfer.create',
            'stock_transfer.draft',
            'stock_transfer.confirm',
            'stock_transfer.update',
            'stock_transfer.delete',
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
                'stock_transfer.view',
                'stock_transfer.create',
                'stock_transfer.draft',
                'stock_transfer.confirm',
                'stock_transfer.update',
                'stock_transfer.delete',
            ])
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
