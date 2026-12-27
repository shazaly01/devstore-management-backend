<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const GUARD_NAME = 'api';

    private const PERMISSIONS = [
        'price_list.view',
        'price_list.create',
        'price_list.update',
        'price_list.delete',
    ];

    /**
     * إضافة صلاحيات إدارة فئات الأسعار بشكل تراكمي دون المساس بصلاحيات الأدوار القائمة
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permissionName) {
            Permission::firstOrCreate([
                'name'       => $permissionName,
                'guard_name' => self::GUARD_NAME,
            ]);
        }

        Role::where('name', 'Admin')->where('guard_name', self::GUARD_NAME)->first()
            ?->givePermissionTo(self::PERMISSIONS);

        Role::where('name', 'Auditor')->where('guard_name', self::GUARD_NAME)->first()
            ?->givePermissionTo('price_list.view');

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن صلاحيات إدارة فئات الأسعار
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', self::GUARD_NAME)
            ->whereIn('name', self::PERMISSIONS)
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
