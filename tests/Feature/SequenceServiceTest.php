<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Sequence;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use App\Services\SequenceService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SequenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SequenceServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Store $store;
    private Treasury $treasury;
    private Customer $customer;
    private Supplier $supplier;
    private Account $treasuryAccount;
    private Account $incomeAccount;
    private Account $expenseAccount;
    private Account $customerAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
        ]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        Sanctum::actingAs($this->admin, ['*']);

        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $this->incomeAccount   = Account::where('code', Account::CODE_INCOME)->firstOrFail();
        $this->expenseAccount  = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $this->customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $inventoryAccount      = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $supplierAccount       = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();

        $this->store = Store::create([
            'name'            => 'المستودع الرئيسي',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->customer = Customer::create([
            'name'            => 'عميل اختبار',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->supplier = Supplier::create([
            'name'            => 'مورد اختبار',
            'account_id'      => $supplierAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);
    }

    public function test_legacy_client_without_cost_centers_or_fiscal_years_generates_clean_yearly_sequences_without_seeder(): void
    {
        // لا توجد مراكز تكلفة ولا سنوات مالية ولم يُشغّل SequenceSeeder
        $sale1 = Sale::factory()->create([
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-05-10 10:00:00',
        ]);
        $sale2 = Sale::factory()->create([
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-05-11 10:00:00',
        ]);
        $saleReturn = Sale::factory()->create([
            'invoice_type' => 'return',
            'parent_id'    => $sale1->id,
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-05-12 10:00:00',
        ]);

        $purchase1 = Purchase::factory()->create([
            'invoice_type' => 'purchase',
            'store_id'     => $this->store->id,
            'supplier_id'  => $this->supplier->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-05-10',
        ]);
        $purchaseReturn = Purchase::factory()->create([
            'invoice_type' => 'return',
            'parent_id'    => $purchase1->id,
            'store_id'     => $this->store->id,
            'supplier_id'  => $this->supplier->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-05-11',
        ]);

        $payment = Voucher::factory()->create([
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'fund_account_id' => $this->treasuryAccount->id,
            'user_id'         => $this->admin->id,
            'voucher_date'    => '2026-05-10 09:00:00',
        ]);
        $receipt = Voucher::factory()->create([
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'fund_account_id' => $this->treasuryAccount->id,
            'user_id'         => $this->admin->id,
            'voucher_date'    => '2026-05-10 09:00:00',
        ]);

        $this->assertSame('INV-2026-00001', $sale1->invoice_number);
        $this->assertSame(1, $sale1->invoice_sequence);
        $this->assertSame('INV-2026-00002', $sale2->invoice_number);
        $this->assertSame(2, $sale2->invoice_sequence);
        $this->assertSame('SR-2026-00001', $saleReturn->invoice_number);
        $this->assertSame('PUR-2026-00001', $purchase1->invoice_number);
        $this->assertSame('PR-2026-00001', $purchaseReturn->invoice_number);
        $this->assertSame('PAY-2026-00001', $payment->voucher_number);
        $this->assertSame('REC-2026-00001', $receipt->voucher_number);

        // القيد اليدوي عبر API يُولّد دائماً من الباك إند حتى بدون إرسال entry_number أو مع إرساله
        $jeRes1 = $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-05-10',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertCreated();

        $jeRes2 = $this->postJson('/api/journal-entries', [
            'entry_number' => 'LEGACY-FRONTEND-999',
            'entry_date'   => '2026-05-11',
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 200, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 200],
            ],
        ])->assertCreated();

        $this->assertSame('JE-2026-00001', $jeRes1->json('data.entry_number'));
        $this->assertSame('JE-2026-00002', $jeRes2->json('data.entry_number'));
    }

    public function test_cost_centers_automatically_split_counters_with_code_prefix(): void
    {
        $krt = CostCenter::create(['code' => 'krt', 'name' => 'مخزن الخرطوم', 'is_active' => true]);
        $pzu = CostCenter::create(['code' => 'PZU', 'name' => 'مخزن بورتسودان', 'is_active' => true]);

        $krtSale1 = Sale::factory()->create([
            'invoice_type'   => 'sale',
            'store_id'       => $this->store->id,
            'cost_center_id' => $krt->id,
            'customer_id'    => $this->customer->id,
            'user_id'        => $this->admin->id,
            'invoice_date'   => '2026-06-01 10:00:00',
        ]);
        $krtSale2 = Sale::factory()->create([
            'invoice_type'   => 'sale',
            'store_id'       => $this->store->id,
            'cost_center_id' => $krt->id,
            'customer_id'    => $this->customer->id,
            'user_id'        => $this->admin->id,
            'invoice_date'   => '2026-06-02 10:00:00',
        ]);
        $pzuSale1 = Sale::factory()->create([
            'invoice_type'   => 'sale',
            'store_id'       => $this->store->id,
            'cost_center_id' => $pzu->id,
            'customer_id'    => $this->customer->id,
            'user_id'        => $this->admin->id,
            'invoice_date'   => '2026-06-02 11:00:00',
        ]);
        $globalSale = Sale::factory()->create([
            'invoice_type'   => 'sale',
            'store_id'       => $this->store->id,
            'cost_center_id' => null,
            'customer_id'    => $this->customer->id,
            'user_id'        => $this->admin->id,
            'invoice_date'   => '2026-06-02 12:00:00',
        ]);

        $krtReceipt = Voucher::factory()->create([
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'cost_center_id'  => $krt->id,
            'fund_account_id' => $this->treasuryAccount->id,
            'user_id'         => $this->admin->id,
            'voucher_date'    => '2026-06-02 12:00:00',
        ]);

        $this->assertSame('KRT-INV-2026-00001', $krtSale1->invoice_number);
        $this->assertSame('KRT-INV-2026-00002', $krtSale2->invoice_number);
        $this->assertSame('PZU-INV-2026-00001', $pzuSale1->invoice_number);
        $this->assertSame('INV-2026-00001', $globalSale->invoice_number);
        $this->assertSame('KRT-REC-2026-00001', $krtReceipt->voucher_number);
    }

    public function test_non_calendar_fiscal_years_and_backdated_entries_never_collide_or_reset_active_year(): void
    {
        $fy1 = FiscalYear::create([
            'name'       => '2026/2027',
            'start_date' => '2026-07-01',
            'end_date'   => '2027-06-30',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $fy2 = FiscalYear::create([
            'name'       => '2027/2028',
            'start_date' => '2027-07-01',
            'end_date'   => '2028-06-30',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        // فاتورة في ديسمبر 2026 داخل FY1
        $s1 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-12-30 10:00:00',
        ]);
        // فاتورة في يناير 2027 ما زالت ضمن FY1 -> تواصل التسلسل دون تصفير خاطئ
        $s2 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2027-01-05 10:00:00',
        ]);
        // فاتورة في يوليو 2027 ضمن FY2 -> تبدأ تسلسل جديد للسنة المالية الثانية
        $s3 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2027-07-02 10:00:00',
        ]);
        // فاتورة متأخرة بتاريخ مارس 2027 داخل FY1 المفتوحة -> تواصل عداد FY1 دون الإضرار بـ FY2
        $s4Backdated = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2027-03-15 10:00:00',
        ]);
        // فاتورة ثانية في FY2 -> تواصل من 2 دون تصفير
        $s5 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2027-07-10 10:00:00',
        ]);

        $this->assertSame('INV-2026-00001', $s1->invoice_number);
        $this->assertSame('INV-2026-00002', $s2->invoice_number);
        $this->assertSame('INV-2027-00001', $s3->invoice_number);
        $this->assertSame('INV-2026-00003', $s4Backdated->invoice_number);
        $this->assertSame('INV-2027-00002', $s5->invoice_number);

        $this->assertDatabaseHas('sequences', [
            'scope_key'      => "sales_invoice:global:FY-{$fy1->id}",
            'fiscal_year_id' => $fy1->id,
            'next_value'     => 4,
        ]);
        $this->assertDatabaseHas('sequences', [
            'scope_key'      => "sales_invoice:global:FY-{$fy2->id}",
            'fiscal_year_id' => $fy2->id,
            'next_value'     => 3,
        ]);
    }

    public function test_mid_year_fiscal_year_activation_seamlessly_continues_existing_numbers_without_duplicates(): void
    {
        // العميل أصدر فاتورتين قبل إنشاء أي سنة مالية
        $before1 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-01-10 10:00:00',
        ]);
        $before2 = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-01-15 10:00:00',
        ]);

        $this->assertSame('INV-2026-00001', $before1->invoice_number);
        $this->assertSame('INV-2026-00002', $before2->invoice_number);

        // في فبراير قرر العميل تفعيل السنة المالية 2026
        FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        // الفاتورة التالية يجب أن تكون 00003 تلقائياً بدون Duplicate Entry
        $afterFy = Sale::factory()->create([
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-02-05 10:00:00',
        ]);

        $this->assertSame('INV-2026-00003', $afterFy->invoice_number);
    }

    public function test_closed_fiscal_year_rollback_does_not_waste_sequence_numbers_and_seeder_is_idempotent(): void
    {
        $this->seed(SequenceSeeder::class);
        $this->assertSame(7, Sequence::count());

        FiscalYear::create([
            'name'       => '2025 المغلقة',
            'start_date' => '2025-01-01',
            'end_date'   => '2025-12-31',
            'status'     => FiscalYear::STATUS_CLOSED,
        ]);
        FiscalYear::create([
            'name'       => '2026 المفتوحة',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $item = Item::factory()->create();
        $itemUnit = ItemUnit::where('item_id', $item->id)->firstOrFail();

        // محاولة حفظ فاتورة في سنة مغلقة يجب أن تفشل بـ 422 وتتراجع عن العداد
        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => '2025-06-15',
            'payment_type' => 'cash',
            'subtotal'     => 100,
            'grand_total'  => 100,
            'items'        => [
                [
                    'item_id'      => $item->id,
                    'item_unit_id' => $itemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 100,
                    'subtotal'     => 100,
                    'grand_total'  => 100,
                ],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseMissing('sales', ['invoice_number' => 'INV-2025-00001']);

        // فاتورة ناجحة في 2026 المفتوحة -> القيد التلقائي يحمل رقم الفاتورة ولا يستهلك JE-
        $saleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => '2026-06-15',
            'payment_type' => 'cash',
            'subtotal'     => 100,
            'grand_total'  => 100,
            'items'        => [
                [
                    'item_id'      => $item->id,
                    'item_unit_id' => $itemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 100,
                    'subtotal'     => 100,
                    'grand_total'  => 100,
                ],
            ],
        ])->assertCreated();

        $invoiceNumber = $saleRes->json('data.invoice_number');
        $this->assertSame('INV-2026-00001', $invoiceNumber);
        $this->assertDatabaseHas('journal_entries', ['entry_number' => $invoiceNumber]);

        // إعادة تشغيل SequenceSeeder لا تُرجع العداد للخلف
        $this->seed(SequenceSeeder::class);
        $nextNumber = app(SequenceService::class)->generateNumber(Sequence::MODEL_SALES_INVOICE, null, '2026-06-16');
        $this->assertSame('INV-2026-00002', $nextNumber);
    }
}
