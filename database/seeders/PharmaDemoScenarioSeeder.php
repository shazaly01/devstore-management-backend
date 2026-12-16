<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ItemBatch;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\FiscalYearService;
use App\Services\InstallmentService;
use App\Services\ItemService;
use App\Services\OpeningStockService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\StockAdjustmentService;
use App\Services\SubLedgerOpeningBalanceService;
use App\Services\VoucherService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PharmaDemoScenarioSeeder extends Seeder
{
    /**
     * بذر سيناريو شركة الأدوية الكامل عبر خدمات النظام الفعلية
     * مع إبقاء السنة المالية 2026 مفتوحة للمعاينة والتجربة اليدوية من الواجهة الأمامية.
     */
    public function run(): void
    {
        // 1. تشغيل البذور الأساسية المرجعية بأمان
        $this->call([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
            CurrencySeeder::class,
            SettingSeeder::class,
            SequenceSeeder::class,
            PriceListSeeder::class,
        ]);

        if (!User::where('username', 'superadmin')->exists()) {
            $this->call(UserSeeder::class);
        }

        // منع التكرار في حال تم تشغيل السيناريو مسبقاً على نفس القاعدة
        if (Store::where('name', 'المخزن الرئيسي للأدوية')->exists()) {
            if ($this->command) {
                $this->command->warn('تم العثور على بيانات سيناريو شركة الأدوية مسبقاً؛ تم تخطي إعادة الإنشاء لمنع التكرار.');
            }
            return;
        }

        $superAdmin = User::where('username', 'superadmin')->firstOrFail();

        // 2. تفعيل إعدادات قطاع الأدوية (التشغيلات، منع بيع المنتهي، الأقساط، المناديب)
        Setting::set('inventory_enable_batches', true, 'boolean');
        Setting::set('inventory_block_expired_sale', true, 'boolean');
        Setting::set('pos_allow_negative_sale', false, 'boolean');
        Setting::set('sales_enable_installments', true, 'boolean');
        Setting::set('sales_enable_representatives', true, 'boolean');

        $fiscalYearService = app(FiscalYearService::class);
        $openingBalanceService = app(SubLedgerOpeningBalanceService::class);
        $itemService = app(ItemService::class);
        $openingStockService = app(OpeningStockService::class);
        $purchaseService = app(PurchaseService::class);
        $stockAdjustmentService = app(StockAdjustmentService::class);
        $saleService = app(SaleService::class);
        $installmentService = app(InstallmentService::class);
        $voucherService = app(VoucherService::class);

        $previousUser = Auth::user();
        Auth::setUser($superAdmin);

        try {
            DB::transaction(function () use (
                $superAdmin,
                $fiscalYearService,
                $openingBalanceService,
                $itemService,
                $openingStockService,
                $purchaseService,
                $stockAdjustmentService,
                $saleService,
                $installmentService,
                $voucherService
            ) {
                // =========================================================================
                // المرحلة 1: التهيئة والأرصدة الافتتاحية (السنة المالية 2026 مفتوحة)
                // =========================================================================
                $fiscalYearService->createFiscalYear([
                    'name'       => 'السنة المالية 2026',
                    'start_date' => '2026-01-01',
                    'end_date'   => '2026-12-31',
                    'status'     => 'open',
                    'notes'      => 'سنة اختبار شركة الأدوية (مفتوحة للمراجعة والإقفال اليدوي من الواجهة)',
                ], $superAdmin->id);

                $ccDist = CostCenter::create([
                    'code'      => 'CC-DIST',
                    'name'      => 'مركز التوزيع والمبيعات',
                    'is_active' => true,
                ]);

                $ccAdmin = CostCenter::create([
                    'code'      => 'CC-ADMIN',
                    'name'      => 'مركز الإدارة العامة',
                    'is_active' => true,
                ]);

                $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
                $store = Store::create([
                    'name'       => 'المخزن الرئيسي للأدوية',
                    'location'   => 'الخرطوم - المنطقة الصناعية',
                    'account_id' => $inventoryAccount->id,
                    'is_active'  => true,
                ]);

                $category = Category::create(['name' => 'أدوية بشرية']);
                $boxUnit = Unit::create(['name' => 'علبة', 'short_name' => 'علبة', 'is_active' => true]);
                $cartonUnit = Unit::create(['name' => 'كرتونة', 'short_name' => 'كرتونة', 'is_active' => true]);

                $items = [];
                $itemsSpecs = [
                    ['key' => 'amox', 'name' => 'أموكسيسيلين 500 ملغ', 'cost' => 100, 'price' => 200],
                    ['key' => 'para', 'name' => 'باراسيتامول 500 ملغ', 'cost' => 50, 'price' => 80],
                    ['key' => 'insulin', 'name' => 'أنسولين جلارجين', 'cost' => 200, 'price' => 300],
                ];

                foreach ($itemsSpecs as $idx => $spec) {
                    $item = $itemService->create([
                        'name'          => $spec['name'],
                        'item_type'     => 'product',
                        'category_id'   => $category->id,
                        'base_unit_id'  => $boxUnit->id,
                        'is_active'     => true,
                        'is_composite'  => false,
                        'track_batches' => true,
                        'units'         => [
                            [
                                'unit_id'           => $boxUnit->id,
                                'conversion_factor' => 1,
                                'cost'              => $spec['cost'],
                                'price'             => $spec['price'],
                                'barcodes'          => ['PHARMA-BOX-' . ($idx + 1)],
                                'prices'            => [
                                    ['price_list_id' => 1, 'discount_percentage' => 0, 'price' => $spec['price']],
                                ],
                            ],
                            [
                                'unit_id'           => $cartonUnit->id,
                                'conversion_factor' => 10,
                                'cost'              => $spec['cost'] * 10,
                                'price'             => $spec['price'] * 10,
                                'barcodes'          => ['PHARMA-CTN-' . ($idx + 1)],
                                'prices'            => [
                                    ['price_list_id' => 1, 'discount_percentage' => 0, 'price' => $spec['price'] * 10],
                                ],
                            ],
                        ],
                    ]);

                    $boxItemUnitId = (int) $item->units->firstWhere('unit_id', $boxUnit->id)->id;
                    $items[$spec['key']] = [
                        'id'          => $item->id,
                        'box_unit_id' => $boxItemUnitId,
                    ];
                }

                $repsAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
                $rep1 = SalesRepresentative::create([
                    'code'            => 'REP-01',
                    'name'            => 'أحمد مندوب التوزيع',
                    'territory'       => 'الخرطوم بحري',
                    'commission_rate' => 5,
                    'account_id'      => $repsAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                    'is_active'       => true,
                ]);
                $rep2 = SalesRepresentative::create([
                    'code'            => 'REP-02',
                    'name'            => 'خالد مندوب الصيدليات',
                    'territory'       => 'أم درمان',
                    'commission_rate' => 4,
                    'account_id'      => $repsAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                    'is_active'       => true,
                ]);

                $suppliersAccount = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();
                $sup1 = Supplier::create([
                    'name'            => 'شركة الدواء العالمية',
                    'phone'           => '0911111111',
                    'account_id'      => $suppliersAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]);
                $sup2 = Supplier::create([
                    'name'            => 'مصنع الشفاء الدوائي',
                    'phone'           => '0922222222',
                    'account_id'      => $suppliersAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                ]);

                $customersAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
                $pharm1 = Customer::create([
                    'name'                    => 'صيدلية النور',
                    'phone'                   => '0933333331',
                    'credit_limit'            => 50000,
                    'account_id'              => $customersAccount->id,
                    'opening_balance'         => 0,
                    'current_balance'         => 0,
                    'price_list_id'           => 1,
                    'sales_representative_id' => $rep1->id,
                ]);
                $pharm2 = Customer::create([
                    'name'                    => 'صيدلية الأمل',
                    'phone'                   => '0933333332',
                    'credit_limit'            => 50000,
                    'account_id'              => $customersAccount->id,
                    'opening_balance'         => 0,
                    'current_balance'         => 0,
                    'price_list_id'           => 1,
                    'sales_representative_id' => $rep2->id,
                ]);
                Customer::create([
                    'name'                    => 'صيدلية الحياة',
                    'phone'                   => '0933333333',
                    'credit_limit'            => 50000,
                    'account_id'              => $customersAccount->id,
                    'opening_balance'         => 0,
                    'current_balance'         => 0,
                    'price_list_id'           => 1,
                    'sales_representative_id' => $rep1->id,
                ]);

                $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
                $treasury = Treasury::create([
                    'name'            => 'الخزينة الرئيسية',
                    'account_id'      => $treasuryAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                    'is_active'       => true,
                ]);
                $openingBalanceService->syncOpeningBalance($treasury, 100000);

                $bankAccount = Account::where('code', Account::CODE_BANKS)->firstOrFail();
                $bank = Bank::create([
                    'name'            => 'بنك الخرطوم',
                    'account_number'  => '123456789',
                    'account_id'      => $bankAccount->id,
                    'opening_balance' => 0,
                    'current_balance' => 0,
                    'is_active'       => true,
                ]);
                $openingBalanceService->syncOpeningBalance($bank, 200000);

                $superAdmin->update([
                    'store_id'       => $store->id,
                    'treasury_id'    => $treasury->id,
                    'bank_id'        => $bank->id,
                    'cost_center_id' => null,
                    'stock_control'  => true,
                ]);

                $openingStockService->createOpeningStock([
                    'store_id'     => $store->id,
                    'opening_date' => '2026-01-05',
                    'notes'        => 'بضاعة أول المدة 2026',
                    'items'        => [
                        [
                            'item_id'      => $items['amox']['id'],
                            'item_unit_id' => $items['amox']['box_unit_id'],
                            'batch_number' => 'AMX-OP1',
                            'expiry_date'  => '2027-06-30',
                            'quantity'     => 10,
                            'unit_cost'    => 100,
                        ],
                        [
                            'item_id'      => $items['para']['id'],
                            'item_unit_id' => $items['para']['box_unit_id'],
                            'batch_number' => 'PAR-OP1',
                            'expiry_date'  => '2027-08-31',
                            'quantity'     => 20,
                            'unit_cost'    => 50,
                        ],
                        [
                            'item_id'      => $items['insulin']['id'],
                            'item_unit_id' => $items['insulin']['box_unit_id'],
                            'batch_number' => 'INS-OP1',
                            'expiry_date'  => '2027-04-30',
                            'quantity'     => 10,
                            'unit_cost'    => 200,
                        ],
                    ],
                ], $superAdmin->id);

                // =========================================================================
                // المرحلة 2: المشتريات (نقدي وآجل عبر مسودة ثم اعتماد) والتالف
                // =========================================================================
                $purchaseService->createPurchase([
                    'invoice_type'    => 'purchase',
                    'status'          => 'confirmed',
                    'update_pricing'  => false,
                    'store_id'        => $store->id,
                    'cost_center_id'  => $ccDist->id,
                    'treasury_id'     => $treasury->id,
                    'supplier_id'     => $sup1->id,
                    'invoice_date'    => '2026-02-01',
                    'payment_type'    => 'cash',
                    'subtotal'        => 3000,
                    'discount_amount' => 0,
                    'tax_amount'      => 0,
                    'grand_total'     => 3000,
                    'notes'           => 'فاتورة شراء نقدية بباتشات وتكاليف جديدة',
                    'items'           => [
                        [
                            'item_id'         => $items['amox']['id'],
                            'item_unit_id'    => $items['amox']['box_unit_id'],
                            'batch_number'    => 'AMX-P1',
                            'expiry_date'     => '2027-12-31',
                            'quantity'        => 20,
                            'unit_cost'       => 120,
                            'subtotal'        => 2400,
                            'discount_amount' => 0,
                            'grand_total'     => 2400,
                        ],
                        [
                            'item_id'         => $items['para']['id'],
                            'item_unit_id'    => $items['para']['box_unit_id'],
                            'batch_number'    => 'PAR-P1',
                            'expiry_date'     => '2028-01-31',
                            'quantity'        => 10,
                            'unit_cost'       => 60,
                            'subtotal'        => 600,
                            'discount_amount' => 0,
                            'grand_total'     => 600,
                        ],
                    ],
                ], $superAdmin->id);

                $creditPurchaseDraft = $purchaseService->createPurchase([
                    'invoice_type'    => 'purchase',
                    'status'          => 'draft',
                    'update_pricing'  => false,
                    'store_id'        => $store->id,
                    'cost_center_id'  => $ccDist->id,
                    'supplier_id'     => $sup2->id,
                    'invoice_date'    => '2026-02-05',
                    'payment_type'    => 'credit',
                    'subtotal'        => 3600,
                    'discount_amount' => 0,
                    'tax_amount'      => 0,
                    'grand_total'     => 3600,
                    'notes'           => 'فاتورة شراء آجلة (مسودة ثم اعتماد)',
                    'items'           => [
                        [
                            'item_id'         => $items['insulin']['id'],
                            'item_unit_id'    => $items['insulin']['box_unit_id'],
                            'batch_number'    => 'INS-P2',
                            'expiry_date'     => '2027-10-31',
                            'quantity'        => 15,
                            'unit_cost'       => 240,
                            'subtotal'        => 3600,
                            'discount_amount' => 0,
                            'grand_total'     => 3600,
                        ],
                    ],
                ], $superAdmin->id);

                $purchaseService->confirmPurchase($creditPurchaseDraft, $superAdmin->id, false);

                $insOpBatch = ItemBatch::where('item_id', $items['insulin']['id'])
                    ->where('batch_number', 'INS-OP1')
                    ->firstOrFail();

                $stockAdjustmentService->createAdjustment([
                    'store_id'        => $store->id,
                    'adjustment_date' => '2026-02-15',
                    'notes'           => 'إتلاف علبتين أنسولين من تشغيلة أول المدة بسبب انقطاع التبريد',
                    'items'           => [
                        [
                            'item_id'           => $items['insulin']['id'],
                            'item_unit_id'      => $items['insulin']['box_unit_id'],
                            'item_batch_id'     => $insOpBatch->id,
                            'book_quantity'     => 10,
                            'physical_quantity' => 8,
                            'unit_cost'         => 200,
                        ],
                    ],
                ], $superAdmin->id);

                // =========================================================================
                // المرحلة 3: المبيعات والمناديب والأقساط والسندات
                // =========================================================================
                $saleService->createSale([
                    'invoice_type'            => 'sale',
                    'store_id'                => $store->id,
                    'cost_center_id'          => $ccDist->id,
                    'treasury_id'             => $treasury->id,
                    'customer_id'             => $pharm1->id,
                    'sales_representative_id' => $rep1->id,
                    'invoice_date'            => '2026-03-01',
                    'payment_type'            => 'cash',
                    'subtotal'                => 800,
                    'discount_amount'         => 0,
                    'tax_amount'              => 0,
                    'grand_total'             => 800,
                    'notes'                   => 'فاتورة بيع نقدية عبر المندوب الأول',
                    'items'                   => [
                        [
                            'item_id'         => $items['para']['id'],
                            'item_unit_id'    => $items['para']['box_unit_id'],
                            'quantity'        => 10,
                            'unit_price'      => 80,
                            'subtotal'        => 800,
                            'discount_amount' => 0,
                            'grand_total'     => 800,
                        ],
                    ],
                ], $superAdmin->id);

                $creditSale = $saleService->createSale([
                    'invoice_type'            => 'sale',
                    'store_id'                => $store->id,
                    'cost_center_id'          => $ccDist->id,
                    'customer_id'             => $pharm2->id,
                    'sales_representative_id' => $rep2->id,
                    'invoice_date'            => '2026-03-05',
                    'payment_type'            => 'credit',
                    'subtotal'                => 3000,
                    'discount_amount'         => 0,
                    'tax_amount'              => 0,
                    'grand_total'             => 3000,
                    'notes'                   => 'فاتورة بيع آجلة بأقساط تسحب من باتشين بتكلفتين مختلفتين',
                    'installments'            => [
                        ['due_date' => '2026-03-12', 'amount' => 1500, 'label' => 'القسط الأول'],
                        ['due_date' => '2026-03-19', 'amount' => 1500, 'label' => 'القسط الثاني'],
                    ],
                    'items'                   => [
                        [
                            'item_id'         => $items['amox']['id'],
                            'item_unit_id'    => $items['amox']['box_unit_id'],
                            'quantity'        => 15,
                            'unit_price'      => 200,
                            'subtotal'        => 3000,
                            'discount_amount' => 0,
                            'grand_total'     => 3000,
                        ],
                    ],
                ], $superAdmin->id);

                $inst1 = SaleInstallment::where('sale_id', $creditSale->id)
                    ->orderBy('installment_number')
                    ->firstOrFail();

                $installmentService->collectInstallment($inst1, [
                    'payment_method'          => 'cash',
                    'treasury_id'             => $treasury->id,
                    'amount'                  => 1500,
                    'payment_date'            => '2026-03-12',
                    'sales_representative_id' => $rep2->id,
                    'notes'                   => 'تحصيل القسط الأول عبر المندوب الثاني',
                ], $superAdmin->id);

                $voucherService->createVoucher([
                    'voucher_type'             => 'receipt',
                    'account_id'               => $customersAccount->id,
                    'cost_center_id'           => $ccDist->id,
                    'sales_representative_id'  => null,
                    'sub_ledger_type'          => Customer::class,
                    'sub_ledger_id'            => $pharm2->id,
                    'payment_method'           => 'bank',
                    'fund_account_id'          => $bankAccount->id,
                    'bank_id'                  => $bank->id,
                    'amount'                   => 600,
                    'voucher_date'             => '2026-03-15',
                    'notes'                    => 'تحصيل جزئي بنكي بدون مندوب',
                    'auto_settle_installments' => true,
                ], $superAdmin->id);

                $voucherService->createVoucher([
                    'voucher_type'    => 'payment',
                    'account_id'      => $suppliersAccount->id,
                    'cost_center_id'  => $ccDist->id,
                    'sub_ledger_type' => Supplier::class,
                    'sub_ledger_id'   => $sup2->id,
                    'payment_method'  => 'bank',
                    'fund_account_id' => $bankAccount->id,
                    'bank_id'         => $bank->id,
                    'amount'          => 1600,
                    'voucher_date'    => '2026-03-18',
                    'notes'           => 'سداد جزء من مستحقات مصنع الشفاء الدوائي',
                ], $superAdmin->id);

                $voucherService->createVoucher([
                    'voucher_type'    => 'payment',
                    'account_id'      => $repsAccount->id,
                    'cost_center_id'  => $ccDist->id,
                    'sub_ledger_type' => SalesRepresentative::class,
                    'sub_ledger_id'   => $rep1->id,
                    'payment_method'  => 'cash',
                    'fund_account_id' => $treasuryAccount->id,
                    'treasury_id'     => $treasury->id,
                    'amount'          => 40,
                    'voucher_date'    => '2026-03-20',
                    'notes'           => 'صرف عمولة المندوب الأول',
                ], $superAdmin->id);

                // =========================================================================
                // المرحلة 4: المصروفات ومراكز التكلفة (مع إلزام مركز التكلفة على 4101)
                // =========================================================================
                $opExAccount = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
                $opExAccount->update(['requires_cost_center' => true]);

                $exp1 = Expense::create([
                    'name'       => 'مصروف وقود وتوزيع',
                    'account_id' => $opExAccount->id,
                    'is_active'  => true,
                ]);
                $exp2 = Expense::create([
                    'name'       => 'مصروف إيجار المكتب الإداري',
                    'account_id' => $opExAccount->id,
                    'is_active'  => true,
                ]);

                $voucherService->createVoucher([
                    'voucher_type'    => 'payment',
                    'account_id'      => $opExAccount->id,
                    'cost_center_id'  => $ccDist->id,
                    'sub_ledger_type' => Expense::class,
                    'sub_ledger_id'   => $exp1->id,
                    'payment_method'  => 'cash',
                    'fund_account_id' => $treasuryAccount->id,
                    'treasury_id'     => $treasury->id,
                    'amount'          => 300,
                    'voucher_date'    => '2026-04-01',
                    'notes'           => 'سداد وقود سيارات التوزيع',
                ], $superAdmin->id);

                $voucherService->createVoucher([
                    'voucher_type'    => 'payment',
                    'account_id'      => $opExAccount->id,
                    'cost_center_id'  => $ccAdmin->id,
                    'sub_ledger_type' => Expense::class,
                    'sub_ledger_id'   => $exp2->id,
                    'payment_method'  => 'bank',
                    'fund_account_id' => $bankAccount->id,
                    'bank_id'         => $bank->id,
                    'amount'          => 500,
                    'voucher_date'    => '2026-04-05',
                    'notes'           => 'سداد إيجار المكتب الإداري',
                ], $superAdmin->id);
            });

            if ($this->command) {
                $this->command->info('تم بذر بيانات سيناريو شركة الأدوية بالكامل (السنة المالية 2026 مفتوحة للمعاينة).');
            }
        } finally {
            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            }
        }
    }
}
