<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * اختبارات تقرير الأقساط الأسبوعي PDF: مطابقة المجاميع، ونطاق الفرع، والصلاحية، وتنبيه تحصيل المندوب
 */
class WeeklyDebtReportPdfTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeOne;
    private Store $storeTwo;
    private User $manager;
    private Customer $customer;
    private Customer $otherCustomer;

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

        Setting::set('sales_enable_installments', true, 'boolean', 'sales');

        $inventoryId = Account::where('code', Account::CODE_INVENTORY)->firstOrFail()->id;
        $this->storeOne = Store::create(['name' => 'مخزن أول', 'account_id' => $inventoryId, 'is_active' => true]);
        $this->storeTwo = Store::create(['name' => 'مخزن ثان', 'account_id' => $inventoryId, 'is_active' => true]);

        $this->manager = User::factory()->create(['store_id' => null, 'cost_center_id' => null]);
        $this->manager->givePermissionTo('installment.view');

        $customersId = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail()->id;
        $this->customer = Customer::create([
            'name' => 'صيدلية الشفاء', 'account_id' => $customersId, 'opening_balance' => 0, 'current_balance' => 0,
        ]);
        $this->otherCustomer = Customer::create([
            'name' => 'صيدلية النور', 'account_id' => $customersId, 'opening_balance' => 0, 'current_balance' => 0,
        ]);
    }

    public function test_report_columns_add_up_and_today_is_not_counted_twice(): void
    {
        $this->makeSale($this->customer, $this->storeOne, [[-3, 100], [0, 200], [7, 300], [8, 400]]);
        Sanctum::actingAs($this->manager, ['*']);

        $totals = $this->getJson('/api/installments/weekly-debt-report')->assertOk()->json('data.totals');

        $this->assertEquals(100, $totals['overdue_amount']);
        $this->assertEquals(200, $totals['due_today_amount']);
        $this->assertEquals(300, $totals['due_this_week_amount']);
        $this->assertEquals(400, $totals['future_amount']);
        $this->assertEquals(1000, $totals['total_scheduled_debt']);
    }

    public function test_pdf_covers_all_customers_and_summarizes_what_is_due(): void
    {
        $sale = $this->makeSale($this->customer, $this->storeOne, [[-12, 100], [0, 200], [8, 400]]);
        $this->makeSale($this->otherCustomer, $this->storeTwo, [[20, 300]]);
        $this->makePendingRepReceipt($sale, 50);

        Sanctum::actingAs($this->manager, ['*']);
        $data = $this->fetchPdfData('/api/installments/weekly-debt-report/pdf?search=' . urlencode('النور'));

        // البحث المتروك في الشاشة لا يُنقص التقرير
        $this->assertSame(2, $data['totals']['customers_count']);
        $this->assertEquals(1000, $data['totals']['total_scheduled_debt']);

        $this->assertCount(2, $data['dueInstallments']);
        $this->assertSame([-12, 0], array_column($data['dueInstallments'], 'days_until_due'));
        // تحصيل المندوب على الفاتورة يظهر عند أول قسط منها فقط
        $this->assertEquals([50, 0], array_column($data['dueInstallments'], 'pending_rep_amount'));

        $highlights = $data['highlights'];
        $this->assertSame([1, 1, 2, 4], [
            $highlights['overdue_count'], $highlights['week_count'], $highlights['future_count'], $highlights['installments_count'],
        ]);
        $this->assertSame(1, $highlights['due_customers_count']);
        $this->assertSame('صيدلية الشفاء', $highlights['oldest_overdue']['customer_name']);
        $this->assertEquals(50, $highlights['pending_rep_amount']);
        $this->assertNull($highlights['top_five_share']);
    }

    public function test_pdf_is_limited_to_the_user_store(): void
    {
        $this->makeSale($this->customer, $this->storeOne, [[1, 100]]);
        $this->makeSale($this->otherCustomer, $this->storeTwo, [[1, 900]]);

        $this->manager->update(['store_id' => $this->storeOne->id]);
        Sanctum::actingAs($this->manager->fresh(), ['*']);

        // محاولة طلب مخزن آخر من الرابط لا تتجاوز نطاق المستخدم
        $data = $this->fetchPdfData("/api/installments/weekly-debt-report/pdf?store_id={$this->storeTwo->id}");

        $this->assertEquals(100, $data['totals']['total_scheduled_debt']);
        $this->assertSame('صيدلية الشفاء', $data['customers'][0]['customer_name']);
    }

    public function test_pdf_is_generated_when_there_are_no_open_installments(): void
    {
        Sanctum::actingAs($this->manager, ['*']);

        $data = $this->fetchPdfData('/api/installments/weekly-debt-report/pdf');

        $this->assertSame(0, $data['totals']['customers_count']);
        $this->assertNull($data['highlights']['oldest_overdue']);
    }

    public function test_pdf_requires_installment_view_permission(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson('/api/installments/weekly-debt-report/pdf')->assertForbidden();
    }

    /**
     * طلب الملف والتحقق من أنه PDF فعلي، مع إرجاع البيانات التي بُني منها القالب
     *
     * @return array<string, mixed>
     */
    private function fetchPdfData(string $url): array
    {
        $data = [];
        View::composer('reports.weekly-debt', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        return $data;
    }

    /**
     * @param  array<int, array{0: int, 1: float}>  $installments  (فرق الأيام عن اليوم، المبلغ)
     */
    private function makeSale(Customer $customer, Store $store, array $installments): Sale
    {
        $total = array_sum(array_column($installments, 1));

        $sale = Sale::create([
            'invoice_type' => 'sale',
            'status'       => Sale::STATUS_CONFIRMED,
            'store_id'     => $store->id,
            'customer_id'  => $customer->id,
            'user_id'      => $this->manager->id,
            'invoice_date' => now()->subMonth()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => $total,
            'grand_total'  => $total,
        ]);

        foreach ($installments as $index => [$days, $amount]) {
            SaleInstallment::create([
                'sale_id'            => $sale->id,
                'customer_id'        => $customer->id,
                'installment_number' => $index + 1,
                'label'              => 'قسط ' . ($index + 1),
                'due_date'           => today()->addDays($days)->toDateString(),
                'amount'             => $amount,
                'paid_amount'        => 0,
                'remaining_amount'   => $amount,
                'status'             => SaleInstallment::STATUS_PENDING,
            ]);
        }

        return $sale;
    }

    private function makePendingRepReceipt(Sale $sale, float $amount): void
    {
        Voucher::create([
            'voucher_number'  => 'RV-PENDING-1',
            'voucher_type'    => 'receipt',
            'status'          => Voucher::STATUS_DRAFT,
            'source'          => Voucher::SOURCE_REP_APP,
            'target_sale_id'  => $sale->id,
            'account_id'      => $this->customer->account_id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $this->customer->id,
            'fund_account_id' => Account::where('code', Account::CODE_TREASURY)->firstOrFail()->id,
            'payment_method'  => 'cash',
            'amount'          => $amount,
            'voucher_date'    => today()->toDateString(),
            'user_id'         => $this->manager->id,
        ]);
    }
}
