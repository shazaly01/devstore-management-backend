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
     * تحديد من يستطيع إنشاء سند مالي جديد (صرف أو قبض)
     */
    public function create(User $user, ?string $voucherType = null): bool
    {
        if ($voucherType === null) {
            return $user->hasPermissionTo('payment_voucher.create')
                || $user->hasPermissionTo('receipt_voucher.create');
        }

        $prefix = $this->permissionPrefix($voucherType);

        return $prefix !== null && $user->hasPermissionTo("{$prefix}.create");
    }

    /**
     * تحديد من يستطيع تعديل سند مالي قائم (مع منع تغيير نوعه لنوع لا يملك صلاحيته)
     */
    public function update(User $user, Voucher $voucher, ?string $targetType = null): bool
    {
        $sourcePrefix = $this->permissionPrefix($voucher->voucher_type);
        if ($sourcePrefix === null || !$user->hasPermissionTo("{$sourcePrefix}.update")) {
            return false;
        }

        if ($targetType !== null && $targetType !== $voucher->voucher_type) {
            $targetPrefix = $this->permissionPrefix($targetType);

            return $targetPrefix !== null && $user->hasPermissionTo("{$targetPrefix}.update");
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
