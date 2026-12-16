<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Account;

class FinancialStructureSeeder extends Seeder
{
    /**
     * تشغيل بذر شجرة الحسابات السيادية الموسعة مضافاً إليها طبيعة الحساب صراحة (مدين/دائن)
     * مع حماية الأرصدة الافتتاحية والحالية للحسابات القائمة عند إعادة التشغيل على بيئات الإنتاج.
     */
    public function run(): void
    {
        // =========================================================================
        // 1. الحسابات الأب الرئيسية على المستوى الأول (Level 1)
        // =========================================================================

        // 1. الأصول (Assets) -> مدين
        $assets = $this->ensureSystemAccount('1', [
            'parent_id' => null,
            'name'      => 'الأصول',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // 2. الالتزامات وحقوق الملكية (Liabilities & Equity) -> دائن
        $liabilitiesAndEquity = $this->ensureSystemAccount('2', [
            'parent_id' => null,
            'name'      => 'الالتزامات وحقوق الملكية',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // 3. الإيرادات (Income) -> دائن
        $income = $this->ensureSystemAccount('3', [
            'parent_id' => null,
            'name'      => 'الإيرادات',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // 4. المصروفات وتكلفة النشاط (Expenses & COGS) -> مدين
        $expenses = $this->ensureSystemAccount('4', [
            'parent_id' => null,
            'name'      => 'المصروفات وتكلفة النشاط',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // =========================================================================
        // 2. الحسابات الفرعية المنسقة على المستوى الثاني (Level 2)
        // =========================================================================

        // --- تفريعات الأصول (كود 1) ---
        $currentAssets = $this->ensureSystemAccount('11', [
            'parent_id' => $assets->id,
            'name'      => 'الأصول المتداولة',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        $fixedAssets = $this->ensureSystemAccount('12', [
            'parent_id' => $assets->id,
            'name'      => 'الأصول غير المتداولة (الثابتة)',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // --- تفريعات الالتزامات وحقوق الملكية (كود 2) ---
        $currentLiabilities = $this->ensureSystemAccount('21', [
            'parent_id' => $liabilitiesAndEquity->id,
            'name'      => 'الالتزامات المتداولة',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        $equity = $this->ensureSystemAccount('22', [
            'parent_id' => $liabilitiesAndEquity->id,
            'name'      => 'حقوق الملكية (رأس المال والاحتياطيات)',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // --- تفريعات الإيرادات (كود 3) ---
        $operatingRevenues = $this->ensureSystemAccount('31', [
            'parent_id' => $income->id,
            'name'      => 'الإيرادات التشغيلية الرئيسيّة',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        $otherRevenues = $this->ensureSystemAccount('32', [
            'parent_id' => $income->id,
            'name'      => 'إيرادات وأرباح أخرى هامشية',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // --- تفريعات المصروفات (كود 4) ---
        $operatingExpenses = $this->ensureSystemAccount('41', [
            'parent_id' => $expenses->id,
            'name'      => 'المصروفات التشغيلية والإدارية العمومية',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        $costOfGoodsSold = $this->ensureSystemAccount('42', [
            'parent_id' => $expenses->id,
            'name'      => 'تكلفة البضاعة المباعة والنشاط حركياً',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // =========================================================================
        // 3. الحسابات التشغيلية والنهائية التفرعية على المستوى الثالث (Level 3)
        // =========================================================================

        // الحسابات التابعة لـ الأصول المتداولة (11) -> مدين
        $this->ensureSystemAccount('1101', [
            'parent_id' => $currentAssets->id,
            'name'      => 'حساب الخزائن الرئيسي النقدي',
            'type'      => 'cash',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('1102', [
            'parent_id' => $currentAssets->id,
            'name'      => 'حساب البنوك والمصارف الرئيسي',
            'type'      => 'bank',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('1103', [
            'parent_id' => $currentAssets->id,
            'name'      => 'حساب ذمم العملاء المساعد الإجمالي',
            'type'      => 'customer',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('1104', [
            'parent_id' => $currentAssets->id,
            'name'      => 'المخزون السلعي وبضاعة المستودعات الرئيسية',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('1105', [
            'parent_id' => $currentAssets->id,
            'name'      => 'حساب حسابات ذمم الضرائب - ضريبة القيمة المضافة المدخلة',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // [إضافة]: حساب سلف الموظفين التابع للأصول المتداولة (11) -> مدين
        $this->ensureSystemAccount(Account::CODE_EMPLOYEE_LOANS, [
            'parent_id' => $currentAssets->id,
            'name'      => 'حساب ذمم سلف الموظفين',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        // الحسابات التابعة لـ الأصول الثابتة (12)
        $this->ensureSystemAccount('1201', [
            'parent_id' => $fixedAssets->id,
            'name'      => 'حساب العقارات والآلات والسيارات والمعدات الفنية',
            'type'      => 'system',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('1202', [
            'parent_id' => $fixedAssets->id,
            'name'      => 'مجمع إهلاك الأصول الثابتة المتراكم (حساب دائن عكسي)',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // الحسابات التابعة لـ الالتزامات المتداولة (21) -> دائن
        $this->ensureSystemAccount('2101', [
            'parent_id' => $currentLiabilities->id,
            'name'      => 'حساب ذمم الموردين والمقاولين الإجمالي',
            'type'      => 'supplier',
            'nature'    => 'credit',
        ]);

        $this->ensureSystemAccount('2102', [
            'parent_id' => $currentLiabilities->id,
            'name'      => 'حساب أمانات الضرائب الجارية - ضريبة القيمة المضافة المخرجة',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // [إضافة السيّدر الآمن]: حساب ذمم المصممين المساعد التابع للالتزامات المتداولة (21) -> دائن
        $this->ensureSystemAccount('2103', [
            'parent_id' => $currentLiabilities->id,
            'name'      => 'حساب ذمم المصممين المستحقة الإجمالي',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // [إضافة]: حساب مستحقات رواتب وأجور الموظفين التابع للالتزامات المتداولة (21) -> دائن
        $this->ensureSystemAccount(Account::CODE_EMPLOYEE_PAYROLL, [
            'parent_id' => $currentLiabilities->id,
            'name'      => 'حساب مستحقات رواتب وأجور الموظفين',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // [إضافة]: حساب ذمم ومستحقات مناديب المبيعات الإجمالي التابع للالتزامات المتداولة (21) -> دائن
        $this->ensureSystemAccount(Account::CODE_SALES_REPS_LEDGER, [
            'parent_id' => $currentLiabilities->id,
            'name'      => 'حساب ذمم ومستحقات مناديب المبيعات الإجمالي',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // الحسابات التابعة لـ حقوق الملكية (22) -> دائن
        $this->ensureSystemAccount('2201', [
            'parent_id' => $equity->id,
            'name'      => 'حساب رأس المال المدفوع والمستثمر نقداً',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        $this->ensureSystemAccount('2202', [
            'parent_id' => $equity->id,
            'name'      => 'حساب رأس مال الأصول الثابتة والمخزنية الافتتاحية',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        $this->ensureSystemAccount('2203', [
            'parent_id' => $equity->id,
            'name'      => 'حساب الأرباح والخسائر المرحلة / المبقاة المتراكمة',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        // الحسابات التابعة لـ الإيرادات التشغيلية (31) -> دائن
        $this->ensureSystemAccount('3101', [
            'parent_id' => $operatingRevenues->id,
            'name'      => 'حساب إيرادات مبيعات البضائع والمنتجات السلعية الإجمالي',
            'type'      => 'income',
            'nature'    => 'credit',
        ]);

        // الحسابات التابعة لـ الإيرادات الأخرى (32) -> دائن
        $this->ensureSystemAccount('3201', [
            'parent_id' => $otherRevenues->id,
            'name'      => 'أرباح وفروقات جرد المخازن التلقائية التكتيكية',
            'type'      => 'income',
            'nature'    => 'credit',
        ]);

        // الحسابات التابعة لـ المصروفات الإدارية والعمومية (41) -> مدين
        $this->ensureSystemAccount('4101', [
            'parent_id' => $operatingExpenses->id,
            'name'      => 'حساب المصروفات التشغيلية الإدارية والعمومية الشامل',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);

        $this->ensureSystemAccount('4102', [
            'parent_id' => $operatingExpenses->id,
            'name'      => 'خسائر ومصروفات عجز جرد الأصناف المخزنية التلقائية',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);

        // [إضافة السيّدر الآمن]: حساب مصروف عمولات التصميم التابع للمصروفات التشغيلية (41) -> مدين
        $this->ensureSystemAccount('4103', [
            'parent_id' => $operatingExpenses->id,
            'name'      => 'حساب مصروف عمولات تصميم',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);

        // [إضافة]: حساب مصروف الأجور والمرتبات التابع للمصروفات التشغيلية (41) -> مدين
        $this->ensureSystemAccount(Account::CODE_EMPLOYEE_EXPENSES, [
            'parent_id' => $operatingExpenses->id,
            'name'      => 'حساب مصروف الأجور والمرتبات',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);

        // [إضافة]: حساب مصروف عمولات مناديب المبيعات التابع للمصروفات التشغيلية (41) -> مدين
        $this->ensureSystemAccount(Account::CODE_SALES_REP_COMMISSIONS, [
            'parent_id' => $operatingExpenses->id,
            'name'      => 'حساب مصروف عمولات مناديب المبيعات',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);

        // الحسابات التابعة لـ تكلفة البضاعة المباعة (42) -> مدين
        $this->ensureSystemAccount('4201', [
            'parent_id' => $costOfGoodsSold->id,
            'name'      => 'حساب تكلفة البضاعة والسلع المباعة للمنظومة رئيسي',
            'type'      => 'expense',
            'nature'    => 'debit',
        ]);
    }

    /**
     * إنشاء الحساب السيادي إن لم يكن موجوداً، أو تأمين خصائصه الهيكلية فقط دون المساس بأرصدته القائمة.
     */
    private function ensureSystemAccount(string $code, array $attributes): Account
    {
        $account = Account::withTrashed()->where('code', $code)->first();

        if ($account) {
            if ($account->trashed()) {
                $account->restore();
            }

            $account->fill([
                'parent_id' => $attributes['parent_id'],
                'type'      => $attributes['type'],
                'is_system' => true,
                'nature'    => $attributes['nature'],
            ]);

            if ($account->isDirty()) {
                $account->save();
            }

            return $account;
        }

        return Account::create(array_merge([
            'code'            => $code,
            'is_system'       => true,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
        ], $attributes));
    }
}
