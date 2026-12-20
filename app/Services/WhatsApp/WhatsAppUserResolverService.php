<?php

namespace App\Services\WhatsApp;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class WhatsAppUserResolverService
{
    /**
     * خريطة صلاحيات Spatie المطلوبة لكل نية واتساب (يكفي توفر إحدى الصلاحيات في المصفوفة).
     *
     * @var array<string, array<int, string>>
     */
    public const INTENT_PERMISSIONS = [
        'help_menu'              => [],
        'unknown'                => [],
        'sales_report'           => ['report.financial', 'dashboard.manager'],
        'liquidity_summary'      => ['report.financial', 'dashboard.manager'],
        'expenses_summary'       => ['report.financial', 'dashboard.manager'],
        'top_debtors'            => ['report.financial', 'dashboard.manager'],
        'top_creditors'          => ['report.financial', 'dashboard.manager'],
        'item_stock'             => ['item.view', 'report.inventory'],
        'low_stock'              => ['item.view', 'report.inventory'],
        'rep_item_inquiry'       => ['item.view', 'sale.draft', 'sale.create'],
        'batch_report'           => ['batch.view', 'item.view', 'report.inventory', 'sale.draft', 'sale.create'],
        'party_balance'          => ['customer.view', 'supplier.view', 'report.sub_ledger'],
        'latest_invoice'         => ['sale.view', 'customer.view', 'report.financial'],
        'rep_customers'          => ['sales_representative.view', 'report.financial', 'dashboard.manager'],
        'rep_statement'          => ['sales_representative.view', 'report.financial', 'dashboard.manager'],
        'create_sale_draft'      => ['sale.draft', 'sale.create'],
        'create_purchase_draft'  => ['purchase.draft', 'purchase.confirm'],
        'create_draft_ambiguous' => ['sale.draft', 'sale.create', 'purchase.draft', 'purchase.confirm'],
        'create_item_draft'      => ['item.create'],
    ];

    /**
     * نيات الخدمة الذاتية المتاحة تلقائياً للمندوب المربوط بحساب مستخدم (مع عزل صارم لبياناته وصيدلياته فقط).
     *
     * @var array<int, string>
     */
    public const REP_SELF_SERVICE_INTENTS = [
        'rep_customers',
        'rep_statement',
        'party_balance',
        'latest_invoice',
    ];

    /**
     * النيات الكتابية التي تشترط دائماً وجود حساب User مربوط بالرقم.
     *
     * @var array<int, string>
     */
    public const WRITE_INTENTS = [
        'create_sale_draft',
        'create_purchase_draft',
        'create_draft_ambiguous',
        'create_item_draft',
    ];

    public function resolveByPhone(string $senderPhone): ?User
    {
        $normalized = User::normalizePhoneNumber($senderPhone);
        if ($normalized === '') {
            return null;
        }

        return User::query()
            ->with(['roles', 'store', 'costCenter', 'salesRepresentative'])
            ->where('phone', $normalized)
            ->first();
    }

    public function hasAnyConfiguredPhones(): bool
    {
        return User::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->exists();
    }

    /**
     * هل يملك المستخدم صلاحية إدارية شاملة للاطلاع على بيانات جميع المناديب (وليس ملفه فقط)؟
     */
    public function canManageAllRepresentatives(?User $user): bool
    {
        if ($user === null) {
            return true;
        }

        $gate = Gate::forUser($user);

        // المدير المالي أو مدير النظام (و Super Admin عبر Gate::before) يرى كافة المناديب حتى لو ارتبط بملف مندوب
        if ($gate->allows('report.financial') || $gate->allows('dashboard.manager')) {
            return true;
        }

        // الموظف الإداري غير المربوط بملف مندوب معين يكفيه صلاحية sales_representative.view
        return empty($user->sales_representative_id) && $gate->allows('sales_representative.view');
    }

    /**
     * هل المستخدم مقيد بالاطلاع على ملفه كمندوب وصيدلياته المسندة له فقط؟
     */
    public function isRestrictedToOwnRepresentative(?User $user): bool
    {
        if ($user === null || empty($user->sales_representative_id)) {
            return false;
        }

        return !$this->canManageAllRepresentatives($user);
    }

    /**
     * هل يحق للمستخدم رؤية التكلفة المالية وقيمة المخزون في تقارير الباتشات والصلاحيات؟
     */
    public function canViewFinancialCosts(?User $user): bool
    {
        if ($user === null) {
            return true;
        }

        $gate = Gate::forUser($user);

        return $gate->allows('report.inventory')
            || $gate->allows('report.financial')
            || $gate->allows('dashboard.manager');
    }

    /**
     * هل يحق للمستخدم الاستعلام عن أرصدة الموردين عبر الواتساب؟
     */
    public function canViewSuppliers(?User $user): bool
    {
        if ($user === null) {
            return true;
        }

        $gate = Gate::forUser($user);

        if ($this->isRestrictedToOwnRepresentative($user)) {
            return $gate->allows('supplier.view');
        }

        return $gate->allows('supplier.view')
            || $gate->allows('report.sub_ledger')
            || $gate->allows('report.financial')
            || $gate->allows('dashboard.manager');
    }

    public function canHandleIntent(?User $user, string $intent): bool
    {
        if ($user === null) {
            return !in_array($intent, self::WRITE_INTENTS, true);
        }

        // إتاحة الخدمة الذاتية للمندوب المربوط بملف مندوب (مع فرض العزل داخل المعالجات)
        if (
            !empty($user->sales_representative_id)
            && in_array($intent, self::REP_SELF_SERVICE_INTENTS, true)
            && (bool) Setting::get('sales_enable_representatives', false)
        ) {
            return true;
        }

        $requiredPermissions = self::INTENT_PERMISSIONS[$intent] ?? [];
        if (empty($requiredPermissions)) {
            return true;
        }

        $gate = Gate::forUser($user);
        foreach ($requiredPermissions as $permission) {
            if ($gate->allows($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * التحقق الكامل من هوية وصلاحية المرسل لتنفيذ نية معينة عبر الواتساب.
     *
     * @return array{allowed: bool, user: ?User, reason: ?string}
     */
    public function authorizeIntent(string $senderPhone, string $intent): array
    {
        $user = $this->resolveByPhone($senderPhone);

        if ($user !== null) {
            if (!$this->canHandleIntent($user, $intent)) {
                return [
                    'allowed' => false,
                    'user'    => $user,
                    'reason'  => "⛔ عذراً، حسابك ({$user->full_name}) لا يملك صلاحية تنفيذ هذا الطلب.\nأرسل *التعليمات* لعرض الأوامر المتاحة لصلاحياتك.",
                ];
            }

            return [
                'allowed' => true,
                'user'    => $user,
                'reason'  => null,
            ];
        }

        if (in_array($intent, self::WRITE_INTENTS, true)) {
            return [
                'allowed' => false,
                'user'    => null,
                'reason'  => '⛔ لإنشاء مسودات الفواتير عبر الواتساب، يجب أولاً ربط رقم هاتفك بحساب مستخدم داخل النظام (شاشة المستخدمين).',
            ];
        }

        if ($this->hasAnyConfiguredPhones()) {
            return [
                'allowed' => false,
                'user'    => null,
                'reason'  => '⛔ رقم هاتفك غير مرتبط بحساب مستخدم في النظام. يرجى مراجعة الإدارة لإضافة رقمك في شاشة المستخدمين.',
            ];
        }

        // توافقية خلفية للعملاء الحاليين قبل تعبئة حقل phone في جدول users
        return [
            'allowed' => true,
            'user'    => null,
            'reason'  => null,
        ];
    }
}
