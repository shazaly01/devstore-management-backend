<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * إضافة صلاحيات المسودة والاعتماد لبضاعة أول المدة والتسويات الجردية وإعداد الجرد الأعمى بأمان
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';
        $newPermissions = [
            'opening_stock.draft',
            'opening_stock.confirm',
            'stock_adjustment.draft',
            'stock_adjustment.confirm',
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

        // إضافة إعداد الجرد الأعمى إلى مجموعة إعدادات المخزون
        Setting::withTrashed()->updateOrCreate(
            ['key' => 'inventory_blind_count'],
            [
                'value'       => false,
                'group'       => 'inventory',
                'type'        => 'boolean',
                'label'       => 'تفعيل الجرد الأعمى (إخفاء الرصيد الدفتري أثناء العدّ)',
                'description' => 'إخفاء الرصيد الدفتري عن الموظف أثناء الجرد السريع وإظهار الفروقات فقط في شاشة المراجعة والاعتماد.',
                'deleted_at'  => null,
            ]
        );

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن الصلاحيات والإعداد المضاف عند عمل Rollback
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', 'api')
            ->whereIn('name', [
                'opening_stock.draft',
                'opening_stock.confirm',
                'stock_adjustment.draft',
                'stock_adjustment.confirm',
            ])
            ->delete();

        Setting::withTrashed()
            ->where('key', 'inventory_blind_count')
            ->forceDelete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
