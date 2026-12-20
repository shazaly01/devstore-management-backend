<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const GUARD_NAME = 'api';

    private const ACTIONS = ['view', 'create', 'update', 'delete'];

    /**
     * فصل صلاحيات سند الصرف وسند القبض مع نقل تلقائي وآمن لصلاحيات الأدوار والمستخدمين القائمة في الإنتاج.
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $newPermissionMap = [];
        $allNewNames = [];
        $legacyNames = [];

        foreach (self::ACTIONS as $action) {
            $legacyName = "voucher.{$action}";
            $paymentName = "payment_voucher.{$action}";
            $receiptName = "receipt_voucher.{$action}";

            $paymentPerm = Permission::firstOrCreate(['name' => $paymentName, 'guard_name' => self::GUARD_NAME]);
            $receiptPerm = Permission::firstOrCreate(['name' => $receiptName, 'guard_name' => self::GUARD_NAME]);

            $newPermissionMap[$action] = [
                'legacy'  => $legacyName,
                'payment' => $paymentPerm,
                'receipt' => $receiptPerm,
            ];
            $allNewNames[] = $paymentName;
            $allNewNames[] = $receiptName;
            $legacyNames[] = $legacyName;
        }

        // 1. نقل صلاحيات الأدوار الحالية التي كانت تملك voucher.* إلى payment_voucher.* و receipt_voucher.*
        $roles = Role::where('guard_name', self::GUARD_NAME)->with('permissions')->get();
        foreach ($roles as $role) {
            $rolePermissionNames = $role->permissions->pluck('name')->all();
            $toGrant = [];

            foreach (self::ACTIONS as $action) {
                if (in_array("voucher.{$action}", $rolePermissionNames, true)) {
                    $toGrant[] = "payment_voucher.{$action}";
                    $toGrant[] = "receipt_voucher.{$action}";
                }
            }

            if (!empty($toGrant)) {
                $role->givePermissionTo($toGrant);
            }
        }

        // 2. ضمان حصول دور Admin على الصلاحيات الجديدة الثماني كاملة
        $adminRole = Role::where('name', 'Admin')
            ->where('guard_name', self::GUARD_NAME)
            ->first();
        if ($adminRole) {
            $adminRole->givePermissionTo($allNewNames);
        }

        // 3. نقل أي صلاحيات مباشرة ممنوحة على مستوى المستخدمين (model_has_permissions)
        $modelHasPermissionsTable = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $permissionPivotKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $modelMorphKey = config('permission.column_names.model_morph_key', 'model_id');

        $legacyPermissions = Permission::where('guard_name', self::GUARD_NAME)
            ->whereIn('name', $legacyNames)
            ->get()
            ->keyBy('name');

        foreach (self::ACTIONS as $action) {
            $legacyPerm = $legacyPermissions->get("voucher.{$action}");
            if (!$legacyPerm) {
                continue;
            }

            $directAssignments = DB::table($modelHasPermissionsTable)
                ->where($permissionPivotKey, $legacyPerm->id)
                ->get();

            foreach ($directAssignments as $row) {
                $targets = [
                    $newPermissionMap[$action]['payment']->id,
                    $newPermissionMap[$action]['receipt']->id,
                ];

                foreach ($targets as $targetPermissionId) {
                    DB::table($modelHasPermissionsTable)->insertOrIgnore([
                        $permissionPivotKey => $targetPermissionId,
                        'model_type'        => $row->model_type,
                        $modelMorphKey      => $row->{$modelMorphKey},
                    ]);
                }
            }
        }

        // 4. حذف الصلاحيات القديمة الموحدة voucher.* حتى لا تبقى مكررة في شاشة الأدوار
        if ($legacyPermissions->isNotEmpty()) {
            Permission::where('guard_name', self::GUARD_NAME)
                ->whereIn('id', $legacyPermissions->pluck('id')->all())
                ->delete();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * التراجع عن الفصل وإعادة الصلاحيات الموحدة voucher.* للأدوار والمستخدمين.
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $legacyMap = [];
        $splitNames = [];

        foreach (self::ACTIONS as $action) {
            $legacyMap[$action] = Permission::firstOrCreate([
                'name'       => "voucher.{$action}",
                'guard_name' => self::GUARD_NAME,
            ]);
            $splitNames[] = "payment_voucher.{$action}";
            $splitNames[] = "receipt_voucher.{$action}";
        }

        $roles = Role::where('guard_name', self::GUARD_NAME)->with('permissions')->get();
        foreach ($roles as $role) {
            $rolePermissionNames = $role->permissions->pluck('name')->all();
            $toRestore = [];

            foreach (self::ACTIONS as $action) {
                if (
                    in_array("payment_voucher.{$action}", $rolePermissionNames, true)
                    || in_array("receipt_voucher.{$action}", $rolePermissionNames, true)
                ) {
                    $toRestore[] = "voucher.{$action}";
                }
            }

            if (!empty($toRestore)) {
                $role->givePermissionTo($toRestore);
            }
        }

        $modelHasPermissionsTable = config('permission.table_names.model_has_permissions', 'model_has_permissions');
        $permissionPivotKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $modelMorphKey = config('permission.column_names.model_morph_key', 'model_id');

        $splitPermissions = Permission::where('guard_name', self::GUARD_NAME)
            ->whereIn('name', $splitNames)
            ->get()
            ->keyBy('name');

        foreach (self::ACTIONS as $action) {
            $sourceIds = collect([
                $splitPermissions->get("payment_voucher.{$action}")?->id,
                $splitPermissions->get("receipt_voucher.{$action}")?->id,
            ])->filter()->values()->all();

            if (empty($sourceIds)) {
                continue;
            }

            $directAssignments = DB::table($modelHasPermissionsTable)
                ->whereIn($permissionPivotKey, $sourceIds)
                ->get();

            foreach ($directAssignments as $row) {
                DB::table($modelHasPermissionsTable)->insertOrIgnore([
                    $permissionPivotKey => $legacyMap[$action]->id,
                    'model_type'        => $row->model_type,
                    $modelMorphKey      => $row->{$modelMorphKey},
                ]);
            }
        }

        if ($splitPermissions->isNotEmpty()) {
            Permission::where('guard_name', self::GUARD_NAME)
                ->whereIn('id', $splitPermissions->pluck('id')->all())
                ->delete();
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
