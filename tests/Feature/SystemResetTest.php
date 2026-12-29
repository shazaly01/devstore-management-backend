<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemBatch;
use App\Models\ItemComponent;
use App\Models\ItemDisassembly;
use App\Models\ItemDisassemblyItem;
use App\Models\ItemMovement;
use App\Models\ItemPriceHistory;
use App\Models\ItemPriceHistoryMain;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\MaterialConsumption;
use App\Models\Message;
use App\Models\OpeningStock;
use App\Models\OpeningStockItem;
use App\Models\PriceList;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SaleInstallmentPayment;
use App\Models\SaleItem;
use App\Models\SaleItemBatch;
use App\Models\SalesRepresentative;
use App\Models\Sequence;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferItemBatch;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\SystemLicense;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use App\Services\OnlineBackupService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PriceListSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SystemResetTest extends TestCase
{
    use RefreshDatabase;

    private User $systemCore;
    private User $superAdmin;
    private User $admin;
    private User $dataEntry;
    private User $auditor;
    private string $superAdminPassword = 'ResetTestPassword123!';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
            CurrencySeeder::class,
            SettingSeeder::class,
            PriceListSeeder::class,
        ]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $this->systemCore = User::factory()->create([
            'username' => 'system_core',
            'email'    => 'system@core.internal',
            'password' => Hash::make('SystemSecureToken2026!'),
        ]);
        $this->systemCore->assignRole('Super Admin');

        $this->superAdmin = User::factory()->create([
            'username' => 'owner_super',
            'password' => Hash::make($this->superAdminPassword),
        ]);
        $this->superAdmin->assignRole('Super Admin');

        $this->admin = User::factory()->create([
            'username' => 'normal_admin',
            'password' => Hash::make('AdminPass123!'),
        ]);
        $this->admin->assignRole('Admin');

        $this->dataEntry = User::factory()->create([
            'username' => 'entry_user',
        ]);
        $this->dataEntry->assignRole('Data Entry');

        $this->auditor = User::factory()->create([
            'username' => 'auditor_user',
        ]);
        $this->auditor->assignRole('Auditor');
    }

    /**
     * بناء بيئة بيانات واقعية مترابطة عبر كافة الجداول التشغيلية والأساسية لاختبار ترتيب المفاتيح الأجنبية.
     *
     * @return array<string, mixed>
     */
    private function seedFullRealisticDataset(): array
    {
        $license = SystemLicense::create([
            'client_name'      => 'شركة الاختبار التجارية',
            'license_key'      => 'TEST-LICENSE-KEY-001',
            'expires_at'       => now()->addYear(),
            'last_verified_at' => now(),
            'is_active'        => true,
        ]);

        Setting::set('company_name', 'شركة الباندا للاختبار');

        $cashParent = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $bankParent = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $customerParent = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $supplierParent = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();
        $expenseParent = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $inventoryParent = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $employeeParent = Account::where('code', Account::CODE_EMPLOYEE_LOANS)->firstOrFail();
        $repParent = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();

        $customAccount = Account::create([
            'parent_id'       => $cashParent->id,
            'name'            => 'خزينة فرعية اختبارية',
            'code'            => '110101',
            'type'            => 'cash',
            'is_system'       => false,
            'nature'          => 'debit',
            'opening_balance' => 5000.00,
            'current_balance' => 7500.00,
        ]);

        $cashParent->update([
            'opening_balance' => 1000.00,
            'current_balance' => 2500.00,
        ]);

        $parentCostCenter = CostCenter::create([
            'code'      => 'CC-01',
            'name'      => 'الإدارة الرئيسية',
            'is_active' => true,
        ]);

        $childCostCenter = CostCenter::create([
            'parent_id' => $parentCostCenter->id,
            'code'      => 'CC-0101',
            'name'      => 'الفرع الأول',
            'is_active' => true,
        ]);

        $storeA = Store::create([
            'name'            => 'المخزن الرئيسي',
            'account_id'      => $inventoryParent->id,
            'cost_center_id'  => $childCostCenter->id,
            'opening_balance' => 1000.00,
            'current_balance' => 3000.00,
            'is_active'       => true,
        ]);

        $storeB = Store::create([
            'name'            => 'مخزن الفرع',
            'account_id'      => $inventoryParent->id,
            'cost_center_id'  => $childCostCenter->id,
            'opening_balance' => 500.00,
            'current_balance' => 1200.00,
            'is_active'       => true,
        ]);

        $treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $customAccount->id,
            'opening_balance' => 200.00,
            'current_balance' => 900.00,
            'is_active'       => true,
        ]);

        $bank = Bank::create([
            'name'            => 'بنك الخرطوم',
            'account_id'      => $bankParent->id,
            'opening_balance' => 1500.00,
            'current_balance' => 4500.00,
            'is_active'       => true,
        ]);

        $expense = Expense::create([
            'name'            => 'كهرباء',
            'account_id'      => $expenseParent->id,
            'opening_balance' => 50.00,
            'current_balance' => 300.00,
            'is_active'       => true,
        ]);

        $rep = SalesRepresentative::create([
            'code'            => 'REP-01',
            'name'            => 'مندوب أول',
            'account_id'      => $repParent->id,
            'opening_balance' => 100.00,
            'current_balance' => 400.00,
            'is_active'       => true,
        ]);

        $priceListA = PriceList::findOrFail(1);
        $customPriceList = PriceList::create([
            'name'       => 'قائمة خاصة للاختبار',
            'is_default' => false,
        ]);

        $customer = Customer::create([
            'name'                    => 'عميل اختباري',
            'account_id'              => $customerParent->id,
            'price_list_id'           => $customPriceList->id,
            'sales_representative_id' => $rep->id,
            'opening_balance'         => 300.00,
            'current_balance'         => 800.00,
        ]);

        $supplier = Supplier::create([
            'name'            => 'مورد اختباري',
            'account_id'      => $supplierParent->id,
            'opening_balance' => 400.00,
            'current_balance' => 1100.00,
        ]);

        $employee = Employee::create([
            'name'            => 'موظف اختباري',
            'account_id'      => $employeeParent->id,
            'opening_balance' => 250.00,
            'current_balance' => 600.00,
            'is_active'       => true,
        ]);

        // ربط المستخدم المنفّذ والمستخدم الآخر ببيانات أساسية وأرصدة للتحقق من فك الربط وتنظيف الصلاحيات
        $this->superAdmin->forceFill([
            'store_id'                => $storeA->id,
            'treasury_id'             => $treasury->id,
            'bank_id'                 => $bank->id,
            'cost_center_id'          => $childCostCenter->id,
            'sales_representative_id' => $rep->id,
            'employee_id'             => $employee->id,
            'opening_balance'         => 100.00,
            'current_balance'         => 350.00,
        ])->save();

        $this->admin->forceFill([
            'store_id'                => $storeA->id,
            'treasury_id'             => $treasury->id,
            'bank_id'                 => $bank->id,
            'cost_center_id'          => $childCostCenter->id,
            'sales_representative_id' => $rep->id,
            'opening_balance'         => 50.00,
            'current_balance'         => 150.00,
        ])->save();
        $this->admin->givePermissionTo('dashboard.view');

        $parentCategory = Category::create(['name' => 'أقسام رئيسية', 'path' => '1']);
        $childCategory = Category::create([
            'parent_id' => $parentCategory->id,
            'name'      => 'فرع أدوية',
            'path'      => $parentCategory->id . '/2',
        ]);

        $unit = Unit::create(['name' => 'قطعة', 'short_name' => 'ق']);
        $currency = Currency::firstOrFail();

        $itemParent = Item::create([
            'category_id'          => $childCategory->id,
            'purchase_currency_id' => $currency->id,
            'name'                 => 'صنف رئيسي',
            'item_type'            => 'product',
            'base_unit_id'         => $unit->id,
            'is_active'            => true,
        ]);

        $itemChild = Item::create([
            'category_id'  => $childCategory->id,
            'name'         => 'مادة خام',
            'item_type'    => 'product',
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $itemUnitParent = ItemUnit::create([
            'item_id'           => $itemParent->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 10,
            'price'             => 15,
        ]);

        $itemUnitChild = ItemUnit::create([
            'item_id'           => $itemChild->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 4,
            'price'             => 6,
        ]);

        ItemBarcode::create([
            'item_id'      => $itemParent->id,
            'item_unit_id' => $itemUnitParent->id,
            'barcode'      => 'BAR-10001',
        ]);

        ItemUnitPrice::create([
            'item_id'       => $itemParent->id,
            'item_unit_id'  => $itemUnitParent->id,
            'price_list_id' => $priceListA->id,
            'price'         => 14.00,
        ]);

        ItemComponent::create([
            'parent_item_id' => $itemParent->id,
            'child_item_id'  => $itemChild->id,
            'quantity'       => 2.000,
        ]);

        $stock = ItemStock::create([
            'item_id'          => $itemParent->id,
            'store_id'         => $storeA->id,
            'current_quantity' => 25.0000,
            'reorder_level'    => 7.0000,
        ]);

        $batchA = ItemBatch::create([
            'item_id'          => $itemParent->id,
            'store_id'         => $storeA->id,
            'supplier_id'      => $supplier->id,
            'batch_number'     => 'LOT-A',
            'expiry_date'      => now()->addMonths(6)->toDateString(),
            'current_quantity' => 20.0000,
            'unit_cost'        => 10.0000,
        ]);

        $batchB = ItemBatch::create([
            'item_id'          => $itemParent->id,
            'store_id'         => $storeB->id,
            'supplier_id'      => $supplier->id,
            'batch_number'     => 'LOT-A',
            'expiry_date'      => now()->addMonths(6)->toDateString(),
            'current_quantity' => 5.0000,
            'unit_cost'        => 10.0000,
        ]);

        $fiscalYear = FiscalYear::create([
            'name'       => 'FY-2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $journalEntry = JournalEntry::create([
            'entry_number'   => 'JE-2026-00001',
            'entry_date'     => '2026-06-01',
            'type'           => 'closing',
            'notes'          => 'قيد إقفال اختباري',
            'user_id'        => $this->superAdmin->id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);

        $fiscalYear->update([
            'status'                   => FiscalYear::STATUS_CLOSED,
            'closed_at'                => now(),
            'closed_by'                => $this->superAdmin->id,
            'closing_journal_entry_id' => $journalEntry->id,
        ]);

        JournalEntryLine::create([
            'journal_entry_id' => $journalEntry->id,
            'account_id'       => $customAccount->id,
            'cost_center_id'   => $childCostCenter->id,
            'debit'            => 100.00,
            'credit'           => 0.00,
        ]);

        $voucher = Voucher::create([
            'voucher_type'            => 'receipt',
            'voucher_sequence'        => 1,
            'voucher_number'          => 'REC-2026-00001',
            'account_id'              => $customerParent->id,
            'cost_center_id'          => $childCostCenter->id,
            'sales_representative_id' => $rep->id,
            'payment_method'          => 'cash',
            'fund_account_id'         => $customAccount->id,
            'amount'                  => 100.00,
            'voucher_date'            => now(),
            'user_id'                 => $this->superAdmin->id,
            'journal_entry_id'        => $journalEntry->id,
        ]);

        $sale = Sale::create([
            'invoice_type'                 => 'sale',
            'invoice_sequence'             => 1,
            'invoice_number'               => 'INV-2026-00001',
            'store_id'                     => $storeA->id,
            'cost_center_id'               => $childCostCenter->id,
            'customer_id'                  => $customer->id,
            'sales_representative_id'      => $rep->id,
            'collection_representative_id' => $rep->id,
            'user_id'                      => $this->superAdmin->id,
            'journal_entry_id'             => $journalEntry->id,
            'invoice_date'                 => now(),
            'payment_type'                 => 'credit',
            'subtotal'                     => 100.00,
            'grand_total'                  => 100.00,
        ]);

        Sale::create([
            'invoice_type'     => 'return',
            'invoice_sequence' => 1,
            'invoice_number'   => 'SR-2026-00001',
            'parent_id'        => $sale->id,
            'store_id'         => $storeA->id,
            'customer_id'      => $customer->id,
            'user_id'          => $this->superAdmin->id,
            'invoice_date'     => now(),
            'payment_type'     => 'credit',
            'subtotal'         => 20.00,
            'grand_total'      => 20.00,
        ]);

        $saleItem = SaleItem::create([
            'sale_id'      => $sale->id,
            'item_id'      => $itemParent->id,
            'item_unit_id' => $itemUnitParent->id,
            'item_batch_id' => $batchA->id,
            'quantity'     => 2,
            'unit_price'   => 50,
            'subtotal'     => 100,
            'grand_total'  => 100,
        ]);

        SaleItemBatch::create([
            'sale_id'       => $sale->id,
            'sale_item_id'  => $saleItem->id,
            'item_batch_id' => $batchA->id,
            'batch_number'  => 'LOT-A',
            'expiry_date'   => $batchA->expiry_date,
            'quantity'      => 2,
            'unit_factor'   => 1,
            'base_quantity' => 2,
        ]);

        $installment = SaleInstallment::create([
            'sale_id'            => $sale->id,
            'customer_id'        => $customer->id,
            'installment_number' => 1,
            'label'              => 'Pay 1',
            'due_date'           => now()->addWeek()->toDateString(),
            'amount'             => 100.00,
            'remaining_amount'   => 50.00,
            'paid_amount'        => 50.00,
            'status'             => 'partial',
        ]);

        SaleInstallmentPayment::create([
            'sale_installment_id' => $installment->id,
            'voucher_id'          => $voucher->id,
            'sale_id'             => $sale->id,
            'customer_id'         => $customer->id,
            'amount'              => 50.00,
            'payment_date'        => now()->toDateString(),
        ]);

        $purchase = Purchase::create([
            'invoice_type'     => 'purchase',
            'invoice_sequence' => 1,
            'invoice_number'   => 'PUR-2026-00001',
            'store_id'         => $storeA->id,
            'cost_center_id'   => $childCostCenter->id,
            'supplier_id'      => $supplier->id,
            'user_id'          => $this->superAdmin->id,
            'journal_entry_id' => $journalEntry->id,
            'invoice_date'     => now(),
            'payment_type'     => 'cash',
            'subtotal'         => 100.00,
            'grand_total'      => 100.00,
        ]);

        Purchase::create([
            'invoice_type'     => 'return',
            'invoice_sequence' => 1,
            'invoice_number'   => 'PR-2026-00001',
            'parent_id'        => $purchase->id,
            'store_id'         => $storeA->id,
            'supplier_id'      => $supplier->id,
            'user_id'          => $this->superAdmin->id,
            'invoice_date'     => now(),
            'payment_type'     => 'cash',
            'subtotal'         => 10.00,
            'grand_total'      => 10.00,
        ]);

        PurchaseItem::create([
            'purchase_id'   => $purchase->id,
            'item_id'       => $itemParent->id,
            'item_unit_id'  => $itemUnitParent->id,
            'item_batch_id' => $batchA->id,
            'quantity'      => 10,
            'unit_cost'     => 10,
            'subtotal'      => 100,
            'grand_total'   => 100,
        ]);

        $transfer = StockTransfer::create([
            'transfer_number'     => 'TRF-2026-00001',
            'transfer_date'       => now()->toDateString(),
            'from_store_id'       => $storeA->id,
            'to_store_id'         => $storeB->id,
            'from_cost_center_id' => $childCostCenter->id,
            'to_cost_center_id'   => $childCostCenter->id,
            'status'              => 'confirmed',
            'total_cost'          => 50.00,
            'journal_entry_id'    => $journalEntry->id,
            'user_id'             => $this->superAdmin->id,
        ]);

        $transferItem = StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'item_id'           => $itemParent->id,
            'item_unit_id'      => $itemUnitParent->id,
            'item_batch_id'     => $batchA->id,
            'quantity'          => 5,
            'unit_factor'       => 1,
            'base_quantity'     => 5,
            'unit_cost'         => 10,
            'total_cost'        => 50,
        ]);

        StockTransferItemBatch::create([
            'stock_transfer_id'      => $transfer->id,
            'stock_transfer_item_id' => $transferItem->id,
            'from_item_batch_id'     => $batchA->id,
            'to_item_batch_id'       => $batchB->id,
            'batch_number'           => 'LOT-A',
            'expiry_date'            => $batchA->expiry_date,
            'quantity'               => 5,
            'unit_factor'            => 1,
            'base_quantity'          => 5,
            'unit_cost'              => 10,
        ]);

        $adjustment = StockAdjustment::create([
            'adjustment_sequence' => 1,
            'adjustment_number'   => 'ADJ-2026-00001',
            'store_id'            => $storeA->id,
            'adjustment_date'     => now(),
            'user_id'             => $this->superAdmin->id,
            'journal_entry_id'    => $journalEntry->id,
        ]);

        StockAdjustmentItem::create([
            'stock_adjustment_id' => $adjustment->id,
            'item_id'             => $itemParent->id,
            'item_unit_id'        => $itemUnitParent->id,
            'item_batch_id'       => $batchA->id,
            'book_quantity'       => 20,
            'physical_quantity'   => 25,
            'quantity_difference' => 5,
            'unit_cost'           => 10,
        ]);

        $opening = OpeningStock::create([
            'opening_number'   => 'OS-2026-00001',
            'store_id'         => $storeA->id,
            'opening_date'     => now(),
            'journal_entry_id' => $journalEntry->id,
            'user_id'          => $this->superAdmin->id,
        ]);

        OpeningStockItem::create([
            'opening_stock_id' => $opening->id,
            'item_id'          => $itemParent->id,
            'item_unit_id'     => $itemUnitParent->id,
            'item_batch_id'    => $batchA->id,
            'quantity'         => 10,
            'unit_cost'        => 10,
            'subtotal'         => 100,
        ]);

        $disassembly = ItemDisassembly::create([
            'document_number'     => 'DIS-2026-00001',
            'disassembly_date'    => now()->toDateString(),
            'store_id'            => $storeA->id,
            'source_item_id'      => $itemParent->id,
            'source_item_unit_id' => $itemUnitParent->id,
            'source_quantity'     => 1,
            'source_unit_cost'    => 10,
            'source_total_cost'   => 10,
            'user_id'             => $this->superAdmin->id,
        ]);

        ItemDisassemblyItem::create([
            'item_disassembly_id' => $disassembly->id,
            'item_id'             => $itemChild->id,
            'item_unit_id'        => $itemUnitChild->id,
            'quantity'            => 2,
            'expected_unit_price' => 6.0000,
            'cost_percentage'     => 100.0000,
            'unit_cost'           => 5,
            'total_cost'          => 10,
        ]);

        MaterialConsumption::create([
            'store_id'         => $storeA->id,
            'user_id'          => $this->superAdmin->id,
            'item_id'          => $itemChild->id,
            'item_unit_id'     => $itemUnitChild->id,
            'journal_entry_id' => $journalEntry->id,
            'quantity'         => 1,
        ]);

        ItemMovement::create([
            'item_id'       => $itemParent->id,
            'store_id'      => $storeA->id,
            'item_unit_id'  => $itemUnitParent->id,
            'item_batch_id' => $batchA->id,
            'movement_type' => 'purchase',
            'document_no'   => 'PUR-2026-00001',
            'unit_name_used' => 'قطعة',
            'quantity'      => 10,
            'unit_factor'   => 1,
            'base_quantity' => 10,
            'cost_price'    => 10,
            'user_id'       => $this->superAdmin->id,
        ]);

        $priceMainA = ItemPriceHistoryMain::create([
            'batch_code'  => 'PRC-BATCH-001',
            'category_id' => $childCategory->id,
            'currency_id' => $currency->id,
            'change_type' => 'bulk_reprice',
            'user_id'     => $this->superAdmin->id,
        ]);

        $priceMainB = ItemPriceHistoryMain::create([
            'batch_code'       => 'PRC-BATCH-002',
            'category_id'      => $childCategory->id,
            'currency_id'      => $currency->id,
            'change_type'      => 'rollback',
            'rollback_main_id' => $priceMainA->id,
            'user_id'          => $this->superAdmin->id,
        ]);

        ItemPriceHistory::create([
            'item_price_history_main_id' => $priceMainB->id,
            'batch_id'                   => (string) Str::uuid(),
            'item_id'                    => $itemParent->id,
            'item_unit_id'               => $itemUnitParent->id,
            'price_list_id'              => $priceListA->id,
            'old_price'                  => 12,
            'new_price'                  => 14,
            'currency_id'                => $currency->id,
            'user_id'                    => $this->superAdmin->id,
        ]);

        ExchangeRate::create([
            'currency_id' => $currency->id,
            'rate'        => 600.0000,
            'rate_date'   => now()->toDateString(),
            'user_id'     => $this->superAdmin->id,
        ]);

        Message::create([
            'content'   => 'رسالة اختبارية',
            'phone'     => '249123456789',
            'type'      => 'individual',
            'status'    => 'sent',
            'sender_id' => $this->superAdmin->id,
        ]);

        Sequence::updateOrCreate(
            ['scope_key' => 'sales_invoice:cc_' . $childCostCenter->id . ':FY-' . $fiscalYear->id],
            [
                'model'           => Sequence::MODEL_SALES_INVOICE,
                'cost_center_id'  => $childCostCenter->id,
                'fiscal_year_id'  => $fiscalYear->id,
                'period_year'     => 2026,
                'format'          => '{PREFIX}-INV-{Y}-{00000}',
                'reset_frequency' => Sequence::RESET_YEARLY,
                'next_value'      => 99,
            ]
        );

        return [
            'license'       => $license,
            'customAccount' => $customAccount,
            'stock'         => $stock,
            'fiscalYear'    => $fiscalYear,
        ];
    }

    public function test_permission_seeder_excludes_setting_reset_from_non_super_admin_roles(): void
    {
        $adminRole = Role::where('name', 'Admin')->where('guard_name', 'api')->firstOrFail();
        $dataEntryRole = Role::where('name', 'Data Entry')->where('guard_name', 'api')->firstOrFail();
        $auditorRole = Role::where('name', 'Auditor')->where('guard_name', 'api')->firstOrFail();

        $this->assertFalse($adminRole->hasPermissionTo('setting.reset'));
        $this->assertFalse($dataEntryRole->hasPermissionTo('setting.reset'));
        $this->assertFalse($auditorRole->hasPermissionTo('setting.reset'));

        // إعادة تشغيل الـ Seeder للتأكد من استمرار الاستثناء
        $this->seed(PermissionSeeder::class);

        $this->assertFalse($adminRole->fresh()->hasPermissionTo('setting.reset'));
    }

    public function test_unauthorized_roles_receive_403_for_preview_and_execute(): void
    {
        foreach ([$this->admin, $this->dataEntry, $this->auditor] as $user) {
            Sanctum::actingAs($user, ['*']);

            $this->getJson('/api/settings/reset/preview?mode=transactions_only')
                ->assertForbidden();

            // يجب إرجاع 403 فوراً حتى عند إرسال جسم فارغ
            $this->postJson('/api/settings/reset', [])
                ->assertForbidden();
        }
    }

    public function test_validation_rejects_wrong_password_or_mismatched_confirmation_phrase(): void
    {
        $this->mock(OnlineBackupService::class, function ($mock) {
            $mock->shouldNotReceive('generateBackup');
        });

        Sanctum::actingAs($this->superAdmin, ['*']);

        $this->postJson('/api/settings/reset', [
            'mode'                => 'transactions_only',
            'password'            => 'wrong-password',
            'confirmation_phrase' => 'RESET-TRANSACTIONS',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->postJson('/api/settings/reset', [
            'mode'                => 'full',
            'password'            => $this->superAdminPassword,
            'confirmation_phrase' => 'RESET-TRANSACTIONS',
        ])->assertStatus(422)->assertJsonValidationErrors(['confirmation_phrase']);

        $this->postJson('/api/settings/reset', [
            'mode'                => 'transactions_only',
            'password'            => $this->superAdminPassword,
            'confirmation_phrase' => 'reset-transactions',
        ])->assertStatus(422)->assertJsonValidationErrors(['confirmation_phrase']);
    }

    public function test_reset_aborts_completely_when_mandatory_backup_fails(): void
    {
        $this->seedFullRealisticDataset();

        $this->mock(OnlineBackupService::class, function ($mock) {
            $mock->shouldReceive('generateBackup')
                ->once()
                ->andThrow(new \RuntimeException('فشل الوصول إلى القرص'));
        });

        Sanctum::actingAs($this->superAdmin, ['*']);

        $this->postJson('/api/settings/reset', [
            'mode'                => 'transactions_only',
            'password'            => $this->superAdminPassword,
            'confirmation_phrase' => 'RESET-TRANSACTIONS',
        ])->assertStatus(500);

        // يجب أن تبقى جميع السجلات سليمة دون أي حذف
        $this->assertDatabaseCount('sales', 2);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('items', 2);
    }

    public function test_reset_returns_409_when_lock_is_already_held(): void
    {
        $lock = Cache::lock('system_reset_lock', 60);
        $this->assertTrue($lock->get());

        try {
            $this->mock(OnlineBackupService::class, function ($mock) {
                $mock->shouldNotReceive('generateBackup');
            });

            Sanctum::actingAs($this->superAdmin, ['*']);

            $this->postJson('/api/settings/reset', [
                'mode'                => 'transactions_only',
                'password'            => $this->superAdminPassword,
                'confirmation_phrase' => 'RESET-TRANSACTIONS',
            ])->assertStatus(409);
        } finally {
            $lock->release();
        }
    }

    public function test_preview_returns_expected_structure_and_counts(): void
    {
        $this->seedFullRealisticDataset();
        Sanctum::actingAs($this->superAdmin, ['*']);

        $partialPreview = $this->getJson('/api/settings/reset/preview?mode=transactions_only')
            ->assertOk()
            ->json('data');

        $this->assertSame('transactions_only', $partialPreview['mode']);
        $this->assertSame('RESET-TRANSACTIONS', $partialPreview['confirmation_phrase']);
        $this->assertGreaterThan(0, $partialPreview['summary']['total_records_to_delete']);
        $this->assertGreaterThan(0, $partialPreview['summary']['total_records_to_reset']);

        $fullPreview = $this->getJson('/api/settings/reset/preview?mode=full')
            ->assertOk()
            ->json('data');

        $this->assertSame('full', $fullPreview['mode']);
        $this->assertSame('RESET-ALL-SYSTEM', $fullPreview['confirmation_phrase']);
        $this->assertGreaterThan(
            $partialPreview['summary']['total_records_to_delete'],
            $fullPreview['summary']['total_records_to_delete']
        );
    }

    public function test_transactions_only_reset_clears_operations_and_preserves_master_data(): void
    {
        $dataset = $this->seedFullRealisticDataset();
        $expectedBackupFile = 'test_db_backup_partial.sql.gz';

        $this->mock(OnlineBackupService::class, function ($mock) use ($expectedBackupFile) {
            $mock->shouldReceive('generateBackup')
                ->once()
                ->andReturn([
                    'success'  => true,
                    'filename' => $expectedBackupFile,
                ]);
        });

        $actorToken = $this->superAdmin->createToken('actor_token');
        $otherToken = $this->admin->createToken('other_token');

        $response = $this->withToken($actorToken->plainTextToken)
            ->postJson('/api/settings/reset', [
                'mode'                => 'transactions_only',
                'password'            => $this->superAdminPassword,
                'confirmation_phrase' => 'RESET-TRANSACTIONS',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.mode', 'transactions_only')
            ->assertJsonPath('data.backup_file', $expectedBackupFile);

        // التحقق من تفريغ كافة جداول الحركات
        foreach ([
            'sale_item_batches', 'sale_installment_payments', 'sale_installments', 'sale_items', 'sales',
            'purchase_items', 'purchases',
            'stock_transfer_item_batches', 'stock_transfer_items', 'stock_transfers',
            'stock_adjustment_items', 'stock_adjustments',
            'opening_stock_items', 'opening_stocks',
            'item_disassembly_items', 'item_disassemblies',
            'material_consumptions', 'item_movements', 'item_batches',
            'vouchers', 'journal_entry_lines', 'journal_entries',
            'item_price_histories', 'item_price_history_mains',
            'exchange_rates', 'messages',
        ] as $emptyTable) {
            $this->assertSame(0, DB::table($emptyTable)->count(), "Expected table {$emptyTable} to be empty.");
        }

        // بقاء البيانات الأساسية مع تصفير الأرصدة
        $this->assertDatabaseCount('items', 2);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseCount('sales_representatives', 1);
        $this->assertDatabaseCount('stores', 2);
        $this->assertDatabaseCount('treasuries', 1);
        $this->assertDatabaseCount('banks', 1);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseCount('cost_centers', 2);
        $this->assertDatabaseHas('accounts', ['code' => '110101', 'opening_balance' => 0.00, 'current_balance' => 0.00]);
        $this->assertDatabaseHas('customers', ['opening_balance' => 0.00, 'current_balance' => 0.00]);
        $this->assertDatabaseHas('suppliers', ['opening_balance' => 0.00, 'current_balance' => 0.00]);
        $this->assertDatabaseHas('stores', ['opening_balance' => 0.00, 'current_balance' => 0.00]);
        $this->assertDatabaseHas('users', ['id' => $this->superAdmin->id, 'opening_balance' => 0.0000, 'current_balance' => 0.0000]);

        // تصفير الكمية مع الحفاظ على حد إعادة الطلب
        $stockFresh = $dataset['stock']->fresh();
        $this->assertEquals(0.0, (float) $stockFresh->current_quantity);
        $this->assertEquals(7.0, (float) $stockFresh->reorder_level);

        // إعادة فتح السنة المالية وتصفير الإقفال
        $fyFresh = $dataset['fiscalYear']->fresh();
        $this->assertSame(FiscalYear::STATUS_OPEN, $fyFresh->status);
        $this->assertNull($fyFresh->closed_at);
        $this->assertNull($fyFresh->closed_by);
        $this->assertNull($fyFresh->closing_journal_entry_id);

        // حماية الترخيص والإعدادات والعملات
        $this->assertDatabaseHas('system_licenses', ['id' => $dataset['license']->id]);
        $this->assertSame('شركة الباندا للاختبار', Setting::get('company_name'));
        $this->assertGreaterThanOrEqual(4, Currency::count());

        // إلغاء توكن الآخرين وإبقاء توكن المنفّذ فقط
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $actorToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);

        // إعادة مزامنة التسلسلات لتبدأ من 1
        $this->assertGreaterThan(0, Sequence::count());
        $this->assertSame(0, Sequence::where('next_value', '!=', 1)->count());
    }

    public function test_full_reset_wipes_master_data_and_restores_system_skeleton(): void
    {
        $dataset = $this->seedFullRealisticDataset();
        $expectedBackupFile = 'test_db_backup_full.sql.gz';

        $this->mock(OnlineBackupService::class, function ($mock) use ($expectedBackupFile) {
            $mock->shouldReceive('generateBackup')
                ->once()
                ->andReturn([
                    'success'  => true,
                    'filename' => $expectedBackupFile,
                ]);
        });

        $actorToken = $this->superAdmin->createToken('actor_token');
        $otherToken = $this->admin->createToken('other_token');

        $response = $this->withToken($actorToken->plainTextToken)
            ->postJson('/api/settings/reset', [
                'mode'                => 'full',
                'password'            => $this->superAdminPassword,
                'confirmation_phrase' => 'RESET-ALL-SYSTEM',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.mode', 'full')
            ->assertJsonPath('data.backup_file', $expectedBackupFile);

        foreach ([
            'sales', 'purchases', 'vouchers', 'journal_entries', 'item_batches', 'item_movements',
            'stock_transfers', 'stock_adjustments', 'opening_stocks', 'item_disassemblies',
            'material_consumptions', 'item_price_histories', 'item_price_history_mains',
            'exchange_rates', 'messages',
            'item_stocks', 'item_components', 'item_barcodes', 'item_unit_prices', 'item_units',
            'items', 'categories', 'units', 'customers', 'suppliers', 'employees',
            'sales_representatives', 'treasuries', 'banks', 'expenses', 'stores',
            'cost_centers', 'fiscal_years',
        ] as $emptyTable) {
            $this->assertSame(0, DB::table($emptyTable)->count(), "Expected table {$emptyTable} to be empty.");
        }

        // الحسابات السيادية الـ 36 باقية بأرصدة صفرية وحسابات العملاء المضافة محذوفة
        $this->assertSame(0, DB::table('accounts')->where('is_system', false)->count());
        $this->assertSame(36, DB::table('accounts')->where('is_system', true)->count());
        $this->assertSame(
            0,
            DB::table('accounts')
                ->where('opening_balance', '!=', 0)
                ->orWhere('current_balance', '!=', 0)
                ->count()
        );

        // بقاء system_core والمنفّذ فقط وتصفير الروابط والأرصدة
        $remainingUserIds = DB::table('users')->pluck('id')->all();
        sort($remainingUserIds);
        $expectedIds = [$this->systemCore->id, $this->superAdmin->id];
        sort($expectedIds);
        $this->assertSame($expectedIds, $remainingUserIds);

        $actorFresh = $this->superAdmin->fresh();
        $this->assertNull($actorFresh->store_id);
        $this->assertNull($actorFresh->treasury_id);
        $this->assertNull($actorFresh->bank_id);
        $this->assertNull($actorFresh->cost_center_id);
        $this->assertNull($actorFresh->sales_representative_id);
        $this->assertNull($actorFresh->employee_id);
        $this->assertEquals(0.0, (float) $actorFresh->opening_balance);
        $this->assertEquals(0.0, (float) $actorFresh->current_balance);

        // تنظيف ارتباطات Spatie اليتيمة للمستخدمين المحذوفين
        $this->assertSame(
            0,
            DB::table('model_has_roles')
                ->where('model_type', (new User())->getMorphClass())
                ->whereNotIn('model_id', $expectedIds)
                ->count()
        );
        $this->assertSame(
            0,
            DB::table('model_has_permissions')
                ->where('model_type', (new User())->getMorphClass())
                ->whereNotIn('model_id', $expectedIds)
                ->count()
        );

        // إعادة قوائم الأسعار الافتراضية وحماية الترخيص والإعدادات والعملات
        $this->assertSame([1, 2], DB::table('price_lists')->orderBy('id')->pluck('id')->all());
        $this->assertDatabaseHas('system_licenses', ['id' => $dataset['license']->id]);
        $this->assertSame('شركة الباندا للاختبار', Setting::get('company_name'));
        $this->assertGreaterThanOrEqual(4, Currency::count());

        // التوكنات والتسلسلات
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $actorToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
        $this->assertGreaterThan(0, Sequence::count());
        $this->assertSame(0, Sequence::where('next_value', '!=', 1)->count());
    }

    public function test_roles_permissions_endpoint_displays_translated_reset_permission(): void
    {
        Sanctum::actingAs($this->superAdmin, ['*']);

        $modules = $this->getJson('/api/roles/permissions')
            ->assertOk()
            ->json('modules');

        $found = null;
        foreach ($modules as $module) {
            foreach ($module['groups'] as $group) {
                if ($group['key'] === 'setting') {
                    foreach ($group['permissions'] as $perm) {
                        if ($perm['name'] === 'setting.reset') {
                            $found = $perm;
                        }
                    }
                }
            }
        }

        $this->assertNotNull($found);
        $this->assertSame('تصفير البيانات', $found['action_display']);
    }
}
