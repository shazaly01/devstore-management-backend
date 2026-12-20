<?php

namespace App\Policies;

use App\Models\Voucher;
use App\Models\User;

class VoucherPolicy
{
    /**
     * ترجمة نوع السند إلى بادئة الصلاحية المعتمدة (payment_voucher / receipt_voucher)
     */
    private function permissionPrefix(?string $voucherType): ?string
    {
        return match ($voucherType) {
            'payment' => 'payment_voucher',
            'receipt' => 'receipt_voucher',
            default   => null,
        };
    }

    /**
     * تحديد من يستطيع استعراض قائمة السندات المالية (صرف أو قبض)
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('payment_voucher.view')
            || $user->hasPermissionTo('receipt_voucher.view');
    }

    /**
     * تحديد من يستطيع عرض تفاصيل سند مالي معين حسب نوعه
     */
    public function view(User $user, Voucher $voucher): bool
    {
        $prefix = $this->permissionPrefix($voucher->voucher_type);

        return $prefix !== null && $user->hasPermissionTo("{$prefix}.view");
    }

    /**
     * التحقق من امتلاك أي صلاحية من مجموعة صلاحيات بادئة معينة
     *
     * @param  array<int, string>  $actions
     */
    private function hasAnyPrefixPermission(User $user, ?string $prefix, array $actions): bool
    {
        if ($prefix === null) {
            return false;
        }

        foreach ($actions as $action) {
            if ($user->hasPermissionTo("{$prefix}.{$action}")) {
                return true;
            }
        }

        return false;
    }

    /**
     * تحديد من يستطيع إنشاء سند مالي جديد (مسودة أو مؤكد، صرف أو قبض)
     */
    public function create(User $user, ?string $voucherType = null): bool
    {
        $actions = ['create', 'draft', 'confirm'];

        if ($voucherType === null) {
            return $this->hasAnyPrefixPermission($user, 'payment_voucher', $actions)
                || $this->hasAnyPrefixPermission($user, 'receipt_voucher', $actions);
        }

        return $this->hasAnyPrefixPermission($user, $this->permissionPrefix($voucherType), $actions);
    }

    /**
     * صلاحية إنشاء مسودة سند مالي بدون أثر محاسبي أو تسوية أقساط
     */
    public function createDraft(User $user, ?string $voucherType = null): bool
    {
        $actions = ['draft', 'create', 'confirm'];

        if ($voucherType === null) {
            return $this->hasAnyPrefixPermission($user, 'payment_voucher', $actions)
                || $this->hasAnyPrefixPermission($user, 'receipt_voucher', $actions);
        }

        return $this->hasAnyPrefixPermission($user, $this->permissionPrefix($voucherType), $actions);
    }

    /**
     * صلاحية إنشاء وترحيل سند مالي مؤكد مباشرة (توافقية كاملة مع *.create القائمة)
     */
    public function createConfirmed(User $user, ?string $voucherType = null): bool
    {
        $actions = ['create', 'confirm'];

        if ($voucherType === null) {
            return $this->hasAnyPrefixPermission($user, 'payment_voucher', $actions)
                || $this->hasAnyPrefixPermission($user, 'receipt_voucher', $actions);
        }

        return $this->hasAnyPrefixPermission($user, $this->permissionPrefix($voucherType), $actions);
    }

    /**
     * صلاحية اعتماد وترحيل مسودة سند مالي إلى سند مؤكد (ومنع تغيير نوعه لنوع لا يملك اعتماداً له)
     */
    public function confirm(User $user, Voucher $voucher, ?string $targetType = null): bool
    {
        if (!$voucher->isDraft()) {
            return false;
        }

        $sourcePrefix = $this->permissionPrefix($voucher->voucher_type);
        if ($sourcePrefix === null || !$user->hasPermissionTo("{$sourcePrefix}.confirm")) {
            return false;
        }

        if ($targetType !== null && $targetType !== $voucher->voucher_type) {
            $targetPrefix = $this->permissionPrefix($targetType);

            return $targetPrefix !== null && $user->hasPermissionTo("{$targetPrefix}.confirm");
        }

        return true;
    }

    /**
     * تحديد من يستطيع تعديل سند مالي قائم بناءً على حالته (مع منع تغيير نوعه لنوع لا يملك صلاحيته)
     */
    public function update(User $user, Voucher $voucher, ?string $targetType = null): bool
    {
        $allowedActions = $voucher->isDraft()
            ? ['draft', 'confirm', 'update']
            : ['update'];

        $sourcePrefix = $this->permissionPrefix($voucher->voucher_type);
        if (!$this->hasAnyPrefixPermission($user, $sourcePrefix, $allowedActions)) {
            return false;
        }

        if ($targetType !== null && $targetType !== $voucher->voucher_type) {
            $targetPrefix = $this->permissionPrefix($targetType);

            return $this->hasAnyPrefixPermission($user, $targetPrefix, $allowedActions);
        }

        return true;
    }

    /**
     * تحديد من يستطيع حذف السند مالياً وأرشفته (Soft Delete) حسب نوعه
     */
    public function delete(User $user, Voucher $voucher): bool
    {
        $prefix = $this->permissionPrefix($voucher->voucher_type);

        return $prefix !== null && $user->hasPermissionTo("{$prefix}.delete");
    }
}
