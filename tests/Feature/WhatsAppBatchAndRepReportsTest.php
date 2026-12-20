<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Services\WhatsApp\Handlers\HelpQueryHandler;
use App\Services\WhatsApp\Handlers\ItemBatchReportQueryHandler;
use App\Services\WhatsApp\Handlers\ItemPriceInquiryHandler;
use App\Services\WhatsApp\Handlers\ItemStockQueryHandler;
use App\Services\WhatsApp\Handlers\LatestInvoiceQueryHandler;
use App\Services\WhatsApp\Handlers\LowStockQueryHandler;
use App\Services\WhatsApp\Handlers\PartyBalanceQueryHandler;
use App\Services\WhatsApp\Handlers\RepCustomersQueryHandler;
use App\Services\WhatsApp\Handlers\RepStatementQueryHandler;
use App\Services\WhatsApp\IntentParsingService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WhatsAppBatchAndRepReportsTest extends TestCase
{
    use DatabaseTransactions;

    protected Store $store;
    protected Unit $unit;
    protected Category $category;
    protected Account $customerAccount;
    protected Account $supplierAccount;
    protected Account $repAccount;
    protected Account $treasuryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Setting::clearRuntimeCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'item.view',
            'batch.view',
            'sale.draft',
            'sale.create',
            'sale.view',
            'customer.view',
            'supplier.view',
            'sales_representative.view',
            'report.inventory',
            'report.financial',
            'report.sub_ledger',
            'dashboard.manager',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'api']);
        }

        $this->customerAccount = Account::firstOrCreate(
            ['code' => Account::CODE_CUSTOMERS],
            ['name' => 'العملاء', 'type' => 'customer', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $this->supplierAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SUPPLIERS],
            ['name' => 'الموردين', 'type' => 'supplier', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $this->repAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SALES_REPS_LEDGER],
            ['name' => 'ذمم المناديب', 'type' => 'system', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $this->treasuryAccount = Account::firstOrCreate(
            ['code' => Account::CODE_TREASURY],
            ['name' => 'الخزينة الرئيسية', 'type' => 'cash', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $inventoryAccount = Account::firstOrCreate(
            ['code' => Account::CODE_INVENTORY],
            ['name' => 'المخزون الرئيسي', 'type' => 'system', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );

        $this->store = Store::first() ?? Store::create([
            'name'       => 'المخزن الرئيسي الاختباري',
            'account_id' => $inventoryAccount->id,
        ]);
        $this->unit = Unit::firstOrCreate(['name' => 'علبة']);
        $this->category = Category::firstOrCreate(['name' => 'أدوية اختبارية']);
    }

    protected function makeUserWithPermissions(array $permissions, ?int $repId = null, ?int $storeId = null): User
    {
        $roleName = 'test_wa_role_' . uniqid();
        $role = Role::create(['name' => $roleName, 'guard_name' => 'api']);
        if (!empty($permissions)) {
            $role->givePermissionTo($permissions);
        }

        $user = User::create([
            'full_name'               => 'مستخدم اختبار ' . uniqid(),
            'username'                => 'wa_user_' . uniqid(),
            'email'                   => 'wa_' . uniqid() . '@example.test',
            'phone'                   => '2499' . random_int(10000000, 99999999),
            'password'                => 'Password123!',
            'type'                    => 'regular',
            'store_id'                => $storeId,
            'sales_representative_id' => $repId,
        ]);

        $user->assignRole($role);

        return $user->fresh(['roles', 'store', 'salesRepresentative']);
    }

    protected function createItemWithBatches(string $name, float $cost, float $price): Item
    {
        $item = Item::create([
            'category_id'   => $this->category->id,
            'name'          => $name,
            'item_type'     => 'product',
            'base_unit_id'  => $this->unit->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => true,
        ]);

        ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->unit->id,
            'conversion_factor' => 1.0,
            'cost'              => $cost,
            'price'             => $price,
        ]);

        ItemStock::create([
            'item_id'          => $item->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 80,
            'reorder_level'    => 10,
        ]);

        // 1. تشغيلة منتهية الصلاحية (20 علبة)
        ItemBatch::create([
            'item_id'          => $item->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'LOT-EXP-01',
            'expiry_date'      => now()->subDays(15)->toDateString(),
            'current_quantity' => 20,
            'unit_cost'        => $cost,
            'is_active'        => true,
        ]);

        // 2. تشغيلة قريبة من الانتهاء خلال 30 يوم (25 علبة)
        ItemBatch::create([
            'item_id'          => $item->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'LOT-SOON-02',
            'expiry_date'      => now()->addDays(30)->toDateString(),
            'current_quantity' => 25,
            'unit_cost'        => $cost,
            'is_active'        => true,
        ]);

        // 3. تشغيلة صالحة طويلة الأمد (35 علبة)
        ItemBatch::create([
            'item_id'          => $item->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'LOT-VALID-03',
            'expiry_date'      => now()->addDays(300)->toDateString(),
            'current_quantity' => 35,
            'unit_cost'        => $cost,
            'is_active'        => true,
        ]);

        return $item;
    }

    public function test_batch_reports_respect_setting_flag_and_hide_costs_from_reps(): void
    {
        $item = $this->createItemWithBatches('أوجمنتين اختباري 1جم', 4500, 6000);
        $admin = $this->makeUserWithPermissions(['item.view', 'batch.view', 'report.inventory', 'report.financial']);
        $rep = SalesRepresentative::create([
            'code'                  => 'REP-' . random_int(900, 999),
            'name'                  => 'مندوب اختبار باتش',
            'account_id'            => $this->repAccount->id,
            'commission_rate'       => 3.0,
            'sales_commission_rate' => 2.0,
            'is_active'             => true,
        ]);
        $repUser = $this->makeUserWithPermissions(['sale.draft', 'item.view'], $rep->id, $this->store->id);

        // 1. عند تعطيل نظام الباتشات في الضبط
        Setting::set('inventory_enable_batches', false, 'boolean', 'inventory');

        $batchHandler = app(ItemBatchReportQueryHandler::class);
        $disabledReply = $batchHandler->handle(['intent' => 'batch_report', 'user' => $admin]);
        $this->assertStringContainsString('غير مفعّل حالياً', $disabledReply);

        $stockHandler = app(ItemStockQueryHandler::class);
        $classicStockReply = $stockHandler->handle(['intent' => 'item_stock', 'item_name' => 'أوجمنتين اختباري', 'user' => $admin]);
        $this->assertStringNotContainsString('LOT-EXP-01', $classicStockReply);

        // 2. عند تفعيل نظام الباتشات في الضبط
        Setting::set('inventory_enable_batches', true, 'boolean', 'inventory');
        Setting::set('inventory_expiry_warning_days', 90, 'integer', 'inventory');
        Setting::set('inventory_block_expired_sale', true, 'boolean', 'inventory');

        // أ. تقرير المخزون للمدير يعرض الصالح للبيع (60) مقابل المنتهي (20) وقائمة الباتشات
        $batchStockReply = $stockHandler->handle(['intent' => 'item_stock', 'item_name' => 'أوجمنتين اختباري', 'user' => $admin]);
        $this->assertStringContainsString('LOT-EXP-01', $batchStockReply);
        $this->assertStringContainsString('LOT-SOON-02', $batchStockReply);
        $this->assertStringContainsString('LOT-VALID-03', $batchStockReply);
        $this->assertStringContainsString('الصالح للبيع', $batchStockReply);
        $this->assertStringContainsString('60 علبة', $batchStockReply);
        $this->assertStringContainsString('منتهي: 20 علبة', $batchStockReply);

        // ب. استعلام السعر والتوفر للمندوب يحسب الصالح فقط (60) بدون المنتهي وبدون أي تكلفة (4,500)
        $priceHandler = app(ItemPriceInquiryHandler::class);
        $repPriceReply = $priceHandler->handle(['intent' => 'rep_item_inquiry', 'item_name' => 'أوجمنتين اختباري', 'user' => $repUser]);
        $this->assertStringContainsString('60 علبة', $repPriceReply);
        $this->assertStringContainsString('LOT-SOON-02', $repPriceReply);
        $this->assertStringContainsString('LOT-VALID-03', $repPriceReply);
        $this->assertStringNotContainsString('LOT-EXP-01', $repPriceReply);
        $this->assertStringNotContainsString('4,500', $repPriceReply);

        // ج. رادار الصلاحيات للمدير يعرض التكلفة، بينما المندوب المقيّد يُوجَّه للاستعلام بصنف محدد
        $radarAdminReply = $batchHandler->handle(['intent' => 'batch_report', 'batch_filter' => 'all', 'user' => $admin]);
        $this->assertStringContainsString('LOT-EXP-01', $radarAdminReply);
        $this->assertStringContainsString('LOT-SOON-02', $radarAdminReply);
        $this->assertStringContainsString('التكلفة:', $radarAdminReply);

        $radarRepReply = $batchHandler->handle(['intent' => 'batch_report', 'batch_filter' => 'all', 'user' => $repUser]);
        $this->assertStringContainsString('باتشات [اسم الصنف]', $radarRepReply);
        $this->assertStringNotContainsString('التكلفة:', $radarRepReply);

        // د. استعلام باتشات الصنف للمندوب يظهر الصالح فقط وبدون تكلفة
        $itemBatchesRepReply = $batchHandler->handle(['intent' => 'batch_report', 'item_name' => 'أوجمنتين اختباري', 'user' => $repUser]);
        $this->assertStringContainsString('LOT-SOON-02', $itemBatchesRepReply);
        $this->assertStringNotContainsString('LOT-EXP-01', $itemBatchesRepReply);
        $this->assertStringNotContainsString('تكلفة:', $itemBatchesRepReply);

        // هـ. البحث المباشر برقم الباتش
        $lotLookupReply = $batchHandler->handle(['intent' => 'batch_report', 'batch_number' => 'lot-soon-02', 'user' => $admin]);
        $this->assertStringContainsString('LOT-SOON-02', $lotLookupReply);
        $this->assertStringContainsString('أوجمنتين اختباري', $lotLookupReply);
        $this->assertStringContainsString('التكلفة:', $lotLookupReply);
    }

    public function test_low_stock_uses_sellable_batches_when_batches_enabled(): void
    {
        Setting::set('inventory_enable_batches', true, 'boolean', 'inventory');
        Setting::set('inventory_block_expired_sale', true, 'boolean', 'inventory');

        $expiredOnlyItem = Item::create([
            'category_id'   => $this->category->id,
            'name'          => 'صنف منتهي بالكامل اختباري',
            'item_type'     => 'product',
            'base_unit_id'  => $this->unit->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => true,
        ]);

        ItemStock::create([
            'item_id'          => $expiredOnlyItem->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 50,
            'reorder_level'    => 10,
        ]);

        ItemBatch::create([
            'item_id'          => $expiredOnlyItem->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'LOT-ALL-DEAD',
            'expiry_date'      => now()->subDays(5)->toDateString(),
            'current_quantity' => 50,
            'unit_cost'        => 100,
            'is_active'        => true,
        ]);

        $lowStockReply = app(LowStockQueryHandler::class)->handle(['intent' => 'low_stock']);
        $this->assertStringContainsString('صنف منتهي بالكامل اختباري', $lowStockReply);
        $this->assertStringContainsString('الصالح للبيع', $lowStockReply);
    }

    public function test_sales_rep_strict_isolation_customers_statement_and_manager_reports(): void
    {
        Setting::set('sales_enable_representatives', true, 'boolean', 'sales');
        Setting::set('inventory_enable_batches', true, 'boolean', 'inventory');

        $rep1 = SalesRepresentative::create([
            'code'                  => 'REP-' . random_int(800, 849),
            'name'                  => 'أحمد المندوب الأول',
            'territory'             => 'الخرطوم شرق',
            'commission_rate'       => 3.5,
            'sales_commission_rate' => 1.5,
            'account_id'            => $this->repAccount->id,
            'opening_balance'       => 0,
            'current_balance'       => 18500,
            'is_active'             => true,
        ]);

        $rep2 = SalesRepresentative::create([
            'code'                  => 'REP-' . random_int(850, 899),
            'name'                  => 'خالد المندوب الثاني',
            'territory'             => 'أمدرمان',
            'commission_rate'       => 4.0,
            'sales_commission_rate' => 2.0,
            'account_id'            => $this->repAccount->id,
            'opening_balance'       => 0,
            'current_balance'       => 9000,
            'is_active'             => true,
        ]);

        $rep1User = $this->makeUserWithPermissions(['sale.draft', 'item.view'], $rep1->id, $this->store->id);
        $managerUser = $this->makeUserWithPermissions([
            'sales_representative.view',
            'report.financial',
            'customer.view',
            'supplier.view',
            'dashboard.manager',
        ]);

        $pharmacy1 = Customer::create([
            'name'                    => 'صيدلية الشفاء الاختبارية',
            'phone'                   => '0911111111',
            'credit_limit'            => 50000,
            'account_id'              => $this->customerAccount->id,
            'opening_balance'         => 0,
            'current_balance'         => 75000, // متجاوزة للحد
            'sales_representative_id' => $rep1->id,
        ]);

        $pharmacy2 = Customer::create([
            'name'                    => 'صيدلية النور المنافسة',
            'phone'                   => '0922222222',
            'credit_limit'            => 100000,
            'account_id'              => $this->customerAccount->id,
            'opening_balance'         => 0,
            'current_balance'         => 120000,
            'sales_representative_id' => $rep2->id,
        ]);

        $supplier = Supplier::create([
            'name'            => 'شركة النيل للأدوية الاختبارية',
            'phone'           => '0933333333',
            'account_id'      => $this->supplierAccount->id,
            'opening_balance' => 0,
            'current_balance' => 250000,
        ]);

        // فاتورة مبيعات مؤكدة للمندوب 1 (بيع + تحصيل فوري جزئي)
        Sale::create([
            'invoice_type'                 => 'sale',
            'status'                       => Sale::STATUS_CONFIRMED,
            'store_id'                     => $this->store->id,
            'customer_id'                  => $pharmacy1->id,
            'user_id'                      => $managerUser->id,
            'invoice_date'                 => now(),
            'payment_type'                 => 'credit',
            'subtotal'                     => 100000,
            'discount_amount'              => 0,
            'tax_amount'                   => 0,
            'grand_total'                  => 100000,
            'cash_amount'                  => 40000,
            'bank_amount'                  => 0,
            'sales_representative_id'      => $rep1->id,
            'sales_commission_rate'        => 1.5,
            'sales_commission_amount'      => 1500,
            'collection_representative_id' => $rep1->id,
            'commission_rate'              => 3.5,
            'commission_amount'            => 1400,
        ]);

        // فاتورة مؤكدة لصيدلية المندوب 2
        Sale::create([
            'invoice_type'            => 'sale',
            'status'                  => Sale::STATUS_CONFIRMED,
            'store_id'                => $this->store->id,
            'customer_id'             => $pharmacy2->id,
            'user_id'                 => $managerUser->id,
            'invoice_date'            => now(),
            'payment_type'            => 'credit',
            'subtotal'                => 80000,
            'discount_amount'         => 0,
            'tax_amount'              => 0,
            'grand_total'             => 80000,
            'sales_representative_id' => $rep2->id,
            'sales_commission_rate'   => 2.0,
            'sales_commission_amount' => 1600,
        ]);

        // سند قبض من الصيدلية 1 عبر المندوب 1
        Voucher::create([
            'voucher_type'            => 'receipt',
            'account_id'              => $this->customerAccount->id,
            'sub_ledger_type'         => Customer::class,
            'sub_ledger_id'           => $pharmacy1->id,
            'payment_method'          => 'cash',
            'fund_account_id'         => $this->treasuryAccount->id,
            'amount'                  => 60000,
            'sales_representative_id' => $rep1->id,
            'commission_rate'         => 3.5,
            'commission_amount'       => 2100,
            'voucher_date'            => now(),
            'user_id'                 => $managerUser->id,
        ]);

        // سند صرف مستحقات للمندوب 1
        Voucher::create([
            'voucher_type'    => 'payment',
            'account_id'      => $this->repAccount->id,
            'sub_ledger_type' => SalesRepresentative::class,
            'sub_ledger_id'   => $rep1->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'amount'          => 3000,
            'voucher_date'    => now(),
            'user_id'         => $managerUser->id,
        ]);

        // 1. صلاحيات Resolver للمندوب
        $resolver = app(WhatsAppUserResolverService::class);
        $this->assertTrue($resolver->canHandleIntent($rep1User, 'rep_customers'));
        $this->assertTrue($resolver->canHandleIntent($rep1User, 'rep_statement'));
        $this->assertTrue($resolver->canHandleIntent($rep1User, 'party_balance'));
        $this->assertTrue($resolver->canHandleIntent($rep1User, 'latest_invoice'));
        $this->assertTrue($resolver->isRestrictedToOwnRepresentative($rep1User));
        $this->assertFalse($resolver->isRestrictedToOwnRepresentative($managerUser));

        // 2. المندوب 1 يستعلم عن صيدلياته -> يرى صيدلية الشفاء فقط مع تنبيه تجاوز الحد ولا يرى صيدلية المندوب 2
        $repCustomersHandler = app(RepCustomersQueryHandler::class);
        $myPharmaciesReply = $repCustomersHandler->handle(['intent' => 'rep_customers', 'user' => $rep1User]);
        $this->assertStringContainsString('صيدلية الشفاء الاختبارية', $myPharmaciesReply);
        $this->assertStringContainsString('تجاوز الحد', $myPharmaciesReply);
        $this->assertStringNotContainsString('صيدلية النور المنافسة', $myPharmaciesReply);

        // حتى لو حاول المندوب 1 تمرير اسم المندوب 2، يُجبر على رؤية صيدلياته هو فقط
        $tamperedRepReply = $repCustomersHandler->handle([
            'intent'   => 'rep_customers',
            'rep_name' => 'خالد المندوب الثاني',
            'user'     => $rep1User,
        ]);
        $this->assertStringContainsString('أحمد المندوب الأول', $tamperedRepReply);
        $this->assertStringNotContainsString('صيدلية النور المنافسة', $tamperedRepReply);

        // 3. العزل في PartyBalance و LatestInvoice للمندوب
        $partyHandler = app(PartyBalanceQueryHandler::class);
        $ownPartyReply = $partyHandler->handle(['intent' => 'party_balance', 'party_name' => 'صيدلية الشفاء الاختبارية', 'user' => $rep1User]);
        $this->assertStringContainsString('75,000', $ownPartyReply);

        $otherPartyReply = $partyHandler->handle(['intent' => 'party_balance', 'party_name' => 'صيدلية النور المنافسة', 'user' => $rep1User]);
        $this->assertStringContainsString('لم يتم العثور', $otherPartyReply);

        $supplierBlockedForRep = $partyHandler->handle([
            'intent'     => 'party_balance',
            'party_name' => 'شركة النيل للأدوية الاختبارية',
            'party_type' => 'supplier',
            'user'       => $rep1User,
        ]);
        $this->assertStringContainsString('غير مخول', $supplierBlockedForRep);

        // المدير يرى رصيد المورد بنجاح
        $supplierForManager = $partyHandler->handle([
            'intent'     => 'party_balance',
            'party_name' => 'شركة النيل للأدوية الاختبارية',
            'party_type' => 'supplier',
            'user'       => $managerUser,
        ]);
        $this->assertStringContainsString('250,000', $supplierForManager);
        $this->assertStringContainsString('مستحق للمورد', $supplierForManager);

        // آخر فاتورة لصيدلية المندوب 2 محجوبة عن المندوب 1
        $latestInvoiceHandler = app(LatestInvoiceQueryHandler::class);
        $blockedInvoiceReply = $latestInvoiceHandler->handle([
            'intent'     => 'latest_invoice',
            'party_name' => 'صيدلية النور المنافسة',
            'user'       => $rep1User,
        ]);
        $this->assertStringContainsString('لم نجد', $blockedInvoiceReply);

        // 4. نسب وعمولات ومستحقات المندوب 1 وكشف حسابه
        $repStatementHandler = app(RepStatementQueryHandler::class);
        $commissionsReply = $repStatementHandler->handle([
            'intent'      => 'rep_statement',
            'rep_section' => 'commissions',
            'period'      => 'this_month',
            'user'        => $rep1User,
        ]);
        $this->assertStringContainsString('1.5%', $commissionsReply);
        $this->assertStringContainsString('3.5%', $commissionsReply);
        $this->assertStringContainsString('100,000', $commissionsReply); // المبيعات + التحصيلات
        $this->assertStringContainsString('5,000', $commissionsReply);   // 1500 بيع + 1400 تحصيل فاتورة + 2100 سند قبض
        $this->assertStringContainsString('3,000', $commissionsReply);   // المصروف
        $this->assertStringContainsString('18,500', $commissionsReply);  // الرصيد الصافي

        $statementReply = $repStatementHandler->handle([
            'intent'      => 'rep_statement',
            'rep_section' => 'statement',
            'period'      => 'this_month',
            'user'        => $rep1User,
        ]);
        $this->assertStringContainsString('كشف حساب المندوب', $statementReply);
        $this->assertStringContainsString('صيدلية الشفاء الاختبارية', $statementReply);
        $this->assertStringContainsString('صرف مستحقات', $statementReply);

        // 5. المدير يستعلم عن جميع المناديب وعن المندوب 2 تحديداً
        $allRepsReply = $repStatementHandler->handle([
            'intent' => 'rep_statement',
            'period' => 'this_month',
            'user'   => $managerUser,
        ]);
        $this->assertStringContainsString('أحمد المندوب الأول', $allRepsReply);
        $this->assertStringContainsString('خالد المندوب الثاني', $allRepsReply);

        $managerRep2Pharmacies = $repCustomersHandler->handle([
            'intent'   => 'rep_customers',
            'rep_name' => 'خالد المندوب الثاني',
            'user'     => $managerUser,
        ]);
        $this->assertStringContainsString('صيدلية النور المنافسة', $managerRep2Pharmacies);

        // 6. دليل المساعدة يعرض أوامر المندوب والباتشات ديناميكياً
        $helpHandler = app(HelpQueryHandler::class);
        $repHelp = $helpHandler->handle(['intent' => 'help_menu', 'user' => $rep1User]);
        $this->assertStringContainsString('خدمات المندوب', $repHelp);
        $this->assertStringContainsString('صيدلياتي', $repHelp);
        $this->assertStringContainsString('باتشات [اسم الصنف]', $repHelp);
        $this->assertStringNotContainsString('تقرير الصلاحيات', $repHelp);
        $this->assertStringNotContainsString('الكاش والسيولة', $repHelp);

        $managerHelp = $helpHandler->handle(['intent' => 'help_menu', 'user' => $managerUser]);
        $this->assertStringContainsString('تقارير مناديب المبيعات', $managerHelp);
        $this->assertStringContainsString('تقرير المناديب', $managerHelp);
    }

    public function test_zero_token_quick_patterns_parse_batch_and_rep_queries(): void
    {
        $parser = app(IntentParsingService::class);

        $cases = [
            'تقرير الصلاحيات'             => ['intent' => 'batch_report', 'batch_filter' => 'all'],
            'الباتشات المنتهية'           => ['intent' => 'batch_report', 'batch_filter' => 'expired'],
            'القريبة من الانتهاء'         => ['intent' => 'batch_report', 'batch_filter' => 'expiring_soon'],
            'باتشات بنادول'               => ['intent' => 'batch_report', 'item_name' => 'بنادول'],
            'باتش LOT-2026'               => ['intent' => 'batch_report', 'batch_number' => 'LOT-2026'],
            'صلاحيات خلال 45 يوم'         => ['intent' => 'batch_report', 'batch_filter' => 'expiring_soon', 'warning_days' => 45],
            'صيدلياتي'                    => ['intent' => 'rep_customers'],
            'مديونيات صيدلياتي'           => ['intent' => 'rep_customers'],
            'نسبتي ومستحقاتي'             => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'this_month'],
            'عمولاتي الشهر الماضي'        => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'last_month'],
            'كشف حسابي'                   => ['intent' => 'rep_statement', 'rep_section' => 'statement', 'period' => 'this_month'],
            'كشف حسابي الشامل'            => ['intent' => 'rep_statement', 'rep_section' => 'statement', 'period' => 'all'],
            'تقرير المناديب'              => ['intent' => 'rep_statement', 'rep_section' => 'commissions'],
            'صيدليات المندوب أحمد'        => ['intent' => 'rep_customers', 'rep_name' => 'أحمد'],
            'كشف حساب المندوب أحمد'       => ['intent' => 'rep_statement', 'rep_name' => 'أحمد', 'rep_section' => 'statement'],
            'مستحقات المندوب أحمد'        => ['intent' => 'rep_statement', 'rep_name' => 'أحمد', 'rep_section' => 'commissions'],
        ];

        foreach ($cases as $message => $expected) {
            $parsed = $parser->parseIntent($message, '249912345678');
            $this->assertIsArray($parsed, "Failed parsing quick pattern: {$message}");
            foreach ($expected as $key => $value) {
                $this->assertSame($value, $parsed[$key] ?? null, "Mismatch on '{$key}' for message: {$message}");
            }
        }
    }
}
