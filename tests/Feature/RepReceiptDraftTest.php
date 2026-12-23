<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * اختبارات تحصيل المندوب من الجوال: مسودة على فاتورة محددة تُسدَّد أقساطها هي فقط عند تأكيد المحاسب
 */
class RepReceiptDraftTest extends TestCase
{
    use RefreshDatabase;

    private Treasury $treasury;
    private Store $store;
    private SalesRepresentative $rep;
    private SalesRepresentative $otherRep;
    private Customer $customer;
    private Customer $otherRepCustomer;
    private User $repUser;
    private User $accountant;
    private Sale $invoiceA;
    private Sale $invoiceB;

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

        Setting::set('sales_enable_representatives', true, 'boolean', 'sales');
        Setting::set('sales_enable_installments', true, 'boolean', 'sales');

        $this->treasury = Treasury::create([
            'name'            => 'عهدة المندوب',
            'account_id'      => Account::where('code', Account::CODE_TREASURY)->firstOrFail()->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->store = Store::create([
            'name'       => 'مخزن رئيسي',
            'account_id' => Account::where('code', Account::CODE_INVENTORY)->firstOrFail()->id,
            'is_active'  => true,
        ]);

        $repsAccountId = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail()->id;
        $this->rep = SalesRepresentative::create([
            'code' => 'REP-A', 'name' => 'مندوب التحصيل', 'account_id' => $repsAccountId, 'commission_rate' => 2, 'is_active' => true,
        ]);
        $this->otherRep = SalesRepresentative::create([
            'code' => 'REP-B', 'name' => 'مندوب آخر', 'account_id' => $repsAccountId, 'commission_rate' => 2, 'is_active' => true,
        ]);

        $customersAccountId = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail()->id;
        $this->customer = Customer::create([
            'name' => 'صيدلية الأقساط', 'account_id' => $customersAccountId, 'opening_balance' => 0, 'current_balance' => 1100,
            'sales_representative_id' => $this->rep->id,
        ]);
        $this->otherRepCustomer = Customer::create([
            'name' => 'عميل مندوب آخر', 'account_id' => $customersAccountId, 'opening_balance' => 0, 'current_balance' => 0,
            'sales_representative_id' => $this->otherRep->id,
        ]);

        $this->accountant = User::factory()->create();
        $this->accountant->assignRole('Super Admin');

        $this->repUser = User::factory()->create([
            'sales_representative_id' => $this->rep->id,
            'treasury_id'             => $this->treasury->id,
        ]);
        $this->repUser->assignRole(Role::where('name', 'Sales Representative')->where('guard_name', 'api')->firstOrFail());

        // الفاتورة (ب) أقدم ومتأخرة، والفاتورة (أ) بقسطين: لو حدث توزيع FIFO لذهب المبلغ إلى (ب) أولاً
        $this->invoiceB = $this->makeInvoiceWithInstallments(now()->subMonths(3)->toDateString(), [
            [now()->subMonths(2)->toDateString(), 500],
        ]);
        $this->invoiceA = $this->makeInvoiceWithInstallments(now()->subMonth()->toDateString(), [
            [now()->subDays(5)->toDateString(), 300],
            [now()->addDays(25)->toDateString(), 300],
        ]);
    }

    public function test_rep_collection_settles_only_the_selected_invoice_on_confirmation(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $draft = $this->postJson('/api/rep/receipts', $this->payload(['amount' => 400]))
            ->assertCreated()
            ->assertJsonPath('data.status', Voucher::STATUS_DRAFT)
            ->assertJsonPath('data.target_sale_number', $this->invoiceA->invoice_number)
            ->assertJsonPath('data.can_edit', true);

        $voucher = Voucher::findOrFail($draft->json('data.id'));
        $this->assertSame(Voucher::SOURCE_REP_APP, $voucher->source);
        $this->assertSame($this->rep->id, $voucher->sales_representative_id);
        $this->assertSame($this->treasury->id, (int) $voucher->treasury_id);
        $this->assertTrue($voucher->auto_settle_installments);
        $this->assertSame(0, JournalEntry::count());

        // المحاسب يؤكد من شاشة السندات الحالية
        Sanctum::actingAs($this->accountant, ['*']);
        $this->postJson("/api/vouchers/{$voucher->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Voucher::STATUS_CONFIRMED)
            ->assertJsonPath('data.source', Voucher::SOURCE_REP_APP)
            ->assertJsonPath('data.target_sale_number', $this->invoiceA->invoice_number);

        [$a1, $a2] = $this->invoiceA->installments()->orderBy('installment_number')->get()->all();
        $this->assertEquals(300.0, (float) $a1->paid_amount);
        $this->assertSame(SaleInstallment::STATUS_PAID, $a1->status);
        $this->assertEquals(100.0, (float) $a2->paid_amount);
        $this->assertSame(SaleInstallment::STATUS_PARTIAL, $a2->status);

        // الفاتورة الأقدم لم تُمس رغم أنها متأخرة
        $this->assertEquals(0.0, (float) $this->invoiceB->installments()->first()->paid_amount);
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_resending_the_same_request_does_not_create_a_second_draft(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);
        $payload = $this->payload(['amount' => 200]);

        $first = $this->postJson('/api/rep/receipts', $payload)->assertCreated();
        $second = $this->postJson('/api/rep/receipts', $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Voucher::count());
    }

    public function test_amount_is_capped_by_invoice_remaining_minus_pending_collections(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $this->postJson('/api/rep/receipts', $this->payload(['amount' => 700]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->postJson('/api/rep/receipts', $this->payload(['amount' => 500]))->assertCreated();

        // المتبقي 600 وعليه 500 بانتظار التأكيد: المتاح 100 فقط
        $this->postJson('/api/rep/receipts', $this->payload(['amount' => 200]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);
        $this->postJson('/api/rep/receipts', $this->payload(['amount' => 100]))->assertCreated();

        // بطاقة العميل تعرض التحصيل المعلق على الفاتورة
        $openInvoices = collect($this->getJson("/api/rep/customers/{$this->customer->id}")->assertOk()->json('data.open_invoices'));
        $this->assertEquals(600.0, $openInvoices->firstWhere('id', $this->invoiceA->id)['pending_collection_amount']);
    }

    public function test_invoice_is_required_when_customer_has_open_installments(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $this->postJson('/api/rep/receipts', $this->payload(['target_sale_id' => null, 'amount' => 100]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['target_sale_id']);
    }

    public function test_confirmation_is_blocked_when_invoice_remaining_dropped_meanwhile(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);
        $voucherId = $this->postJson('/api/rep/receipts', $this->payload(['amount' => 400]))->assertCreated()->json('data.id');

        // المكتب حصّل جزءاً من الفاتورة قبل تأكيد المسودة (المتبقي أصبح 300)
        $this->invoiceA->installments()->orderBy('installment_number')->first()->update([
            'paid_amount' => 300, 'remaining_amount' => 0, 'status' => SaleInstallment::STATUS_PAID,
        ]);

        Sanctum::actingAs($this->accountant, ['*']);
        $this->postJson("/api/vouchers/{$voucherId}/confirm")
            ->assertStatus(422);

        $this->assertSame(Voucher::STATUS_DRAFT, Voucher::findOrFail($voucherId)->status);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_rep_can_edit_and_delete_only_his_pending_drafts(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);
        $voucherId = $this->postJson('/api/rep/receipts', $this->payload(['amount' => 200]))->assertCreated()->json('data.id');

        $this->putJson("/api/rep/receipts/{$voucherId}", [
            'target_sale_id' => $this->invoiceA->id,
            'amount'         => 250,
            'payment_method' => 'cash',
            'notes'          => 'تعديل المبلغ',
        ])->assertOk()->assertJsonPath('data.amount', 250);

        $this->getJson('/api/rep/receipts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.id', $this->customer->id);

        // بعد التأكيد يُقفل التعديل والحذف
        Sanctum::actingAs($this->accountant, ['*']);
        $this->postJson("/api/vouchers/{$voucherId}/confirm")->assertOk();

        Sanctum::actingAs($this->repUser, ['*']);
        $this->putJson("/api/rep/receipts/{$voucherId}", [
            'target_sale_id' => $this->invoiceA->id,
            'amount'         => 100,
            'payment_method' => 'cash',
        ])->assertForbidden();
        $this->deleteJson("/api/rep/receipts/{$voucherId}")->assertForbidden();

        // مسودة جديدة قابلة للحذف
        $secondId = $this->postJson('/api/rep/receipts', $this->payload(['amount' => 50]))->assertCreated()->json('data.id');
        $this->deleteJson("/api/rep/receipts/{$secondId}")->assertOk();
        // حذف المندوب لمسودته نهائي (بلا أثر مالي)، فلا تظهر له كتحصيل "ألغاه المحاسب"
        $this->assertDatabaseMissing('vouchers', ['id' => $secondId]);
    }

    public function test_pending_collections_are_visible_to_rep_and_accountant_and_cancellation_is_not_silent(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);
        $targetedId = $this->postJson('/api/rep/receipts', $this->payload(['amount' => 200]))->assertCreated()->json('data.id');

        // بطاقة العميل تعرض مجموع التحصيلات بانتظار التأكيد مع بقاء الرصيد كما هو
        $this->getJson("/api/rep/customers/{$this->customer->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.pending_receipts_amount', 200)
            ->assertJsonPath('data.customer.current_balance', 1100);

        // شاشة السدادات والأقساط: شارة على أقساط الفاتورة المستهدفة فقط
        Sanctum::actingAs($this->accountant, ['*']);
        $rows = collect($this->getJson('/api/installments?tab=all&per_page=50')->assertOk()->json('data'));
        $this->assertSame(200.0, (float) $rows->firstWhere('sale_id', $this->invoiceA->id)['pending_rep_collection_amount']);
        $this->assertSame(0.0, (float) $rows->firstWhere('sale_id', $this->invoiceB->id)['pending_rep_collection_amount']);

        $weekly = collect($this->getJson('/api/installments/weekly-debt-report')->assertOk()->json('data.customers.0.installments'));
        $this->assertSame(200.0, (float) $weekly->firstWhere('sale_id', $this->invoiceA->id)['pending_rep_collection_amount']);

        // المحاسب يحذف المسودة (لم يستلم المبلغ): تبقى ظاهرة للمندوب بحالة ملغاة وغير قابلة للتعديل
        $this->deleteJson("/api/vouchers/{$targetedId}")->assertOk();

        Sanctum::actingAs($this->repUser, ['*']);
        $this->getJson('/api/rep/receipts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $targetedId)
            ->assertJsonPath('data.0.is_cancelled', true)
            ->assertJsonPath('data.0.status_label', 'ألغاه المحاسب')
            ->assertJsonPath('data.0.can_edit', false);

        // لا تظهر في تبويب "بانتظار التأكيد" ولا تُحتسب ضمن المعلّق
        $this->getJson('/api/rep/receipts?status=draft')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/rep/customers/{$this->customer->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.pending_receipts_amount', 0);
    }

    public function test_rep_cannot_collect_from_another_reps_customer_or_without_treasury(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $this->postJson('/api/rep/receipts', $this->payload([
            'customer_id' => $this->otherRepCustomer->id, 'target_sale_id' => null, 'amount' => 100,
        ]))->assertStatus(422)->assertJsonValidationErrors(['customer_id']);

        $this->postJson('/api/rep/receipts', $this->payload(['amount' => 100, 'payment_method' => 'bank']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method']);

        $this->getJson('/api/rep/summary')
            ->assertOk()
            ->assertJsonPath('data.collection_methods.cash', true)
            ->assertJsonPath('data.collection_methods.bank', false)
            ->assertJsonPath('data.pending_drafts.receipts', 0);
    }

    /**
     * @param  array<int, array{0: string, 1: float}>  $installments
     */
    private function makeInvoiceWithInstallments(string $invoiceDate, array $installments): Sale
    {
        $total = array_sum(array_column($installments, 1));

        $sale = Sale::create([
            'invoice_type' => 'sale',
            'status'       => Sale::STATUS_CONFIRMED,
            'store_id'     => $this->store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->accountant->id,
            'invoice_date' => $invoiceDate,
            'payment_type' => 'credit',
            'subtotal'     => $total,
            'grand_total'  => $total,
        ]);

        foreach ($installments as $index => [$dueDate, $amount]) {
            SaleInstallment::create([
                'sale_id'            => $sale->id,
                'customer_id'        => $this->customer->id,
                'installment_number' => $index + 1,
                'label'              => 'قسط ' . ($index + 1),
                'due_date'           => $dueDate,
                'amount'             => $amount,
                'paid_amount'        => 0,
                'remaining_amount'   => $amount,
                'status'             => SaleInstallment::STATUS_PENDING,
            ]);
        }

        return $sale;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'uuid'           => (string) Str::uuid(),
            'customer_id'    => $this->customer->id,
            'target_sale_id' => $this->invoiceA->id,
            'amount'         => 100,
            'payment_method' => 'cash',
            'notes'          => null,
        ], $overrides);
    }
}
