<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Treasury;
use App\Models\User;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Tests\ApiTestCase;

class CostCenterTest extends ApiTestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Account $expenseAccount;
    protected Account $incomeAccount;
    protected Account $treasuryAccount;
    protected Treasury $treasury;
    protected Expense $expenseItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->seed(FinancialStructureSeeder::class);

        $this->user = User::factory()->create(['email' => 'admin_cost_center@test.com']);
        Sanctum::actingAs($this->user);

        Gate::before(function ($user, $ability) {
            return $user->email === 'admin_cost_center@test.com' ? true : null;
        });

        $this->expenseAccount = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $this->incomeAccount = Account::where('code', Account::CODE_INCOME)->firstOrFail();
        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $this->treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 10000,
            'is_active'       => true,
        ]);

        $this->expenseItem = Expense::create([
            'name'       => 'إيجار ومرافق',
            'account_id' => $this->expenseAccount->id,
            'is_active'  => true,
        ]);
    }

    public function test_can_create_tree_cost_centers_and_enforce_hierarchy_and_delete_protections(): void
    {
        // إنشاء مركز رئيسي
        $parentRes = $this->postJson('/api/cost-centers', [
            'code' => 'CC-100',
            'name' => 'الفروع التشغيلية',
        ]);
        $parentRes->assertStatus(201)->assertJsonPath('data.code', 'CC-100');
        $parentId = $parentRes->json('data.id');

        // إنشاء مركزين فرعيين
        $child1Res = $this->postJson('/api/cost-centers', [
            'parent_id' => $parentId,
            'code'      => 'CC-101',
            'name'      => 'فرع الخرطوم',
        ]);
        $child1Res->assertStatus(201)->assertJsonPath('data.parent_id', $parentId);
        $child1Id = $child1Res->json('data.id');

        $child2Res = $this->postJson('/api/cost-centers', [
            'parent_id' => $parentId,
            'code'      => 'CC-102',
            'name'      => 'فرع بحري',
        ]);
        $child2Res->assertStatus(201);

        // العرض الشجري الافتراضي
        $treeRes = $this->getJson('/api/cost-centers');
        $treeRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(2, 'data.0.children');

        // العرض الطرفي (leaf_only) يرجع الفروع النهائية فقط
        $leafRes = $this->getJson('/api/cost-centers?leaf_only=1');
        $leafRes->assertStatus(200)->assertJsonCount(2, 'data');

        // منع جعل المركز أباً لنفسه أو لأحد فروعه
        $this->putJson("/api/cost-centers/{$parentId}", [
            'parent_id' => $child1Id,
            'code'      => 'CC-100',
            'name'      => 'الفروع التشغيلية',
        ])->assertStatus(422)->assertJsonValidationErrors(['parent_id']);

        // منع حذف مركز رئيسي له فروع
        $this->deleteJson("/api/cost-centers/{$parentId}")
            ->assertStatus(422);

        // السماح بحذف مركز فرعي غير مرتبط بحركات
        $this->deleteJson("/api/cost-centers/{$child1Id}")
            ->assertStatus(200);
    }

    public function test_journal_entry_supports_splitting_across_cost_centers_and_blocks_parent_or_inactive(): void
    {
        $parent = CostCenter::create(['code' => 'CC-200', 'name' => 'الأقسام', 'is_active' => true]);
        $branchA = CostCenter::create(['parent_id' => $parent->id, 'code' => 'CC-201', 'name' => 'قسم المبيعات', 'is_active' => true]);
        $branchB = CostCenter::create(['parent_id' => $parent->id, 'code' => 'CC-202', 'name' => 'قسم التسويق', 'is_active' => true]);
        $inactive = CostCenter::create(['code' => 'CC-203', 'name' => 'قسم موقوف', 'is_active' => false]);

        // 1. توزيع قيد واحد على أكثر من مركز تكلفة فرعي نشط
        $res = $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-CC-001',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'notes'        => 'توزيع مصروف كهرباء على قسمين',
            'lines'        => [
                [
                    'account_id'     => $this->expenseAccount->id,
                    'cost_center_id' => $branchA->id,
                    'debit'          => 600,
                    'credit'         => 0,
                ],
                [
                    'account_id'     => $this->expenseAccount->id,
                    'cost_center_id' => $branchB->id,
                    'debit'          => 400,
                    'credit'         => 0,
                ],
                [
                    'account_id' => $this->treasuryAccount->id,
                    'debit'      => 0,
                    'credit'     => 1000,
                ],
            ],
        ]);

        $res->assertStatus(201);
        $this->assertEquals(1, JournalEntryLine::where('cost_center_id', $branchA->id)->count());
        $this->assertEquals(1, JournalEntryLine::where('cost_center_id', $branchB->id)->count());

        // 2. منع التفريع من مركز مرتبط بحركات سابقة
        $this->postJson('/api/cost-centers', [
            'parent_id' => $branchA->id,
            'code'      => 'CC-201-1',
            'name'      => 'فرع غير مسموح',
        ])->assertStatus(422)->assertJsonValidationErrors(['parent_id']);

        // 3. منع حذف مركز مرتبط بقيود مالية
        $this->deleteJson("/api/cost-centers/{$branchA->id}")->assertStatus(422);

        // 4. منع الربط المباشر بمركز رئيسي له فروع
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-CC-002',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $parent->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['lines.0.cost_center_id']);

        // 5. منع الربط بمركز غير مفعل
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-CC-003',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $inactive->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['lines.0.cost_center_id']);
    }

    public function test_account_requires_cost_center_flag_enforces_selection_only_when_enabled(): void
    {
        // عند عدم وجود أي مراكز تكلفة في النظام، ينجح السند بدون مركز تكلفة (توافقية خلفية كاملة)
        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 250,
            'voucher_date'    => now()->format('Y-m-d'),
        ])->assertStatus(201);

        $branch = CostCenter::create(['code' => 'CC-301', 'name' => 'مركز الإنتاج', 'is_active' => true]);

        // تفعيل إلزام مركز التكلفة على حساب المصروفات
        $this->putJson("/api/accounts/{$this->expenseAccount->id}", [
            'name'                 => $this->expenseAccount->name,
            'parent_id'            => $this->expenseAccount->parent_id,
            'type'                 => $this->expenseAccount->type,
            'requires_cost_center' => true,
        ])->assertStatus(200)->assertJsonPath('data.requires_cost_center', true);

        // الآن يُرفض السند بدون cost_center_id
        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 300,
            'voucher_date'    => now()->format('Y-m-d'),
        ])->assertStatus(422)->assertJsonValidationErrors(['cost_center_id']);

        // وعند تمرير cost_center_id ينجح ويُرحّل إلى سطر المصروف في القيد التلقائي فقط
        $voucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'cost_center_id'  => $branch->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 300,
            'voucher_date'    => now()->format('Y-m-d'),
        ]);

        $voucherRes->assertStatus(201)->assertJsonPath('data.cost_center_id', $branch->id);

        $entryId = $voucherRes->json('data.journal_entry_id');
        $expenseLine = JournalEntryLine::where('journal_entry_id', $entryId)
            ->where('account_id', $this->expenseAccount->id)
            ->firstOrFail();
        $fundLine = JournalEntryLine::where('journal_entry_id', $entryId)
            ->where('account_id', $this->treasuryAccount->id)
            ->firstOrFail();

        $this->assertEquals($branch->id, $expenseLine->cost_center_id);
        $this->assertNull($fundLine->cost_center_id);
    }

    public function test_financial_reports_filter_by_leaf_and_parent_cost_center_without_affecting_default(): void
    {
        $parent = CostCenter::create(['code' => 'CC-400', 'name' => 'قطاع المعارض', 'is_active' => true]);
        $branch1 = CostCenter::create(['parent_id' => $parent->id, 'code' => 'CC-401', 'name' => 'معرض 1', 'is_active' => true]);
        $branch2 = CostCenter::create(['parent_id' => $parent->id, 'code' => 'CC-402', 'name' => 'معرض 2', 'is_active' => true]);
        $otherCenter = CostCenter::create(['code' => 'CC-500', 'name' => 'الإدارة العامة', 'is_active' => true]);

        // قيد إيراد ومصروف لمعرض 1 (إيراد 1000، مصروف 200 -> صافي 800)
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-1',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 1000, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'cost_center_id' => $branch1->id, 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertStatus(201);

        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-2',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $branch1->id, 'debit' => 200, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 200],
            ],
        ])->assertStatus(201);

        // قيد مصروف لمعرض 2 (مصروف 300)
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-3',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $branch2->id, 'debit' => 300, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 300],
            ],
        ])->assertStatus(201);

        // قيد مصروف للإدارة العامة (مصروف 500)
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-4',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $otherCenter->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertStatus(201);

        // 1. قائمة الدخل الافتراضية (الكل): إيرادات 1000، مصروفات 1000، صافي 0
        $this->getJson('/api/reports/financial/income-statement')
            ->assertStatus(200)
            ->assertJsonPath('total_revenues', 1000)
            ->assertJsonPath('total_expenses', 1000)
            ->assertJsonPath('net_profit', 0);

        // 2. قائمة الدخل لمركز فرعي (معرض 1): إيرادات 1000، مصروفات 200، صافي 800
        $this->getJson("/api/reports/financial/income-statement?cost_center_id={$branch1->id}")
            ->assertStatus(200)
            ->assertJsonPath('total_revenues', 1000)
            ->assertJsonPath('total_expenses', 200)
            ->assertJsonPath('net_profit', 800);

        // 3. قائمة الدخل لمركز رئيسي (قطاع المعارض = معرض 1 + معرض 2): إيرادات 1000، مصروفات 500، صافي 500
        $this->getJson("/api/reports/financial/income-statement?cost_center_id={$parent->id}")
            ->assertStatus(200)
            ->assertJsonPath('total_revenues', 1000)
            ->assertJsonPath('total_expenses', 500)
            ->assertJsonPath('net_profit', 500);

        // 4. كشف الحساب لحساب المصروفات مفلتر بمعرض 1 فقط
        $this->getJson("/api/reports/financial/account-ledger?account_id={$this->expenseAccount->id}&cost_center_id={$branch1->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('grandSummary.total_period_debit', 200);

        // 5. ميزان المراجعة مفلتر بالإدارة العامة
        $trialRes = $this->getJson("/api/reports/financial/trial-balance?cost_center_id={$otherCenter->id}");
        $trialRes->assertStatus(200);
        $expenseRow = collect($trialRes->json('data'))->firstWhere('id', $this->expenseAccount->id);
        $this->assertEquals(500, $expenseRow['period_debit']);
    }

    public function test_branch_user_auto_binding_isolation_and_manager_manual_requirement(): void
    {
        $branchA = CostCenter::create(['code' => 'CC-601', 'name' => 'فرع أ', 'is_active' => true]);
        $branchB = CostCenter::create(['code' => 'CC-602', 'name' => 'فرع ب', 'is_active' => true]);
        $bankAccount = Account::where('code', Account::CODE_BANKS)->firstOrFail();

        // 1. المدير (cost_center_id = null) يُلزم باختيار مركز تكلفة في السندات وفي أسطر المصروفات/الإيرادات بالقيود
        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 150,
            'voucher_date'    => now()->format('Y-m-d'),
        ])->assertStatus(422)->assertJsonValidationErrors(['cost_center_id']);

        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-MGR-FAIL',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['lines.0.cost_center_id']);

        // القيد المحايد بين حسابات الميزانية (خزينة وبنك) يبقى مسموحاً بدون مركز تكلفة
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-MGR-BS',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $bankAccount->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertStatus(201);

        // المدير ينشئ سنداً لفرع ب باختياره يدوياً
        $branchBVoucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'cost_center_id'  => $branchB->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 200,
            'voucher_date'    => now()->format('Y-m-d'),
        ]);
        $branchBVoucherRes->assertStatus(201);
        $branchBVoucherId = $branchBVoucherRes->json('data.id');

        // 2. مستخدم فرع أ (مربوط بـ branchA)
        $branchAUser = User::factory()->create([
            'email'          => 'branch_a@test.com',
            'cost_center_id' => $branchA->id,
        ]);
        $branchAUser->givePermissionTo([
            'payment_voucher.view', 'payment_voucher.create', 'payment_voucher.update', 'payment_voucher.delete',
            'receipt_voucher.view', 'receipt_voucher.create', 'receipt_voucher.update', 'receipt_voucher.delete',
            'journal_entry.view', 'journal_entry.create',
        ]);
        Sanctum::actingAs($branchAUser);

        // حتى لو حاول تمرير branchB، يُثبّت النظام مركزه (branchA) تلقائياً
        $branchAVoucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'cost_center_id'  => $branchB->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expenseItem->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 100,
            'voucher_date'    => now()->format('Y-m-d'),
        ]);
        $branchAVoucherRes->assertStatus(201)
            ->assertJsonPath('data.cost_center_id', $branchA->id);

        // يرى في القائمة سندات فرع أ فقط، ويُمنع من فتح سند فرع ب
        $this->getJson('/api/vouchers')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cost_center_id', $branchA->id);

        $this->getJson("/api/vouchers/{$branchBVoucherId}")
            ->assertStatus(403);

        // في القيد اليدوي: يُحقن مركزه تلقائياً لسطر المصروف، ويُرفض تمرير مركز فرع آخر
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-BRANCH-A-AUTO',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'debit' => 75, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 75],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('data.lines.0.cost_center_id', $branchA->id);

        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-BRANCH-A-SPOOF',
            'entry_date'   => now()->format('Y-m-d'),
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->expenseAccount->id, 'cost_center_id' => $branchB->id, 'debit' => 75, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 75],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['lines.0.cost_center_id']);

        // 3. العودة للمدير: يرى سندات الفرعين ويمكنه الفلترة بأي مركز
        Sanctum::actingAs($this->user);
        $this->getJson('/api/vouchers')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $this->getJson("/api/vouchers?cost_center_id={$branchB->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cost_center_id', $branchB->id);
    }
}
