<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckLicenseStatus;
use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\ItemBatch;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PharmaDemoScenarioSeeder;
use Database\Seeders\PriceListSeeder;
use Database\Seeders\SequenceSeeder;
use Database\Seeders\SettingSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmaFullLifecycleTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> */
    protected array $findings = [];

    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckLicenseStatus::class);
        $this->findings = [];

        // الخدمات تستدعي ensureActiveLicense مباشرة؛ عزل الاختبار عن حالة ترخيص الجهاز الفعلية
        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        // Verify we are running exclusively against the isolated test database
        $dbName = DB::connection()->getDatabaseName();
        $this->assertSame(
            'panda_pharma_test',
            $dbName,
            "Safety abort: expected database 'panda_pharma_test', got '{$dbName}'."
        );
    }

    /**
     * Record a finding without halting execution.
     */
    protected function checkAssertion(
        string $stage,
        string $description,
        mixed $expected,
        mixed $actual,
        float $tolerance = 0.01
    ): void {
        if (is_numeric($expected) && is_numeric($actual)) {
            $diff = round((float) $actual - (float) $expected, 4);
            if (abs($diff) > $tolerance) {
                $this->findings[] = [
                    'stage'       => $stage,
                    'description' => $description,
                    'expected'    => round((float) $expected, 4),
                    'actual'      => round((float) $actual, 4),
                    'difference'  => $diff,
                ];
            }
            return;
        }

        if ($expected !== $actual) {
            $this->findings[] = [
                'stage'       => $stage,
                'description' => $description,
                'expected'    => $expected,
                'actual'      => $actual,
            ];
        }
    }

    /**
     * Check an API response; record 500 or unexpected non-2xx errors into findings.
     */
    protected function checkApiResponse(
        string $stage,
        string $operation,
        TestResponse $response,
        array $acceptedStatuses = [200, 201]
    ): bool {
        $status = $response->getStatusCode();
        if (!in_array($status, $acceptedStatuses, true)) {
            $payload = $response->json();
            $this->findings[] = [
                'stage'       => $stage,
                'description' => "API Failure: {$operation}",
                'expected'    => implode('/', $acceptedStatuses),
                'actual'      => $status,
                'response'    => is_array($payload)
                    ? [
                        'message'   => $payload['message'] ?? null,
                        'exception' => $payload['exception'] ?? null,
                        'file'      => $payload['file'] ?? null,
                        'line'      => $payload['line'] ?? null,
                        'errors'    => $payload['errors'] ?? null,
                    ]
                    : mb_substr((string) $response->getContent(), 0, 500),
            ];
            return false;
        }

        return true;
    }

    /**
     * Extract created record ID from standard Laravel API Resource or plain JSON response.
     */
    protected function extractId(TestResponse $response): ?int
    {
        $id = $response->json('data.id') ?? $response->json('id');
        return $id !== null ? (int) $id : null;
    }

    /**
     * Assert core double-entry accounting and perpetual inventory invariants after each stage.
     */
    protected function assertAccountingInvariants(string $stage): void
    {
        // 1. Overall debit == credit in journal_entry_lines (non-deleted)
        $totals = JournalEntryLine::query()
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->first();

        $this->checkAssertion(
            $stage,
            'Invariant #1A: Global JournalEntryLines Total Debit == Total Credit',
            (float) $totals->total_debit,
            (float) $totals->total_credit
        );

        // 1B. Every individual JournalEntry must be balanced
        $entries = JournalEntry::with('lines')->get();
        foreach ($entries as $entry) {
            $sumDebit = round((float) $entry->lines->sum('debit'), 2);
            $sumCredit = round((float) $entry->lines->sum('credit'), 2);
            if (abs($sumDebit - $sumCredit) > 0.01) {
                $this->checkAssertion(
                    $stage,
                    "Invariant #1B: JournalEntry #{$entry->id} ({$entry->entry_number} / {$entry->type}) Debit == Credit",
                    $sumDebit,
                    $sumCredit
                );
            }
        }

        // 2 & 3. Sub-ledger stored current_balance vs actual journal_entry_lines AND sum(sub-ledgers) vs GL account
        $subLedgerSpecs = [
            ['label' => 'Customers',            'model' => Customer::class,            'code' => Account::CODE_CUSTOMERS,       'nature' => 'debit'],
            ['label' => 'Suppliers',            'model' => Supplier::class,            'code' => Account::CODE_SUPPLIERS,       'nature' => 'credit'],
            ['label' => 'Treasuries',           'model' => Treasury::class,            'code' => Account::CODE_TREASURY,        'nature' => 'debit'],
            ['label' => 'Banks',                'model' => Bank::class,                'code' => Account::CODE_BANKS,           'nature' => 'debit'],
            ['label' => 'SalesRepresentatives', 'model' => SalesRepresentative::class, 'code' => Account::CODE_SALES_REPS_LEDGER, 'nature' => 'credit'],
            ['label' => 'Expenses',             'model' => Expense::class,             'code' => Account::CODE_EXPENSES,        'nature' => 'debit'],
        ];

        foreach ($subLedgerSpecs as $spec) {
            /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
            $modelClass = $spec['model'];
            $records = $modelClass::all();
            $sumStoredSubLedger = 0.0;

            foreach ($records as $record) {
                $lineAgg = JournalEntryLine::query()
                    ->where('sub_ledger_type', $modelClass)
                    ->where('sub_ledger_id', $record->id)
                    ->selectRaw('COALESCE(SUM(debit), 0) as d, COALESCE(SUM(credit), 0) as c')
                    ->first();

                $netFromLines = $spec['nature'] === 'debit'
                    ? (float) $lineAgg->d - (float) $lineAgg->c
                    : (float) $lineAgg->c - (float) $lineAgg->d;

                $stored = (float) $record->current_balance;
                $sumStoredSubLedger += $stored;

                $this->checkAssertion(
                    $stage,
                    "Invariant #2: {$spec['label']} #{$record->id} ({$record->name}) stored current_balance == net journal_entry_lines",
                    $netFromLines,
                    $stored
                );
            }

            $glAccount = Account::where('code', $spec['code'])->first();
            if ($glAccount) {
                // Check GL stored current_balance vs GL journal lines
                $glAgg = JournalEntryLine::query()
                    ->where('account_id', $glAccount->id)
                    ->selectRaw('COALESCE(SUM(debit), 0) as d, COALESCE(SUM(credit), 0) as c')
                    ->first();
                $glNetFromLines = $glAccount->nature === 'debit'
                    ? (float) $glAgg->d - (float) $glAgg->c
                    : (float) $glAgg->c - (float) $glAgg->d;

                $this->checkAssertion(
                    $stage,
                    "Invariant #3A: GL Account {$spec['code']} ({$glAccount->name}) stored current_balance == net journal_entry_lines",
                    $glNetFromLines,
                    (float) $glAccount->current_balance
                );

                // Check sum of sub-ledger balances vs GL account balance
                $this->checkAssertion(
                    $stage,
                    "Invariant #3B: Sum of {$spec['label']} current_balance == GL Account {$spec['code']} current_balance",
                    (float) $glAccount->current_balance,
                    $sumStoredSubLedger
                );
            }
        }

        // 4. Inventory Batches valuation vs GL Inventory Account (1104) + No negative batch quantity
        $batches = ItemBatch::all();
        $totalBatchValue = 0.0;
        foreach ($batches as $batch) {
            if ((float) $batch->current_quantity < -0.0001) {
                $this->checkAssertion(
                    $stage,
                    "Invariant #4A: Batch #{$batch->id} ({$batch->batch_number}) must not have negative quantity",
                    '>= 0',
                    (float) $batch->current_quantity
                );
            }
            $totalBatchValue += (float) $batch->current_quantity * (float) $batch->unit_cost;
        }

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->first();
        if ($inventoryAccount) {
            $invAgg = JournalEntryLine::query()
                ->where('account_id', $inventoryAccount->id)
                ->selectRaw('COALESCE(SUM(debit), 0) as d, COALESCE(SUM(credit), 0) as c')
                ->first();
            $invNetFromLines = (float) $invAgg->d - (float) $invAgg->c;

            $this->checkAssertion(
                $stage,
                'Invariant #4B: Inventory GL 1104 stored current_balance == net journal_entry_lines',
                $invNetFromLines,
                (float) $inventoryAccount->current_balance
            );

            $this->checkAssertion(
                $stage,
                'Invariant #4C: Sum(item_batches.current_quantity * unit_cost) == Inventory GL 1104 current_balance',
                (float) $inventoryAccount->current_balance,
                round($totalBatchValue, 2)
            );
        }
    }

    /**
     * Run base seeders and authenticate Super Admin.
     */
    protected function seedAndAuthenticate(): void
    {
        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
            CurrencySeeder::class,
            SettingSeeder::class,
            SequenceSeeder::class,
            PriceListSeeder::class,
            UserSeeder::class,
        ]);

        $this->superAdmin = User::where('username', 'superadmin')->firstOrFail();
        $this->superAdmin->update([
            'cost_center_id' => null, // General Manager / Accountant: can post to any Cost Center
            'stock_control'  => true,
        ]);

        Sanctum::actingAs($this->superAdmin, ['*']);

        // Enable pharmaceutical features: batches, installments, sales representatives
        $settingsRes = $this->putJson('/api/settings', [
            'settings' => [
                'inventory_enable_batches'     => true,
                'inventory_block_expired_sale' => true,
                'pos_allow_negative_sale'      => false,
                'sales_enable_installments'    => true,
                'sales_enable_representatives' => true,
            ],
        ]);
        $this->checkApiResponse('Setup', 'Enable Pharma Settings', $settingsRes);
    }

    /**
     * Helper to get Account current_balance by code.
     */
    protected function accountBalance(string $code): float
    {
        return (float) Account::where('code', $code)->value('current_balance');
    }

    /**
     * Helper to get Account ID by code.
     */
    protected function accountId(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }

    /**
     * Full 5-stage pharmaceutical company lifecycle audit test.
     */
    public function test_pharma_full_lifecycle_audit(): void
    {
        // =========================================================================
        // STAGE 1: Setup & Opening Balances
        // =========================================================================
        $stage1 = 'Stage 1: Setup & Opening Balances';
        $this->seedAndAuthenticate();

        // 1.1 Active Fiscal Year (2026)
        $fyRes = $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة المالية 2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => 'open',
            'notes'      => 'السنة المالية لاختبار شركة الأدوية',
        ]);
        $this->checkApiResponse($stage1, 'Create Fiscal Year', $fyRes);
        $fiscalYearId = $this->extractId($fyRes);

        // 1.2 Two Cost Centers (Distribution / Administration)
        $ccDistRes = $this->postJson('/api/cost-centers', [
            'code'      => 'CC-DIST',
            'name'      => 'مركز التوزيع والمبيعات',
            'is_active' => true,
        ]);
        $this->checkApiResponse($stage1, 'Create Distribution Cost Center', $ccDistRes);
        $ccDistId = $this->extractId($ccDistRes);

        $ccAdminRes = $this->postJson('/api/cost-centers', [
            'code'      => 'CC-ADMIN',
            'name'      => 'مركز الإدارة العامة',
            'is_active' => true,
        ]);
        $this->checkApiResponse($stage1, 'Create Admin Cost Center', $ccAdminRes);
        $ccAdminId = $this->extractId($ccAdminRes);

        // 1.3 Main Store
        $storeRes = $this->postJson('/api/stores', [
            'name'     => 'المخزن الرئيسي للأدوية',
            'location' => 'الخرطوم - المنطقة الصناعية',
        ]);
        $this->checkApiResponse($stage1, 'Create Main Store', $storeRes);
        $storeId = $this->extractId($storeRes);

        // 1.4 Category & Units (Box / Carton)
        $catRes = $this->postJson('/api/categories', [
            'name' => 'أدوية بشرية',
        ]);
        $this->checkApiResponse($stage1, 'Create Category', $catRes);
        $categoryId = $this->extractId($catRes);

        $boxUnitRes = $this->postJson('/api/units', [
            'name'       => 'علبة',
            'short_name' => 'علبة',
        ]);
        $this->checkApiResponse($stage1, 'Create Box Unit', $boxUnitRes);
        $boxUnitId = $this->extractId($boxUnitRes);

        $cartonUnitRes = $this->postJson('/api/units', [
            'name'       => 'كرتونة',
            'short_name' => 'كرتونة',
        ]);
        $this->checkApiResponse($stage1, 'Create Carton Unit', $cartonUnitRes);
        $cartonUnitId = $this->extractId($cartonUnitRes);

        // 1.5 Three Pharmaceutical Items with Batch Tracking Enabled
        $itemsPayload = [
            [
                'key'   => 'amox',
                'name'  => 'أموكسيسيلين 500 ملغ',
                'cost'  => 100,
                'price' => 200,
            ],
            [
                'key'   => 'para',
                'name'  => 'باراسيتامول 500 ملغ',
                'cost'  => 50,
                'price' => 80,
            ],
            [
                'key'   => 'insulin',
                'name'  => 'أنسولين جلارجين',
                'cost'  => 200,
                'price' => 300,
            ],
        ];

        $items = [];
        foreach ($itemsPayload as $idx => $spec) {
            $itemRes = $this->postJson('/api/items', [
                'name'          => $spec['name'],
                'item_type'     => 'product',
                'category_id'   => $categoryId,
                'base_unit_id'  => $boxUnitId,
                'is_active'     => true,
                'is_composite'  => false,
                'track_batches' => true,
                'units'         => [
                    [
                        'unit_id'           => $boxUnitId,
                        'conversion_factor' => 1,
                        'cost'              => $spec['cost'],
                        'price'             => $spec['price'],
                        'barcodes'          => ['PHARMA-BOX-' . ($idx + 1)],
                        'prices'            => [
                            ['price_list_id' => 1, 'discount_percentage' => 0, 'price' => $spec['price']],
                        ],
                    ],
                    [
                        'unit_id'           => $cartonUnitId,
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
            $this->checkApiResponse($stage1, "Create Item {$spec['key']}", $itemRes);
            $itemId = $this->extractId($itemRes);
            $boxItemUnitId = (int) DB::table('item_units')
                ->where('item_id', $itemId)
                ->where('unit_id', $boxUnitId)
                ->value('id');
            $items[$spec['key']] = [
                'id'          => $itemId,
                'box_unit_id' => $boxItemUnitId,
            ];
        }

        // 1.6 Two Sales Representatives
        $rep1Res = $this->postJson('/api/sales-representatives', [
            'code'            => 'REP-01',
            'name'            => 'أحمد مندوب التوزيع',
            'territory'       => 'الخرطوم بحري',
            'commission_rate' => 5,
            'opening_balance' => 0,
            'is_active'       => true,
        ]);
        $this->checkApiResponse($stage1, 'Create Rep 1', $rep1Res);
        $rep1Id = $this->extractId($rep1Res);

        $rep2Res = $this->postJson('/api/sales-representatives', [
            'code'            => 'REP-02',
            'name'            => 'خالد مندوب الصيدليات',
            'territory'       => 'أم درمان',
            'commission_rate' => 4,
            'opening_balance' => 0,
            'is_active'       => true,
        ]);
        $this->checkApiResponse($stage1, 'Create Rep 2', $rep2Res);
        $rep2Id = $this->extractId($rep2Res);

        // 1.7 Two Suppliers
        $sup1Res = $this->postJson('/api/suppliers', [
            'name'            => 'شركة الدواء العالمية',
            'phone'           => '0911111111',
            'opening_balance' => 0,
        ]);
        $this->checkApiResponse($stage1, 'Create Supplier 1', $sup1Res);
        $sup1Id = $this->extractId($sup1Res);

        $sup2Res = $this->postJson('/api/suppliers', [
            'name'            => 'مصنع الشفاء الدوائي',
            'phone'           => '0922222222',
            'opening_balance' => 0,
        ]);
        $this->checkApiResponse($stage1, 'Create Supplier 2', $sup2Res);
        $sup2Id = $this->extractId($sup2Res);

        // 1.8 Three Pharmacies (Customers) linked to Reps
        $pharm1Res = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية النور',
            'phone'                   => '0933333331',
            'credit_limit'            => 50000,
            'opening_balance'         => 0,
            'price_list_id'           => 1,
            'sales_representative_id' => $rep1Id,
        ]);
        $this->checkApiResponse($stage1, 'Create Pharmacy 1', $pharm1Res);
        $pharm1Id = $this->extractId($pharm1Res);

        $pharm2Res = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية الأمل',
            'phone'                   => '0933333332',
            'credit_limit'            => 50000,
            'opening_balance'         => 0,
            'price_list_id'           => 1,
            'sales_representative_id' => $rep2Id,
        ]);
        $this->checkApiResponse($stage1, 'Create Pharmacy 2', $pharm2Res);
        $pharm2Id = $this->extractId($pharm2Res);

        $pharm3Res = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية الحياة',
            'phone'                   => '0933333333',
            'credit_limit'            => 50000,
            'opening_balance'         => 0,
            'price_list_id'           => 1,
            'sales_representative_id' => $rep1Id,
        ]);
        $this->checkApiResponse($stage1, 'Create Pharmacy 3', $pharm3Res);
        $pharm3Id = $this->extractId($pharm3Res);

        // 1.9 Treasury & Bank with Opening Balances
        $treasuryRes = $this->postJson('/api/treasuries', [
            'name'            => 'الخزينة الرئيسية',
            'opening_balance' => 100000,
        ]);
        $this->checkApiResponse($stage1, 'Create Main Treasury (Opening 100,000)', $treasuryRes);
        $treasuryId = $this->extractId($treasuryRes);

        $bankRes = $this->postJson('/api/banks', [
            'name'            => 'بنك الخرطوم',
            'account_number'  => '123456789',
            'opening_balance' => 200000,
        ]);
        $this->checkApiResponse($stage1, 'Create Main Bank (Opening 200,000)', $bankRes);
        $bankId = $this->extractId($bankRes);

        // Bind user defaults (store, treasury, bank) while keeping cost_center_id = null
        $this->superAdmin->update([
            'store_id'    => $storeId,
            'treasury_id' => $treasuryId,
            'bank_id'     => $bankId,
        ]);

        // 1.10 Opening Stock with 3 different batches & expiry dates (Total Value = 4,000)
        $openingStockRes = $this->postJson('/api/opening-stocks', [
            'store_id'     => $storeId,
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
        ]);
        $this->checkApiResponse($stage1, 'Create Opening Stock (Value 4,000)', $openingStockRes);

        // Verify Stage 1 expected balances
        $this->checkAssertion($stage1, 'Treasury GL 1101 == 100,000', 100000.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage1, 'Bank GL 1102 == 200,000', 200000.0, $this->accountBalance(Account::CODE_BANKS));
        $this->checkAssertion($stage1, 'Inventory GL 1104 == 4,000', 4000.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->assertAccountingInvariants($stage1);

        // =========================================================================
        // STAGE 2: Purchases (Cash & Credit via Draft->Confirm) & Stock Adjustment
        // =========================================================================
        $stage2 = 'Stage 2: Purchases & Damaged Stock Adjustment';

        // 2.1 Cash Purchase (Confirmed directly) - Total = 20*120 + 10*60 = 3,000
        $cashPurchRes = $this->postJson('/api/purchases', [
            'invoice_type'    => 'purchase',
            'status'          => 'confirmed',
            'update_pricing'  => false,
            'store_id'        => $storeId,
            'cost_center_id'  => $ccDistId,
            'treasury_id'     => $treasuryId,
            'supplier_id'     => $sup1Id,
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
        ]);
        $this->checkApiResponse($stage2, 'Create Cash Purchase (3,000)', $cashPurchRes);

        $this->checkAssertion($stage2, 'Treasury after Cash Purchase == 97,000', 97000.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage2, 'Inventory after Cash Purchase == 7,000', 7000.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage2, 'Supplier 1 balance after Cash Purchase == 0', 0.0, (float) Supplier::find($sup1Id)->current_balance);

        // 2.2 Credit Purchase created as DRAFT first, then CONFIRMED via /confirm
        $creditPurchDraftRes = $this->postJson('/api/purchases', [
            'invoice_type'    => 'purchase',
            'status'          => 'draft',
            'update_pricing'  => false,
            'store_id'        => $storeId,
            'cost_center_id'  => $ccDistId,
            'supplier_id'     => $sup2Id,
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
        ]);
        $this->checkApiResponse($stage2, 'Create Credit Purchase Draft (3,600)', $creditPurchDraftRes);
        $creditPurchaseId = $this->extractId($creditPurchDraftRes);

        // Draft should NOT affect Inventory or Supplier balance
        $this->checkAssertion($stage2, 'Inventory unchanged while Purchase is Draft == 7,000', 7000.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage2, 'Supplier 2 unchanged while Purchase is Draft == 0', 0.0, (float) Supplier::find($sup2Id)->current_balance);

        // Confirm the Credit Purchase
        if ($creditPurchaseId) {
            $confirmRes = $this->postJson("/api/purchases/{$creditPurchaseId}/confirm");
            $this->checkApiResponse($stage2, 'Confirm Credit Purchase (3,600)', $confirmRes);
        }

        $this->checkAssertion($stage2, 'Inventory after Confirming Credit Purchase == 10,600', 10600.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage2, 'Supplier 2 balance after Credit Purchase == 3,600', 3600.0, (float) Supplier::find($sup2Id)->current_balance);

        // 2.3 Stock Adjustment: Damage 2 boxes of INS-OP1 (cost 200 each -> Loss = 400)
        $insOpBatch = ItemBatch::where('item_id', $items['insulin']['id'])
            ->where('batch_number', 'INS-OP1')
            ->first();

        $adjRes = $this->postJson('/api/stock-adjustments', [
            'store_id'        => $storeId,
            'adjustment_date' => '2026-02-15',
            'notes'           => 'إتلاف علبتين أنسولين من تشغيلة أول المدة بسبب انقطاع التبريد',
            'items'           => [
                [
                    'item_id'           => $items['insulin']['id'],
                    'item_unit_id'      => $items['insulin']['box_unit_id'],
                    'item_batch_id'     => $insOpBatch?->id,
                    'book_quantity'     => 10,
                    'physical_quantity' => 8,
                    'unit_cost'         => 200,
                ],
            ],
        ]);
        $this->checkApiResponse($stage2, 'Create Stock Adjustment (Damage 2 boxes @ 200 = 400)', $adjRes);

        $this->checkAssertion($stage2, 'Batch INS-OP1 remaining qty == 8', 8.0, (float) $insOpBatch?->fresh()?->current_quantity);
        $this->checkAssertion($stage2, 'Inventory GL 1104 after Damage == 10,200', 10200.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage2, 'Shortage Expense GL 4102 after Damage == 400', 400.0, $this->accountBalance(Account::CODE_SHORTAGE_EXPENSE));
        $this->assertAccountingInvariants($stage2);

        // =========================================================================
        // STAGE 3: Sales, Reps, Installments & Vouchers
        // =========================================================================
        $stage3 = 'Stage 3: Sales, Installments, Vouchers & Rep Movements';

        // 3.1 Cash Sale via Rep 1 (5%): 10 boxes Paracetamol @ 80 = 800
        // FEFO draws 10 from PAR-OP1 @ 50 -> COGS = 500, Rep 1 Commission = 5% * 800 = 40
        $cashSaleRes = $this->postJson('/api/sales', [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccDistId,
            'treasury_id'             => $treasuryId,
            'customer_id'             => $pharm1Id,
            'sales_representative_id' => $rep1Id,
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
        ]);
        $this->checkApiResponse($stage3, 'Create Cash Sale via Rep 1 (800)', $cashSaleRes);

        $this->checkAssertion($stage3, 'Treasury after Cash Sale == 97,800', 97800.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage3, 'Sales Revenue GL 3101 after Cash Sale == 800', 800.0, $this->accountBalance(Account::CODE_INCOME));
        $this->checkAssertion($stage3, 'COGS GL 4201 after Cash Sale == 500', 500.0, $this->accountBalance(Account::CODE_COGS));
        $this->checkAssertion($stage3, 'Inventory GL 1104 after Cash Sale == 9,700', 9700.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage3, 'Rep 1 Commission Balance after Cash Sale == 40', 40.0, (float) SalesRepresentative::find($rep1Id)->current_balance);
        $this->checkAssertion($stage3, 'Rep Commission Expense GL 4105 == 40', 40.0, $this->accountBalance(Account::CODE_SALES_REP_COMMISSIONS));

        // 3.2 Credit Sale with Installments via Rep 2 (4%): 15 boxes Amox @ 200 = 3,000
        // FEFO draws across TWO batches: 10 from AMX-OP1 (@ 100 = 1,000) + 5 from AMX-P1 (@ 120 = 600)
        // Independent Perpetual Specific-Batch COGS = 1,600
        $creditSaleRes = $this->postJson('/api/sales', [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccDistId,
            'customer_id'             => $pharm2Id,
            'sales_representative_id' => $rep2Id,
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
        ]);
        $this->checkApiResponse($stage3, 'Create Credit Sale with Installments via Rep 2 (3,000)', $creditSaleRes);
        $creditSaleId = $this->extractId($creditSaleRes);

        $amxOpBatch = ItemBatch::where('item_id', $items['amox']['id'])->where('batch_number', 'AMX-OP1')->first();
        $amxP1Batch = ItemBatch::where('item_id', $items['amox']['id'])->where('batch_number', 'AMX-P1')->first();

        $this->checkAssertion($stage3, 'Batch AMX-OP1 depleted to 0 by FEFO', 0.0, (float) $amxOpBatch?->current_quantity);
        $this->checkAssertion($stage3, 'Batch AMX-P1 reduced from 20 to 15 by FEFO', 15.0, (float) $amxP1Batch?->current_quantity);
        $this->checkAssertion($stage3, 'Sales Revenue GL 3101 after Credit Sale == 3,800', 3800.0, $this->accountBalance(Account::CODE_INCOME));
        $this->checkAssertion($stage3, 'Pharmacy 2 balance after Credit Sale == 3,000', 3000.0, (float) Customer::find($pharm2Id)->current_balance);
        $this->checkAssertion($stage3, 'COGS GL 4201 after 2-batch Credit Sale (500 + 1,600) == 2,100', 2100.0, $this->accountBalance(Account::CODE_COGS));
        $this->checkAssertion($stage3, 'Inventory GL 1104 after 2-batch Credit Sale (9,700 - 1,600) == 8,100', 8100.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage3, 'Rep 2 balance == 0 on unpaid Credit Sale (collection-based commission)', 0.0, (float) SalesRepresentative::find($rep2Id)->current_balance);

        // 3.3 Collect Installment #1 (1,500 cash) WITH Rep 2 (4% commission = 60)
        $inst1 = SaleInstallment::where('sale_id', $creditSaleId)
            ->orderBy('installment_number')
            ->first();

        if ($inst1) {
            $collectRes = $this->postJson("/api/installments/{$inst1->id}/collect", [
                'payment_method'          => 'cash',
                'treasury_id'             => $treasuryId,
                'amount'                  => 1500,
                'payment_date'            => '2026-03-12',
                'sales_representative_id' => $rep2Id,
                'notes'                   => 'تحصيل القسط الأول عبر المندوب الثاني',
            ]);
            $this->checkApiResponse($stage3, 'Collect Installment #1 via Rep 2 (1,500)', $collectRes);
        }

        $this->checkAssertion($stage3, 'Installment #1 status == paid', SaleInstallment::STATUS_PAID, $inst1?->fresh()?->status);
        $this->checkAssertion($stage3, 'Treasury after Installment #1 == 99,300', 99300.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage3, 'Pharmacy 2 balance after Installment #1 == 1,500', 1500.0, (float) Customer::find($pharm2Id)->current_balance);
        $this->checkAssertion($stage3, 'Rep 2 Commission Balance after collecting 1,500 @ 4% == 60', 60.0, (float) SalesRepresentative::find($rep2Id)->current_balance);

        // 3.4 Collect partial payment (600 bank) via Receipt Voucher WITHOUT Rep (explicitly null per policy)
        $receiptVoucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'             => 'receipt',
            'account_id'               => $this->accountId(Account::CODE_CUSTOMERS),
            'cost_center_id'           => $ccDistId,
            'sales_representative_id'  => null,
            'sub_ledger_type'          => 'customer',
            'sub_ledger_id'            => $pharm2Id,
            'payment_method'           => 'bank',
            'fund_account_id'          => $this->accountId(Account::CODE_BANKS),
            'bank_id'                  => $bankId,
            'amount'                   => 600,
            'voucher_date'             => '2026-03-15',
            'notes'                    => 'تحصيل جزئي بنكي بدون مندوب',
            'auto_settle_installments' => true,
        ]);
        $this->checkApiResponse($stage3, 'Create Receipt Voucher without Rep (600 Bank)', $receiptVoucherRes);

        $this->checkAssertion($stage3, 'Bank after Receipt Voucher == 200,600', 200600.0, $this->accountBalance(Account::CODE_BANKS));
        $this->checkAssertion($stage3, 'Pharmacy 2 balance after Receipt Voucher == 900', 900.0, (float) Customer::find($pharm2Id)->current_balance);
        $this->checkAssertion($stage3, 'Rep 2 balance unchanged (60) after non-rep voucher', 60.0, (float) SalesRepresentative::find($rep2Id)->current_balance);

        // 3.5 Pay partial Supplier 2 debt (1,600 bank) via Payment Voucher
        $supPayRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->accountId(Account::CODE_SUPPLIERS),
            'cost_center_id'  => $ccDistId,
            'sub_ledger_type' => 'supplier',
            'sub_ledger_id'   => $sup2Id,
            'payment_method'  => 'bank',
            'fund_account_id' => $this->accountId(Account::CODE_BANKS),
            'bank_id'         => $bankId,
            'amount'          => 1600,
            'voucher_date'    => '2026-03-18',
            'notes'           => 'سداد جزء من مستحقات مصنع الشفاء الدوائي',
        ]);
        $this->checkApiResponse($stage3, 'Create Supplier Payment Voucher (1,600 Bank)', $supPayRes);

        $this->checkAssertion($stage3, 'Bank after Supplier Payment == 199,000', 199000.0, $this->accountBalance(Account::CODE_BANKS));
        $this->checkAssertion($stage3, 'Supplier 2 balance after Payment == 2,000', 2000.0, (float) Supplier::find($sup2Id)->current_balance);

        // 3.6 Rep 1 Financial Movement: Pay out earned commission (40 cash) via Payment Voucher
        $repPayRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->accountId(Account::CODE_SALES_REPS_LEDGER),
            'cost_center_id'  => $ccDistId,
            'sub_ledger_type' => 'sales_representative',
            'sub_ledger_id'   => $rep1Id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'     => $treasuryId,
            'amount'          => 40,
            'voucher_date'    => '2026-03-20',
            'notes'           => 'صرف عمولة المندوب الأول',
        ]);
        $this->checkApiResponse($stage3, 'Create Rep 1 Commission Payout Voucher (40 Cash)', $repPayRes);

        $this->checkAssertion($stage3, 'Treasury after Rep 1 Payout == 99,260', 99260.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage3, 'Rep 1 balance after Payout == 0', 0.0, (float) SalesRepresentative::find($rep1Id)->current_balance);
        $this->assertAccountingInvariants($stage3);

        // 3.7 Verify Sales Representative Statement & Performance Report endpoints
        $rep1StmtRes = $this->getJson("/api/sales-representatives/{$rep1Id}/statement");
        $this->checkApiResponse($stage3, 'Fetch Rep 1 Detailed Statement', $rep1StmtRes);
        $this->checkAssertion($stage3, 'Rep 1 Statement earned_commission == 40', 40.0, (float) $rep1StmtRes->json('data.summary.earned_commission'));
        $this->checkAssertion($stage3, 'Rep 1 Statement total_paid_out == 40', 40.0, (float) $rep1StmtRes->json('data.summary.total_paid_out'));
        $this->checkAssertion($stage3, 'Rep 1 Statement settlements_count == 1', 1, (int) $rep1StmtRes->json('data.summary.settlements_count'));
        $this->checkAssertion($stage3, 'Rep 1 Statement customers_count == 2', 2, (int) $rep1StmtRes->json('data.summary.customers_count'));

        $rep2StmtRes = $this->getJson("/api/sales-representatives/{$rep2Id}/statement");
        $this->checkApiResponse($stage3, 'Fetch Rep 2 Detailed Statement', $rep2StmtRes);
        $this->checkAssertion($stage3, 'Rep 2 Statement earned_commission == 60', 60.0, (float) $rep2StmtRes->json('data.summary.earned_commission'));
        $this->checkAssertion($stage3, 'Rep 2 Statement current_balance == 60', 60.0, (float) $rep2StmtRes->json('data.summary.current_balance'));
        $this->checkAssertion($stage3, 'Rep 2 Statement customers_count == 1', 1, (int) $rep2StmtRes->json('data.summary.customers_count'));

        $repPerfRes = $this->getJson('/api/reports/sales/representatives-performance?from_date=2026-01-01&to_date=2026-12-31');
        $this->checkApiResponse($stage3, 'Fetch Representatives Performance Report', $repPerfRes);
        $perfRows = collect($repPerfRes->json('data'))->keyBy('sales_representative_id');
        $this->checkAssertion($stage3, 'Rep 1 Perf Report has account_id', $this->accountId(Account::CODE_SALES_REPS_LEDGER), (int) ($perfRows[$rep1Id]['account_id'] ?? 0));
        $this->checkAssertion($stage3, 'Rep 1 Perf Report paid_out_amount == 40', 40.0, (float) ($perfRows[$rep1Id]['paid_out_amount'] ?? -1));
        $this->checkAssertion($stage3, 'Rep 2 Perf Report earned_commission == 60', 60.0, (float) ($perfRows[$rep2Id]['earned_commission'] ?? -1));

        // =========================================================================
        // STAGE 4: Operating Expenses & Cost Centers
        // =========================================================================
        $stage4 = 'Stage 4: Operating Expenses & Cost Centers';

        // Enable requires_cost_center on 4101
        $opExAccount = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $updAccRes = $this->putJson("/api/accounts/{$opExAccount->id}", [
            'name'                 => $opExAccount->name,
            'parent_id'            => $opExAccount->parent_id,
            'type'                 => $opExAccount->type,
            'requires_cost_center' => true,
        ]);
        $this->checkApiResponse($stage4, 'Set requires_cost_center=true on 4101', $updAccRes);

        // Create 2 Expense items
        $exp1Res = $this->postJson('/api/expenses', ['name' => 'مصروف وقود وتوزيع']);
        $this->checkApiResponse($stage4, 'Create Expense 1 (Fuel)', $exp1Res);
        $exp1Id = $this->extractId($exp1Res);

        $exp2Res = $this->postJson('/api/expenses', ['name' => 'مصروف إيجار المكتب الإداري']);
        $this->checkApiResponse($stage4, 'Create Expense 2 (Rent)', $exp2Res);
        $exp2Id = $this->extractId($exp2Res);

        // Negative test: verify missing cost_center_id is rejected (422)
        $noCcRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $opExAccount->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $exp1Id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'     => $treasuryId,
            'amount'          => 100,
            'voucher_date'    => '2026-04-01',
        ]);
        $this->checkAssertion($stage4, 'Expense voucher without cost_center_id rejected with 422', 422, $noCcRes->getStatusCode());

        // Record Expense 1 (300 cash) on Distribution Cost Center
        $exp1PayRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $opExAccount->id,
            'cost_center_id'  => $ccDistId,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $exp1Id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'     => $treasuryId,
            'amount'          => 300,
            'voucher_date'    => '2026-04-01',
            'notes'           => 'سداد وقود سيارات التوزيع',
        ]);
        $this->checkApiResponse($stage4, 'Record Operating Expense 1 (300 Cash, CC-DIST)', $exp1PayRes);

        // Record Expense 2 (500 bank) on Admin Cost Center
        $exp2PayRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $opExAccount->id,
            'cost_center_id'  => $ccAdminId,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $exp2Id,
            'payment_method'  => 'bank',
            'fund_account_id' => $this->accountId(Account::CODE_BANKS),
            'bank_id'         => $bankId,
            'amount'          => 500,
            'voucher_date'    => '2026-04-05',
            'notes'           => 'سداد إيجار المكتب الإداري',
        ]);
        $this->checkApiResponse($stage4, 'Record Operating Expense 2 (500 Bank, CC-ADMIN)', $exp2PayRes);

        $this->checkAssertion($stage4, 'Operating Expenses GL 4101 == 800', 800.0, $this->accountBalance(Account::CODE_EXPENSES));
        $this->checkAssertion($stage4, 'Treasury after OpEx 1 == 98,960', 98960.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage4, 'Bank after OpEx 2 == 198,500', 198500.0, $this->accountBalance(Account::CODE_BANKS));
        $this->assertAccountingInvariants($stage4);

        // =========================================================================
        // STAGE 5: Final Reconciliation & Fiscal Year Closing
        // =========================================================================
        $stage5 = 'Stage 5: Final Reconciliation & Fiscal Year Closing';

        // 5.1 Final batch quantities & total inventory valuation
        $expectedBatches = [
            'AMX-OP1' => 0.0,
            'AMX-P1'  => 15.0,
            'PAR-OP1' => 10.0,
            'PAR-P1'  => 10.0,
            'INS-OP1' => 8.0,
            'INS-P2'  => 15.0,
        ];
        foreach ($expectedBatches as $batchNum => $expQty) {
            $actualQty = (float) ItemBatch::where('batch_number', $batchNum)->value('current_quantity');
            $this->checkAssertion($stage5, "Final Batch {$batchNum} quantity", $expQty, $actualQty);
        }

        // 5.2 Final sub-ledger & GL balances + Inventory Valuation Report
        $this->checkAssertion($stage5, 'Final Inventory GL 1104 == 8,100', 8100.0, $this->accountBalance(Account::CODE_INVENTORY));
        $valReportRes = $this->getJson('/api/reports/inventory/valuation');
        $this->checkApiResponse($stage5, 'Fetch Inventory Valuation Report', $valReportRes);
        $this->checkAssertion($stage5, 'Inventory Valuation Report total_inventory_value == 8,100', 8100.0, (float) $valReportRes->json('total_inventory_value'));
        $this->checkAssertion($stage5, 'Final Pharmacy 1 == 0', 0.0, (float) Customer::find($pharm1Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Pharmacy 2 == 900', 900.0, (float) Customer::find($pharm2Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Pharmacy 3 == 0', 0.0, (float) Customer::find($pharm3Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Supplier 1 == 0', 0.0, (float) Supplier::find($sup1Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Supplier 2 == 2,000', 2000.0, (float) Supplier::find($sup2Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Rep 1 == 0', 0.0, (float) SalesRepresentative::find($rep1Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Rep 2 == 60', 60.0, (float) SalesRepresentative::find($rep2Id)->current_balance);
        $this->checkAssertion($stage5, 'Final Treasury == 98,960', 98960.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage5, 'Final Bank == 198,500', 198500.0, $this->accountBalance(Account::CODE_BANKS));

        // 5.3 Net Profit before closing: Revenues (3,800) - Expenses (2,100 COGS + 400 Shortage + 100 Rep Comm + 800 OpEx = 3,400) = +400
        $actualRevenues = $this->accountBalance(Account::CODE_INCOME) + $this->accountBalance(Account::CODE_SURPLUS_INCOME);
        $actualExpenses = $this->accountBalance(Account::CODE_COGS)
            + $this->accountBalance(Account::CODE_SHORTAGE_EXPENSE)
            + $this->accountBalance(Account::CODE_SALES_REP_COMMISSIONS)
            + $this->accountBalance(Account::CODE_EXPENSES);
        $this->checkAssertion($stage5, 'Pre-Closing Net Profit == 400', 400.0, $actualRevenues - $actualExpenses);

        // 5.4 Close Fiscal Year
        if ($fiscalYearId) {
            $closeRes = $this->postJson("/api/fiscal-years/{$fiscalYearId}/close");
            $this->checkApiResponse($stage5, 'Close Fiscal Year 2026', $closeRes);

            $fy = FiscalYear::find($fiscalYearId);
            $this->checkAssertion($stage5, 'Fiscal Year status == closed', FiscalYear::STATUS_CLOSED, $fy?->status);
            $this->checkAssertion($stage5, 'Sales Revenue GL 3101 zeroed after closing', 0.0, $this->accountBalance(Account::CODE_INCOME));
            $this->checkAssertion($stage5, 'COGS GL 4201 zeroed after closing', 0.0, $this->accountBalance(Account::CODE_COGS));
            $this->checkAssertion($stage5, 'Operating Expenses GL 4101 zeroed after closing', 0.0, $this->accountBalance(Account::CODE_EXPENSES));
            $this->checkAssertion($stage5, 'Shortage Expense GL 4102 zeroed after closing', 0.0, $this->accountBalance(Account::CODE_SHORTAGE_EXPENSE));
            $this->checkAssertion($stage5, 'Rep Commissions GL 4105 zeroed after closing', 0.0, $this->accountBalance(Account::CODE_SALES_REP_COMMISSIONS));
            $this->checkAssertion($stage5, 'Retained Earnings GL 2203 == Net Profit (400)', 400.0, $this->accountBalance(Account::CODE_RETAINED_EARNINGS));
        }

        $this->assertAccountingInvariants('Stage 5: After Fiscal Year Closing');

        // 5.5 Multi-year transition & closed-period verification (2026 -> 2027)
        $stage5Multi = 'Stage 5.5: Multi-Year Closing & Transition (2027)';

        // Dashboard stats for closed 2026 must exclude TYPE_CLOSING
        $dashRes = $this->getJson('/api/manager/dashboard/stats?from_date=2026-01-01&to_date=2026-12-31');
        $this->checkApiResponse($stage5Multi, 'Fetch Manager Dashboard Stats for Closed 2026', $dashRes);
        $this->checkAssertion($stage5Multi, 'Dashboard 2026 Net Profit == 400', 400.0, (float) $dashRes->json('data.kpis.net_profit.value'));
        $this->checkAssertion($stage5Multi, 'Dashboard 2026 Revenue == 3,800', 3800.0, (float) $dashRes->json('data.kpis.net_profit.revenue'));
        $this->checkAssertion($stage5Multi, 'Dashboard 2026 COGS == 2,100', 2100.0, (float) $dashRes->json('data.kpis.net_profit.cogs'));
        $this->checkAssertion($stage5Multi, 'Dashboard 2026 Expenses == 1,300', 1300.0, (float) $dashRes->json('data.kpis.net_profit.expenses'));

        // Pre-closing vs Post-closing Trial Balance for 2026
        $tbPreRes = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fiscalYearId}&exclude_closing=1");
        $this->checkApiResponse($stage5Multi, 'Fetch 2026 Pre-Closing Trial Balance', $tbPreRes);
        $tbPreIncome = collect($tbPreRes->json('data'))->firstWhere('code', Account::CODE_INCOME);
        $this->checkAssertion($stage5Multi, '2026 Pre-Closing Trial Balance 3101 == 3,800', 3800.0, (float) ($tbPreIncome['closing_balance'] ?? 0));

        // Open Fiscal Year 2027 and verify carried-forward balances & zeroed expense sub-ledgers
        $fy2027Res = $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة المالية 2027',
            'start_date' => '2027-01-01',
            'end_date'   => '2027-12-31',
            'status'     => 'open',
        ]);
        $this->checkApiResponse($stage5Multi, 'Create Fiscal Year 2027', $fy2027Res);
        $fy2027Id = $this->extractId($fy2027Res);

        $tb2027Res = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy2027Id}");
        $this->checkApiResponse($stage5Multi, 'Fetch 2027 Opening Trial Balance', $tb2027Res);
        $tb2027Rows = collect($tb2027Res->json('data'))->keyBy('code');
        $this->checkAssertion($stage5Multi, '2027 Carry-Forward Treasury 1101 == 98,960', 98960.0, (float) ($tb2027Rows[Account::CODE_TREASURY]['opening_balance'] ?? 0));
        $this->checkAssertion($stage5Multi, '2027 Carry-Forward Retained Earnings 2203 == 400', 400.0, (float) ($tb2027Rows[Account::CODE_RETAINED_EARNINGS]['opening_balance'] ?? 0));
        $this->checkAssertion($stage5Multi, '2027 Carry-Forward Revenue 3101 == 0', 0.0, (float) ($tb2027Rows[Account::CODE_INCOME]['opening_balance'] ?? -1));
        $this->checkAssertion($stage5Multi, '2027 Carry-Forward OpEx 4101 == 0', 0.0, (float) ($tb2027Rows[Account::CODE_EXPENSES]['opening_balance'] ?? -1));

        $expSub2027Res = $this->getJson("/api/reports/financial/sub-ledger-summary?sub_ledger_type=expense&fiscal_year_id={$fy2027Id}");
        $this->checkApiResponse($stage5Multi, 'Fetch 2027 Expense Sub-Ledger Summary', $expSub2027Res);
        $this->checkAssertion($stage5Multi, '2027 Expense Sub-Ledger opening_balance == 0', 0.0, (float) $expSub2027Res->json('grandSummary.total_opening_balance'));
        $this->checkAssertion($stage5Multi, '2027 Expense Sub-Ledger is_reconciled == true', true, (bool) $expSub2027Res->json('grandSummary.is_reconciled'));

        // Close 2027 and verify reopening 2026 is blocked (422)
        if ($fy2027Id && $fiscalYearId) {
            $close2027Res = $this->postJson("/api/fiscal-years/{$fy2027Id}/close");
            $this->checkApiResponse($stage5Multi, 'Close Fiscal Year 2027', $close2027Res);

            $reopen2026BlockedRes = $this->postJson("/api/fiscal-years/{$fiscalYearId}/reopen");
            $this->checkAssertion($stage5Multi, 'Reopening 2026 blocked (422) while 2027 is closed', 422, $reopen2026BlockedRes->getStatusCode());
        }

        if (!empty($this->findings)) {
            $this->fail(json_encode($this->findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        $this->assertEmpty($this->findings);
    }

    /**
     * Stage 6 (Independent Test): Sale Update & Voucher Delete Reversal Audit.
     */
    public function test_sale_update_and_voucher_delete_audit(): void
    {
        $stage6 = 'Stage 6: Sale Update & Voucher Delete';
        $this->seedAndAuthenticate();

        // Minimal setup
        $this->postJson('/api/fiscal-years', [
            'name'       => 'سنة التعديل والحذف 2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => 'open',
        ]);

        $ccId = $this->extractId($this->postJson('/api/cost-centers', [
            'code'      => 'CC-TEST',
            'name'      => 'مركز اختبار',
            'is_active' => true,
        ]));

        $storeId = $this->extractId($this->postJson('/api/stores', ['name' => 'مخزن الاختبار']));
        $catId = $this->extractId($this->postJson('/api/categories', ['name' => 'أدوية اختبار']));
        $unitId = $this->extractId($this->postJson('/api/units', ['name' => 'علبة', 'short_name' => 'علبة']));

        $itemRes = $this->postJson('/api/items', [
            'name'          => 'دواء اختبار التعديل',
            'item_type'     => 'product',
            'category_id'   => $catId,
            'base_unit_id'  => $unitId,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => true,
            'units'         => [
                [
                    'unit_id'           => $unitId,
                    'conversion_factor' => 1,
                    'cost'              => 100,
                    'price'             => 150,
                ],
            ],
        ]);
        $itemId = $this->extractId($itemRes);
        $itemUnitId = (int) DB::table('item_units')->where('item_id', $itemId)->value('id');

        $repId = $this->extractId($this->postJson('/api/sales-representatives', [
            'code'            => 'REP-T1',
            'name'            => 'مندوب اختبار',
            'commission_rate' => 5,
            'is_active'       => true,
        ]));

        $customerId = $this->extractId($this->postJson('/api/customers', [
            'name'                    => 'صيدلية اختبار',
            'credit_limit'            => 50000,
            'sales_representative_id' => $repId,
        ]));

        $treasuryId = $this->extractId($this->postJson('/api/treasuries', [
            'name'            => 'خزينة اختبار',
            'opening_balance' => 10000,
        ]));

        // Opening stock: 20 boxes @ 100 = 2,000
        $this->postJson('/api/opening-stocks', [
            'store_id'     => $storeId,
            'opening_date' => '2026-01-05',
            'items'        => [
                [
                    'item_id'      => $itemId,
                    'item_unit_id' => $itemUnitId,
                    'batch_number' => 'TST-B1',
                    'expiry_date'  => '2027-12-31',
                    'quantity'     => 20,
                    'unit_cost'    => 100,
                ],
            ],
        ]);

        // ---------------------------------------------------------------------
        // 6A. Create Cash Sale (10 boxes @ 150 = 1,500) then UPDATE to 6 boxes (900)
        // ---------------------------------------------------------------------
        $saleRes = $this->postJson('/api/sales', [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccId,
            'treasury_id'             => $treasuryId,
            'customer_id'             => $customerId,
            'sales_representative_id' => $repId,
            'invoice_date'            => '2026-03-01',
            'payment_type'            => 'cash',
            'subtotal'                => 1500,
            'discount_amount'         => 0,
            'tax_amount'              => 0,
            'grand_total'             => 1500,
            'items'                   => [
                [
                    'item_id'         => $itemId,
                    'item_unit_id'    => $itemUnitId,
                    'quantity'        => 10,
                    'unit_price'      => 150,
                    'subtotal'        => 1500,
                    'discount_amount' => 0,
                    'grand_total'     => 1500,
                ],
            ],
        ]);
        $this->checkApiResponse($stage6, 'Create Initial Cash Sale (10 boxes = 1,500)', $saleRes);
        $saleId = $this->extractId($saleRes);

        // Update Sale from 10 boxes to 6 boxes (900, COGS 600, Rep Comm 5% = 45)
        $updateSaleRes = $this->putJson("/api/sales/{$saleId}", [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccId,
            'treasury_id'             => $treasuryId,
            'customer_id'             => $customerId,
            'sales_representative_id' => $repId,
            'invoice_date'            => '2026-03-01',
            'payment_type'            => 'cash',
            'subtotal'                => 900,
            'discount_amount'         => 0,
            'tax_amount'              => 0,
            'grand_total'             => 900,
            'items'                   => [
                [
                    'item_id'         => $itemId,
                    'item_unit_id'    => $itemUnitId,
                    'quantity'        => 6,
                    'unit_price'      => 150,
                    'subtotal'        => 900,
                    'discount_amount' => 0,
                    'grand_total'     => 900,
                ],
            ],
        ]);
        $this->checkApiResponse($stage6, 'Update Cash Sale to 6 boxes (900)', $updateSaleRes);

        $batchQtyAfterUpdate = (float) ItemBatch::where('batch_number', 'TST-B1')->value('current_quantity');
        $this->checkAssertion($stage6, '6A: Batch TST-B1 qty restored to 14 after sale update', 14.0, $batchQtyAfterUpdate);
        $this->checkAssertion($stage6, '6A: Inventory GL 1104 == 1,400 after sale update', 1400.0, $this->accountBalance(Account::CODE_INVENTORY));
        $this->checkAssertion($stage6, '6A: Treasury GL 1101 == 10,900 after sale update', 10900.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage6, '6A: Sales Revenue GL 3101 == 900 after sale update', 900.0, $this->accountBalance(Account::CODE_INCOME));
        $this->checkAssertion($stage6, '6A: COGS GL 4201 == 600 after sale update', 600.0, $this->accountBalance(Account::CODE_COGS));
        $this->checkAssertion($stage6, '6A: Rep balance == 45 (5% of 900) after sale update', 45.0, (float) SalesRepresentative::find($repId)->current_balance);
        $this->assertAccountingInvariants('Stage 6A: After Sale Update');

        // ---------------------------------------------------------------------
        // 6B. Create Credit Sale (1,500) + Receipt Voucher (400 with Rep) then DELETE Voucher
        // ---------------------------------------------------------------------
        $creditSaleRes = $this->postJson('/api/sales', [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccId,
            'customer_id'             => $customerId,
            'sales_representative_id' => $repId,
            'invoice_date'            => '2026-03-05',
            'payment_type'            => 'credit',
            'subtotal'                => 1500,
            'discount_amount'         => 0,
            'tax_amount'              => 0,
            'grand_total'             => 1500,
            'items'                   => [
                [
                    'item_id'         => $itemId,
                    'item_unit_id'    => $itemUnitId,
                    'quantity'        => 10,
                    'unit_price'      => 150,
                    'subtotal'        => 1500,
                    'discount_amount' => 0,
                    'grand_total'     => 1500,
                ],
            ],
        ]);
        $this->checkApiResponse($stage6, '6B: Create Credit Sale (1,500)', $creditSaleRes);

        $voucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'            => 'receipt',
            'account_id'              => $this->accountId(Account::CODE_CUSTOMERS),
            'cost_center_id'          => $ccId,
            'sales_representative_id' => $repId,
            'sub_ledger_type'         => 'customer',
            'sub_ledger_id'           => $customerId,
            'payment_method'          => 'cash',
            'fund_account_id'         => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'             => $treasuryId,
            'amount'                  => 400,
            'voucher_date'            => '2026-03-10',
            'notes'                   => 'سند قبض لاختبار الحذف وعكس القيد والعمولة',
        ]);
        $this->checkApiResponse($stage6, '6B: Create Receipt Voucher (400 Cash with Rep)', $voucherRes);
        $voucherId = $this->extractId($voucherRes);

        // Delete the receipt voucher
        $deleteVoucherRes = $this->deleteJson("/api/vouchers/{$voucherId}");
        $this->checkApiResponse($stage6, '6B: Delete Receipt Voucher', $deleteVoucherRes, [200, 204]);

        $this->checkAssertion($stage6, '6B: Customer balance restored to 1,500 after voucher delete', 1500.0, (float) Customer::find($customerId)->current_balance);
        $this->checkAssertion($stage6, '6B: Treasury restored to 10,900 after voucher delete', 10900.0, $this->accountBalance(Account::CODE_TREASURY));
        $this->checkAssertion($stage6, '6B: Rep balance restored to 45 after voucher delete', 45.0, (float) SalesRepresentative::find($repId)->current_balance);
        $this->checkAssertion($stage6, '6B: Rep Commission Expense GL 4105 restored to 45 after voucher delete', 45.0, $this->accountBalance(Account::CODE_SALES_REP_COMMISSIONS));
        $this->assertAccountingInvariants('Stage 6B: After Voucher Delete');

        if (!empty($this->findings)) {
            $this->fail(json_encode($this->findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        $this->assertEmpty($this->findings);
    }

    /**
     * Verify PharmaDemoScenarioSeeder runs cleanly and leaves Fiscal Year 2026 open with exact balanced numbers.
     */
    public function test_pharma_demo_scenario_seeder_produces_balanced_open_year(): void
    {
        $this->seed(PharmaDemoScenarioSeeder::class);

        $fy = FiscalYear::where('name', 'السنة المالية 2026')->first();
        $this->assertNotNull($fy);
        $this->assertSame(FiscalYear::STATUS_OPEN, $fy->status);

        $this->assertEqualsWithDelta(98960.0, $this->accountBalance(Account::CODE_TREASURY), 0.01);
        $this->assertEqualsWithDelta(198500.0, $this->accountBalance(Account::CODE_BANKS), 0.01);
        $this->assertEqualsWithDelta(8100.0, $this->accountBalance(Account::CODE_INVENTORY), 0.01);
        $this->assertEqualsWithDelta(900.0, $this->accountBalance(Account::CODE_CUSTOMERS), 0.01);
        $this->assertEqualsWithDelta(2000.0, $this->accountBalance(Account::CODE_SUPPLIERS), 0.01);
        $this->assertEqualsWithDelta(60.0, $this->accountBalance(Account::CODE_SALES_REPS_LEDGER), 0.01);
        $this->assertEqualsWithDelta(3800.0, $this->accountBalance(Account::CODE_INCOME), 0.01);
        $this->assertEqualsWithDelta(2100.0, $this->accountBalance(Account::CODE_COGS), 0.01);
        $this->assertEqualsWithDelta(800.0, $this->accountBalance(Account::CODE_EXPENSES), 0.01);
        $this->assertEqualsWithDelta(400.0, $this->accountBalance(Account::CODE_SHORTAGE_EXPENSE), 0.01);
        $this->assertEqualsWithDelta(100.0, $this->accountBalance(Account::CODE_SALES_REP_COMMISSIONS), 0.01);

        $this->assertAccountingInvariants('PharmaDemoScenarioSeeder');
        $this->assertEmpty($this->findings, json_encode($this->findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Audit Sales Representative detailed statement, advance payout (negative balance),
     * advance recovery receipt, date filtering, and performance report reconciliation.
     */
    public function test_sales_representative_statement_advance_and_recovery_audit(): void
    {
        $stageRep = 'Rep Statement, Advance & Recovery Audit';
        $this->seedAndAuthenticate();

        $this->postJson('/api/fiscal-years', [
            'name'       => 'سنة اختبار المناديب 2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => 'open',
        ]);

        $ccId = $this->extractId($this->postJson('/api/cost-centers', [
            'code'      => 'CC-REP',
            'name'      => 'مركز توزيع المناديب',
            'is_active' => true,
        ]));

        $storeId = $this->extractId($this->postJson('/api/stores', ['name' => 'مخزن اختبار المناديب']));
        $catId = $this->extractId($this->postJson('/api/categories', ['name' => 'أدوية مناديب']));
        $unitId = $this->extractId($this->postJson('/api/units', ['name' => 'علبة', 'short_name' => 'علبة']));

        $itemId = $this->extractId($this->postJson('/api/items', [
            'name'          => 'صنف اختبار المناديب',
            'item_type'     => 'product',
            'category_id'   => $catId,
            'base_unit_id'  => $unitId,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => true,
            'units'         => [
                [
                    'unit_id'           => $unitId,
                    'conversion_factor' => 1,
                    'cost'              => 50,
                    'price'             => 100,
                ],
            ],
        ]));
        $itemUnitId = (int) DB::table('item_units')->where('item_id', $itemId)->value('id');

        $repId = $this->extractId($this->postJson('/api/sales-representatives', [
            'code'            => 'REP-ADV',
            'name'            => 'مندوب السلف والتسوية',
            'commission_rate' => 5,
            'is_active'       => true,
        ]));

        $customerId = $this->extractId($this->postJson('/api/customers', [
            'name'                    => 'صيدلية العميل المسند',
            'credit_limit'            => 50000,
            'sales_representative_id' => $repId,
        ]));

        $treasuryId = $this->extractId($this->postJson('/api/treasuries', [
            'name'            => 'خزينة المناديب',
            'opening_balance' => 10000,
        ]));

        $this->postJson('/api/opening-stocks', [
            'store_id'     => $storeId,
            'opening_date' => '2026-01-05',
            'items'        => [
                [
                    'item_id'      => $itemId,
                    'item_unit_id' => $itemUnitId,
                    'batch_number' => 'REP-B1',
                    'expiry_date'  => '2027-12-31',
                    'quantity'     => 20,
                    'unit_cost'    => 50,
                ],
            ],
        ]);

        // 1. Cash sale of 1,000 on 2026-03-01 -> earned commission = 50
        $saleRes = $this->postJson('/api/sales', [
            'invoice_type'            => 'sale',
            'store_id'                => $storeId,
            'cost_center_id'          => $ccId,
            'treasury_id'             => $treasuryId,
            'customer_id'             => $customerId,
            'sales_representative_id' => $repId,
            'invoice_date'            => '2026-03-01',
            'payment_type'            => 'cash',
            'subtotal'                => 1000,
            'discount_amount'         => 0,
            'tax_amount'              => 0,
            'grand_total'             => 1000,
            'items'                   => [
                [
                    'item_id'         => $itemId,
                    'item_unit_id'    => $itemUnitId,
                    'quantity'        => 10,
                    'unit_price'      => 100,
                    'subtotal'        => 1000,
                    'discount_amount' => 0,
                    'grand_total'     => 1000,
                ],
            ],
        ]);
        $this->checkApiResponse($stageRep, 'Cash Sale 1,000 via Rep (50 Commission)', $saleRes);

        // 2. Pay out 200 on 2026-03-10 (50 earned commission + 150 advance -> balance = -150)
        $advRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->accountId(Account::CODE_SALES_REPS_LEDGER),
            'cost_center_id'  => $ccId,
            'sub_ledger_type' => 'sales_representative',
            'sub_ledger_id'   => $repId,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'     => $treasuryId,
            'amount'          => 200,
            'voucher_date'    => '2026-03-10',
            'notes'           => 'صرف مستحقات وسلفة للمندوب',
        ]);
        $this->checkApiResponse($stageRep, 'Pay Out 200 (50 Comm + 150 Advance)', $advRes);
        $this->checkAssertion($stageRep, 'Rep balance == -150 after advance', -150.0, (float) SalesRepresentative::find($repId)->current_balance);

        // 3. Recover 100 on 2026-04-05 (receipt from rep -> balance = -50)
        $recRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $this->accountId(Account::CODE_SALES_REPS_LEDGER),
            'cost_center_id'  => $ccId,
            'sub_ledger_type' => 'sales_representative',
            'sub_ledger_id'   => $repId,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->accountId(Account::CODE_TREASURY),
            'treasury_id'     => $treasuryId,
            'amount'          => 100,
            'voucher_date'    => '2026-04-05',
            'notes'           => 'استرداد جزء من سلفة المندوب',
        ]);
        $this->checkApiResponse($stageRep, 'Recover 100 Advance from Rep', $recRes);
        $this->checkAssertion($stageRep, 'Rep balance == -50 after partial recovery', -50.0, (float) SalesRepresentative::find($repId)->current_balance);
        $this->assertAccountingInvariants($stageRep);

        // 4. Verify full statement endpoint
        $fullStmt = $this->getJson("/api/sales-representatives/{$repId}/statement");
        $this->checkApiResponse($stageRep, 'Fetch Full Rep Statement', $fullStmt);
        $this->checkAssertion($stageRep, 'Statement earned_commission == 50', 50.0, (float) $fullStmt->json('data.summary.earned_commission'));
        $this->checkAssertion($stageRep, 'Statement total_paid_out == 200', 200.0, (float) $fullStmt->json('data.summary.total_paid_out'));
        $this->checkAssertion($stageRep, 'Statement total_recovered == 100', 100.0, (float) $fullStmt->json('data.summary.total_recovered'));
        $this->checkAssertion($stageRep, 'Statement net_paid_out == 100', 100.0, (float) $fullStmt->json('data.summary.net_paid_out'));
        $this->checkAssertion($stageRep, 'Statement current_balance == -50', -50.0, (float) $fullStmt->json('data.summary.current_balance'));
        $this->checkAssertion($stageRep, 'Statement settlements_count == 2', 2, (int) $fullStmt->json('data.summary.settlements_count'));
        $this->checkAssertion($stageRep, 'Statement commission_items_count == 1', 1, (int) $fullStmt->json('data.summary.commission_items_count'));
        $this->checkAssertion($stageRep, 'Statement customers_count == 1', 1, (int) $fullStmt->json('data.summary.customers_count'));

        // 5. Verify date-filtered statement (April only -> only recovery voucher appears)
        $aprilStmt = $this->getJson("/api/sales-representatives/{$repId}/statement?from_date=2026-04-01&to_date=2026-04-30");
        $this->checkApiResponse($stageRep, 'Fetch April-Filtered Rep Statement', $aprilStmt);
        $this->checkAssertion($stageRep, 'April Statement earned_commission == 0', 0.0, (float) $aprilStmt->json('data.summary.earned_commission'));
        $this->checkAssertion($stageRep, 'April Statement total_paid_out == 0', 0.0, (float) $aprilStmt->json('data.summary.total_paid_out'));
        $this->checkAssertion($stageRep, 'April Statement total_recovered == 100', 100.0, (float) $aprilStmt->json('data.summary.total_recovered'));
        $this->checkAssertion($stageRep, 'April Statement settlements_count == 1', 1, (int) $aprilStmt->json('data.summary.settlements_count'));

        // 6. Verify performance report reflects paid_out, recovered, net_paid_out, and account_id
        $perfRes = $this->getJson('/api/reports/sales/representatives-performance?from_date=2026-01-01&to_date=2026-12-31');
        $this->checkApiResponse($stageRep, 'Fetch Rep Performance Report with Recovery', $perfRes);
        $perfRow = collect($perfRes->json('data'))->firstWhere('sales_representative_id', $repId);
        $this->checkAssertion($stageRep, 'Perf Report account_id matches 2105', $this->accountId(Account::CODE_SALES_REPS_LEDGER), (int) ($perfRow['account_id'] ?? 0));
        $this->checkAssertion($stageRep, 'Perf Report paid_out_amount == 200', 200.0, (float) ($perfRow['paid_out_amount'] ?? -1));
        $this->checkAssertion($stageRep, 'Perf Report recovered_amount == 100', 100.0, (float) ($perfRow['recovered_amount'] ?? -1));
        $this->checkAssertion($stageRep, 'Perf Report net_paid_out_amount == 100', 100.0, (float) ($perfRow['net_paid_out_amount'] ?? -1));
        $this->checkAssertion($stageRep, 'Perf Report current_balance == -50', -50.0, (float) ($perfRow['current_balance'] ?? 0));

        if (!empty($this->findings)) {
            $this->fail(json_encode($this->findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        $this->assertEmpty($this->findings);
    }
}
