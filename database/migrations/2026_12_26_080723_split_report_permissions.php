<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const GUARD_NAME = 'api';

    /**
     * صلاحيات التقارير التي تُستحدث في هذا الفصل (وهي وحدها ما يُحذف عند التراجع)
     *
     * @var array<int, string>
     */
    private const NEW_PERMISSIONS = [
        'report.item_sales',
        'report.representatives',
        'report.current_stock',
        'report.stock_card',
        'report.stock_valuation',
        'report.adjustments_summary',
        'report.sub_ledger_summary',
        'report.income_statement',
        'report.profit_and_loss',
        'report.balance_sheet',
        'report.cash_flow',
    ];

    /**
     * التقارير التي كانت تفتحها كل صلاحية مشتركة قبل الفصل
     *
     * @var array<string, array<int, string>>
     */
    private const LEGACY_MAP = [
        'report.financial' => [
            'report.item_sales',
            'report.representatives',
            'report.account_statement',
            'report.sub_ledger',
            'report.sub_ledger_summary',
            'report.trial_balance',
            'report.income_statement',
            'report.profit_and_loss',
            'report.balance_sheet',
            'report.cash_flow',
        ],
        'report.inventory' => [
            'report.current_stock',
            'report.stock_card',
            'report.stock_valuation',
            'report.adjustments_summary',
        ],
    ];

    /**
     * فصل صلاحيات التقارير بحيث يملك كل تقرير صلاحيته المستقلة، مع منح الأدوار والمستخدمين
     * القائمين نفس التقارير التي كانت متاحة لهم عبر الصلاحية المشتركة دون زيادة أو نقصان.
     */
    public function up(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $targetNames = array_unique(array_merge(self::NEW_PERMISSIONS, ...array_values(self::LEGACY_MAP)));
        $permissionIds = [];
        foreach ($targetNames as $permissionName) {
            $permissionIds[$permissionName] = Permission::firstOrCreate([
                'name'       => $permissionName,
                'guard_name' => self::GUARD_NAME,
            ])->id;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 1. الأدوار القائمة
        $roles = Role::where('guard_name', self::GUARD_NAME)->with('permissions')->get();
        foreach ($roles as $role) {
            $rolePermissionNames = $role->permissions->pluck('name')->all();
            $toGrant = [];

            foreach (self::LEGACY_MAP as $legacyName => $reportNames) {
                if (in_array($legacyName, $rolePermissionNames, true)) {
                    $toGrant = array_merge($toGrant, $reportNames);
                }
            }

            if (!empty($toGrant)) {
                $role->givePermissionTo($toGrant);
            }
        }

        // 2. الصلاحيات الممنوحة مباشرة للمستخدمين (model_has_permissions)
        $modelHasPermissionsTable = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $permissionPivotKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $modelMorphKey = config('permission.column_names.model_morph_key', 'model_id');

        foreach (self::LEGACY_MAP as $legacyName => $reportNames) {
            $legacyId = Permission::where('guard_name', self::GUARD_NAME)->where('name', $legacyName)->value('id');
            if (!$legacyId) {
                continue;
            }

            $directAssignments = DB::table($modelHasPermissionsTable)
                ->where($permissionPivotKey, $legacyId)
                ->get();

            foreach ($directAssignments as $row) {
                foreach ($reportNames as $reportName) {
                    DB::table($modelHasPermissionsTable)->insertOrIgnore([
                        $permissionPivotKey => $permissionIds[$reportName],
                        'model_type'        => $row->model_type,
                        $modelMorphKey      => $row->{$modelMorphKey},
                    ]);
                }
            }
        }

        // ملاحظة: تبقى report.financial و report.inventory لأن استعلامات الواتساب تعتمد عليهما
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن الفصل: حذف الصلاحيات المستحدثة فقط دون المساس بالصلاحيات السابقة له.
     */
    public function down(): void
    {
        if (!Schema::hasTable('permissions') || !Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::where('guard_name', self::GUARD_NAME)
            ->whereIn('name', self::NEW_PERMISSIONS)
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
