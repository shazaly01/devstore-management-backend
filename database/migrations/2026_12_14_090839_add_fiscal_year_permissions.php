<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * إضافة صلاحيات إدارة السنوات المالية بشكل تراكمي آمن لبيئة الإنتاج
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $permissions = [
            'fiscal_year.view',
            'fiscal_year.create',
            'fiscal_year.update',
            'fiscal_year.delete',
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
            $auditorRole->givePermissionTo('fiscal_year.view');
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن صلاحيات السنوات المالية عند التراجع عن الهجرة
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')
            ->whereIn('name', [
                'fiscal_year.view',
                'fiscal_year.create',
                'fiscal_year.update',
                'fiscal_year.delete',
            ])
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
