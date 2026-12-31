<?php

use App\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// --- استيراد الـ Controllers القائمة سابقاً ---
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccountPasswordController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\DashboardController;

// --- استيراد الـ Controllers الخاصة بالنظام المالي والمخزني ---
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\TreasuryController;
use App\Http\Controllers\Api\BankController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FiscalYearController;
use App\Http\Controllers\Api\CostCenterController;
use App\Http\Controllers\Api\JournalEntryController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\ItemBatchController;
use App\Http\Controllers\Api\PriceListController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SaleInstallmentController;

// [تعديل التوافق]: استيراد متحكمات العملاء والموردين المفقودة
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\MyAccountController;
use App\Http\Controllers\Api\PayrollRunController;
use App\Http\Controllers\Api\SalesRepresentativeController;

// --- استيراد متحكمات قسم التقارير الموحد المحدثة ---
use App\Http\Controllers\Api\Reports\InventoryReportController;
use App\Http\Controllers\Api\Reports\FinancialReportController;
use App\Http\Controllers\Api\Reports\SalesReportController;
use App\Http\Controllers\Api\OpeningStockController;
use App\Http\Controllers\Api\TechnicianSaleController;
use App\Http\Controllers\Api\MaterialConsumptionController;

// --- استيراد موديول تفكيك وتجزئة الأصناف المخزنية ---
use App\Http\Controllers\Api\ItemDisassemblyController;

// --- استيراد متحكمات موديول التسعير والعملات الجديد ---
use App\Http\Controllers\Api\PricingController;
use App\Http\Controllers\Api\ExchangeRateController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Api\WhatsAppGatewayController;

use App\Http\Controllers\Api\ImportController;

// --- استيراد متحكم الترخيص وحالة النظام ---
use App\Http\Controllers\Api\LicenseController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\SettingController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// --- المسارات العامة (Public Routes) ---
Route::post('/login', [AuthController::class, 'login']);

Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'handle'])
    ->middleware(\App\Http\Middleware\ValidateWhatsAppSender::class);

Route::prefix('whatsapp-gateway')
    ->middleware(\App\Http\Middleware\EnsureWhatsAppGatewayEnabled::class)
    ->group(function () {
        Route::post('/incoming/{session}', [WhatsAppGatewayController::class, 'incoming'])
            ->name('whatsapp_gateway.incoming');
        Route::post('/send', [WhatsAppGatewayController::class, 'send'])
            ->name('whatsapp_gateway.send');
        Route::get('/media/{token}', [WhatsAppGatewayController::class, 'media'])
            ->name('whatsapp_gateway.media');
    });

// --- مسار عرض شعار الشركة العام للفواتير والتقارير ---
Route::get('/settings/logo', [SettingController::class, 'logo'])->name('settings.logo');

// --- مسارات إدارة واستعلام الترخيص ---
Route::prefix('license')->group(function () {
    Route::get('/status', [LicenseController::class, 'status']);
    Route::post('/activate', [LicenseController::class, 'activate']);
});

// --- المسارات المحمية (Protected Routes) ---
Route::middleware(['auth:sanctum', EnsurePasswordChanged::class])->group(function () {

    // 1. لوحة التحكم (الإحصائيات)
    Route::get('/manager/dashboard/stats', [DashboardController::class, 'getStats']);

    // 1ب. القوائم التشغيلية الخفيفة للشاشات اليومية (معزولة عن صلاحيات إدارة البيانات الأساسية)
    Route::prefix('lookups')->name('lookups.')->group(function () {
        Route::get('stores', [LookupController::class, 'stores'])->name('stores');
        Route::get('items', [LookupController::class, 'items'])->name('items');
        Route::post('items/refresh-stock', [LookupController::class, 'itemsRefreshStock'])->name('items.refresh_stock');
        Route::get('customers', [LookupController::class, 'customers'])->name('customers');
        Route::get('treasuries', [LookupController::class, 'treasuries'])->name('treasuries');
        Route::get('banks', [LookupController::class, 'banks'])->name('banks');
        Route::get('categories', [LookupController::class, 'categories'])->name('categories');
        Route::get('cost-centers', [LookupController::class, 'costCenters'])->name('cost_centers');
        Route::get('sales-representatives', [LookupController::class, 'salesRepresentatives'])->name('sales_representatives');
    });

    // 2. إدارة النسخ الاحتياطي (نسخ، استعادة، وسحب آمن)
    Route::prefix('backups')->name('backups.')->group(function () {
        Route::get('/', [BackupController::class, 'index'])->middleware('can:backup.view');
        Route::post('/', [BackupController::class, 'store'])->middleware('can:backup.create');
        Route::get('/download-url', [BackupController::class, 'getDownloadUrl'])->middleware('can:backup.download');
        Route::get('/download', [BackupController::class, 'download'])->name('download'); // التحقق هنا ذاتي ومحمي بالتوقيع الرقمي المؤقت
        Route::post('/restore', [BackupController::class, 'restore'])->middleware('can:backup.restore');
        Route::delete('/', [BackupController::class, 'destroy'])->middleware('can:backup.delete');
    });

    // إعدادات النظام العامة
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('/', [SettingController::class, 'index'])->name('index');
        Route::get('/runtime', [SettingController::class, 'runtime'])->name('runtime');
        Route::put('/', [SettingController::class, 'update'])->name('update');
        Route::post('/logo', [SettingController::class, 'uploadLogo'])->name('logo.upload');
        Route::delete('/logo', [SettingController::class, 'deleteLogo'])->name('logo.delete');
        Route::get('/reset/preview', [SettingController::class, 'resetPreview'])->name('reset.preview');
        Route::post('/reset', [SettingController::class, 'reset'])
            ->middleware('throttle:5,1')
            ->name('reset');
        Route::get('/{key}', [SettingController::class, 'show'])->name('show');
    });

    // -------------------------------------------------------------
    // --- موديول استيراد البيانات المجمعة من ملفات الإكسيل ---
    // -------------------------------------------------------------
    Route::prefix('import')->name('import.')->group(function () {
        Route::post('customers', [ImportController::class, 'importCustomers'])->name('customers');
        Route::post('suppliers', [ImportController::class, 'importSuppliers'])->name('suppliers');
        Route::post('items', [ImportController::class, 'importItems'])->name('items');
    });

    // 3. إدارة المستخدمين والأدوار
    Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
    Route::apiResource('users', UserController::class);
    Route::get('roles/permissions', [RoleController::class, 'getAllPermissions'])->name('roles.permissions');
    Route::apiResource('roles', RoleController::class);

    // -------------------------------------------------------------
    // --- موديول الحسابات والمالية (المالية، الخزائن, البنوك، القيود) ---
    // -------------------------------------------------------------

    // 4. إدارة شجرة الحسابات وكشوفات الحساب الأساسية
    Route::get('accounts/{account}/statement', [AccountController::class, 'statement'])
         ->name('accounts.statement')
         ->middleware('can:report.account_statement');

    Route::apiResource('accounts', AccountController::class);

    // 5. إدارة الخزائن المالية (الصناديق)
    Route::apiResource('treasuries', TreasuryController::class);

    // 6. إدارة الحسابات البنكية للمنشأة
    Route::apiResource('banks', BankController::class);

    // 7. إدارة بنودس وأنواع المصروفات
    Route::apiResource('expenses', ExpenseController::class);

    // [تعديل التوافق]: إضافة مسارات موديول العملاء والموردين لربطها بالواجهات الأمامية والحساب المجمع
    Route::apiResource('customers', CustomerController::class);
    Route::apiResource('suppliers', SupplierController::class);
    Route::get('employees/{employee}/statement', [EmployeeController::class, 'statement'])
        ->name('employees.statement');
    Route::get('employees/{employee}/purchases/{sale}', [EmployeeController::class, 'purchaseInvoice'])
        ->whereNumber('sale')
        ->name('employees.purchases.show');
    Route::apiResource('employees', EmployeeController::class);

    // حسابي: كشف حساب الموظف المرتبط بالمستخدم المسجّل (الموظف يُستنتج من المستخدم ولا يُقبل من المدخلات)
    Route::get('my-account/statement', [MyAccountController::class, 'statement'])->name('my-account.statement');
    Route::get('my-account/purchases/{sale}', [MyAccountController::class, 'purchaseInvoice'])
        ->whereNumber('sale')
        ->name('my-account.purchases.show');

    // ترحيل رواتب الموظفين الشهرية وصرفها جماعياً
    Route::get('payroll-runs/preview', [PayrollRunController::class, 'preview'])->name('payroll-runs.preview');
    Route::post('payroll-runs/pay', [PayrollRunController::class, 'pay'])->name('payroll-runs.pay');
    Route::apiResource('payroll-runs', PayrollRunController::class)
        ->only(['index', 'store', 'show', 'destroy'])
        ->parameters(['payroll-runs' => 'payroll_run']);
    Route::get('sales-representatives/{sales_representative}/statement', [SalesRepresentativeController::class, 'statement'])
        ->name('sales-representatives.statement');
    Route::apiResource('sales-representatives', SalesRepresentativeController::class)->parameters([
        'sales-representatives' => 'sales_representative'
    ]);

    // 8. إدارة القيود اليومية وسندات الصرف والقبض المركبة
    Route::apiResource('journal-entries', JournalEntryController::class)->parameters([
        'journal-entries' => 'journal_entry'
    ]);

    // 8أ. إدارة السنوات المالية
    Route::get('fiscal-years/{fiscal_year}/closing-preview', [FiscalYearController::class, 'closingPreview'])
        ->name('fiscal-years.closing-preview');
    Route::post('fiscal-years/{fiscal_year}/close', [FiscalYearController::class, 'close'])
        ->name('fiscal-years.close');
    Route::post('fiscal-years/{fiscal_year}/reopen', [FiscalYearController::class, 'reopen'])
        ->name('fiscal-years.reopen');
    Route::apiResource('fiscal-years', FiscalYearController::class)->parameters([
        'fiscal-years' => 'fiscal_year'
    ]);

    // 8ب. إدارة مراكز التكلفة
    Route::apiResource('cost-centers', CostCenterController::class)->parameters([
        'cost-centers' => 'cost_center'
    ]);

    // -------------------------------------------------------------
    // --- موديول المخازن والأصناف (المستودعات والبنية التحتية) ---
    // -------------------------------------------------------------
    Route::apiResource('categories', CategoryController::class);
    Route::apiResource('units', UnitController::class);

    // 9. إدارة المخازن والمستودعات
    Route::apiResource('stores', StoreController::class);

    // جلب فئات الأسعار لتغذية مصفوفة الأصناف ديناميكياً
    Route::get('price-lists', [PriceListController::class, 'index']);
    Route::apiResource('price-lists', PriceListController::class)->only(['store', 'update', 'destroy']);

    // 10. إدارة دليل الأصناف والخدمات والمواد الخام
    Route::post('items/refresh-stock', [ItemController::class, 'refreshStock'])->name('items.refresh_stock');
    Route::put('items/{id}/reorder-level', [ItemController::class, 'updateReorderLevel']);
    Route::put('items/{item}/prices', [ItemController::class, 'updatePrices'])->name('items.prices.update');
    Route::apiResource('items', ItemController::class);

    // إدارة تشغيلات الأصناف وتواريخ الصلاحية (Batch & FEFO)
    Route::prefix('batches')->name('batches.')->group(function () {
        Route::get('/', [ItemBatchController::class, 'index'])->name('index');
        Route::get('/expiry-alerts', [ItemBatchController::class, 'expiryAlerts'])->name('expiry_alerts');
        Route::get('/item/{item}', [ItemBatchController::class, 'byItem'])->name('by_item');
        Route::patch('/{item_batch}/toggle-active', [ItemBatchController::class, 'toggleActive'])->name('toggle_active');
    });

    // -------------------------------------------------------------
    // --- موديول تفكيك وتجزئة الأصناف المخزنية (Disassembly Module) ---
    // -------------------------------------------------------------
    Route::apiResource('item-disassemblies', ItemDisassemblyController::class)->parameters([
        'item-disassemblies' => 'item_disassembly'
    ]);

    // -------------------------------------------------------------
    // --- موديول التسعير المتقدم وأسعار الصرف (Pricing & Currencies) ---
    // -------------------------------------------------------------

    // مسارات إدارة أسعار الصرف
    Route::prefix('exchange-rates')->group(function () {
        Route::get('/', [ExchangeRateController::class, 'index']);
        Route::post('/', [ExchangeRateController::class, 'store']);
        Route::get('/{currency}/history', [ExchangeRateController::class, 'history']);
    });

    // مسارات محرك التسعير والتراجع والرادار
    Route::prefix('pricing')->group(function () {
        Route::post('/bulk-reprice/preview', [PricingController::class, 'preview']);
        Route::post('/bulk-reprice/apply', [PricingController::class, 'apply']);
        Route::get('/radar', [PricingController::class, 'radar']);
        Route::post('/rollback', [PricingController::class, 'rollback']);
        Route::get('/history', [PricingController::class, 'history']);
        Route::get('/batches', [PricingController::class, 'batches']);
        Route::get('/batches/{id}', [PricingController::class, 'batchDetails']);
        Route::post('/foreign-cost/preview', [PricingController::class, 'previewForeignCost']);
        Route::post('/foreign-cost/apply', [PricingController::class, 'applyForeignCost']);
    });

    // -------------------------------------------------------------

    // مسارات موديول المشتريات ومردوداتها المدمج (مع مسار اعتماد المسودة المستقل)
    Route::post('purchases/{purchase}/confirm', [PurchaseController::class, 'confirm'])->name('purchases.confirm');
    Route::apiResource('purchases', PurchaseController::class);

    // مسارات موديول المبيعات ومرتجع الكاشير المدمج (تغطي الإضافة، التعديل الفوري، الاعتماد، الحذف، والاستعراض)
    Route::get('sales/daily-summary', [SaleController::class, 'dailySummary'])->name('sales.daily_summary');
    Route::post('sales/{sale}/confirm', [SaleController::class, 'confirm'])->name('sales.confirm');
    Route::apiResource('sales', SaleController::class);

    // مسارات موديول جدولة الأقساط وتحصيل السدادات وتقارير المديونيات الأسبوعية
    Route::prefix('installments')->name('installments.')->group(function () {
        Route::get('/', [SaleInstallmentController::class, 'index'])->name('index');
        Route::get('/summary', [SaleInstallmentController::class, 'summary'])->name('summary');
        Route::get('/weekly-debt-report', [SaleInstallmentController::class, 'weeklyDebtReport'])->name('weekly_debt_report');
        Route::get('/weekly-debt-report/pdf', [SaleInstallmentController::class, 'weeklyDebtReportPdf'])->name('weekly_debt_report_pdf');
        Route::get('/customer/{customerId}', [SaleInstallmentController::class, 'byCustomer'])->name('by_customer');
        Route::get('/{installment}', [SaleInstallmentController::class, 'show'])->name('show');
        Route::post('/{installment}/collect', [SaleInstallmentController::class, 'collect'])->name('collect');
    });

    Route::prefix('technician')->name('technician.')->group(function () {
        Route::get('sales', [TechnicianSaleController::class, 'index'])->name('sales.index');
        Route::get('sales/{sale}', [TechnicianSaleController::class, 'show'])->name('sales.show');
        Route::patch('sales/{sale}/swap-raw-materials', [TechnicianSaleController::class, 'swapRawMaterials'])->name('sales.swap_raw_materials');
    });

    Route::apiResource('material-consumptions', MaterialConsumptionController::class);

    // مسارات بضاعة أول المدة (مع مسارات مسودات الجرد السريع والاعتماد)
    Route::get('opening-stocks/active-draft', [OpeningStockController::class, 'currentDraft'])->name('opening-stocks.current-draft');
    Route::post('opening-stocks/active-draft', [OpeningStockController::class, 'activeDraft'])->name('opening-stocks.active-draft');
    Route::post('opening-stocks/draft-items', [OpeningStockController::class, 'saveItemToActiveDraft'])->name('opening-stocks.draft-items.save');
    Route::post('opening-stocks/{opening_stock}/draft-items', [OpeningStockController::class, 'upsertDraftItem'])->name('opening-stocks.draft-items.upsert');
    Route::delete('opening-stocks/{opening_stock}/draft-items/{line}', [OpeningStockController::class, 'removeDraftItem'])->name('opening-stocks.draft-items.remove');
    Route::post('opening-stocks/{opening_stock}/confirm', [OpeningStockController::class, 'confirm'])->name('opening-stocks.confirm');
    Route::apiResource('opening-stocks', OpeningStockController::class)->parameters([
        'opening-stocks' => 'opening_stock'
    ]);

    Route::post('vouchers/{voucher}/confirm', [\App\Http\Controllers\Api\VoucherController::class, 'confirm'])->name('vouchers.confirm');
    Route::apiResource('vouchers', \App\Http\Controllers\Api\VoucherController::class);

    // موديول التسويات الجردية المستقل لإدارة كميات المستودعات وفروقات جرد الأصناف (مع مسارات الجرد السريع والاعتماد)
    Route::get('stock-adjustments/active-draft', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'currentDraft'])
        ->name('stock-adjustments.current-draft');
    Route::post('stock-adjustments/active-draft', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'activeDraft'])
        ->name('stock-adjustments.active-draft');
    Route::post('stock-adjustments/draft-items', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'saveItemToActiveDraft'])
        ->name('stock-adjustments.draft-items.save');
    Route::post('stock-adjustments/{stock_adjustment}/draft-items', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'upsertDraftItem'])
        ->name('stock-adjustments.draft-items.upsert');
    Route::delete('stock-adjustments/{stock_adjustment}/draft-items/{line}', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'removeDraftItem'])
        ->name('stock-adjustments.draft-items.remove');
    Route::get('stock-adjustments/{stock_adjustment}/review', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'review'])
        ->name('stock-adjustments.review');
    Route::post('stock-adjustments/{stock_adjustment}/confirm', [\App\Http\Controllers\Api\StockAdjustmentController::class, 'confirm'])
        ->name('stock-adjustments.confirm');
    Route::apiResource('stock-adjustments', \App\Http\Controllers\Api\StockAdjustmentController::class)->parameters([
        'stock-adjustments' => 'stock_adjustment'
    ]);

    // موديول التحويلات بين المخازن (مع مسار اعتماد المسودة المستقل)
    Route::post('stock-transfers/{stock_transfer}/confirm', [\App\Http\Controllers\Api\StockTransferController::class, 'confirm'])
        ->name('stock-transfers.confirm');
    Route::apiResource('stock-transfers', \App\Http\Controllers\Api\StockTransferController::class)->parameters([
        'stock-transfers' => 'stock_transfer'
    ]);

    // -------------------------------------------------------------
    // --- قسم التقارير الموحد والمعزول (Reports Module) ---
    // -------------------------------------------------------------
    Route::prefix('reports')->group(function () {

        // أ. تقارير المخازن والمستودعات اللوجستية التفصيلية
        Route::get('inventory/current-stock', [InventoryReportController::class, 'currentStock'])
            ->middleware('can:report.current_stock');
        Route::get('inventory/stock-card/items', [InventoryReportController::class, 'searchStockCardItems'])
            ->middleware('can:report.stock_card');
        Route::get('inventory/stock-card', [InventoryReportController::class, 'stockCard'])
            ->middleware('can:report.stock_card');
        Route::get('inventory/valuation', [InventoryReportController::class, 'stockValuation'])
            ->middleware('can:report.stock_valuation');
        Route::get('inventory/adjustments-summary', [InventoryReportController::class, 'adjustmentsSummary'])
            ->middleware('can:report.adjustments_summary');

        // ب. التقارير الماليّة والمحاسبيّة الحركية والقوائم الختامية
        Route::get('financial/account-ledger', [FinancialReportController::class, 'accountLedger'])
            ->middleware('can:report.account_statement');
        Route::get('financial/sub-ledger', [FinancialReportController::class, 'subLedgerStatement'])
            ->middleware('can:report.sub_ledger');
        Route::get('financial/sub-ledger-summary', [FinancialReportController::class, 'subLedgerSummary'])
            ->middleware('can:report.sub_ledger_summary');
        Route::get('financial/trial-balance', [FinancialReportController::class, 'trialBalance'])
            ->middleware('can:report.trial_balance');
        Route::get('financial/income-statement', [FinancialReportController::class, 'incomeStatement'])
            ->middleware('can:report.income_statement');
        Route::get('financial/profit-and-loss', [FinancialReportController::class, 'profitAndLoss'])
            ->middleware('can:report.profit_and_loss');
        Route::get('financial/balance-sheet', [FinancialReportController::class, 'balanceSheet'])
            ->middleware('can:report.balance_sheet');
        Route::get('financial/cash-flow', [FinancialReportController::class, 'cashFlow'])
            ->middleware('can:report.cash_flow');

        // جـ. تقارير المبيعات وتحليل الأصناف والخدمات وأداء المناديب
        Route::get('sales/items-search', [SalesReportController::class, 'searchItems'])
            ->middleware('can:report.item_sales');
        Route::get('sales/items-summary', [SalesReportController::class, 'itemsSummary'])
            ->middleware('can:report.item_sales');
        Route::get('sales/representatives-performance', [SalesReportController::class, 'representativesPerformance'])
            ->middleware('can:report.representatives');

    });

    // -------------------------------------------------------------

    // 10ب. بوابة المندوب على الجوال (معزولة: المندوب يُستنتج من المستخدم المسجّل ولا يُقبل من المدخلات)
    Route::prefix('rep')
        ->name('rep.')
        ->middleware(['can:rep_portal.access', \App\Http\Middleware\EnsureActiveSalesRepresentative::class])
        ->group(function () {
            Route::get('summary', [\App\Http\Controllers\Api\RepPortal\RepDashboardController::class, 'summary'])->name('summary');
            Route::get('statement', [\App\Http\Controllers\Api\RepPortal\RepDashboardController::class, 'statement'])->name('statement');
            Route::get('customers', [\App\Http\Controllers\Api\RepPortal\RepCustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{customer}', [\App\Http\Controllers\Api\RepPortal\RepCustomerController::class, 'show'])->name('customers.show');
            Route::get('customers/{customer}/statement', [\App\Http\Controllers\Api\RepPortal\RepCustomerController::class, 'statement'])->name('customers.statement');

            // تحصيلات المندوب (مسودات بانتظار تأكيد المحاسب)
            Route::get('receipts', [\App\Http\Controllers\Api\RepPortal\RepReceiptController::class, 'index'])->name('receipts.index');
            Route::post('receipts', [\App\Http\Controllers\Api\RepPortal\RepReceiptController::class, 'store'])->name('receipts.store');
            Route::get('receipts/{voucher}', [\App\Http\Controllers\Api\RepPortal\RepReceiptController::class, 'show'])->name('receipts.show');
            Route::put('receipts/{voucher}', [\App\Http\Controllers\Api\RepPortal\RepReceiptController::class, 'update'])->name('receipts.update');
            Route::delete('receipts/{voucher}', [\App\Http\Controllers\Api\RepPortal\RepReceiptController::class, 'destroy'])->name('receipts.destroy');

            // طلبات المندوب (مسودات فواتير بانتظار اعتماد مسؤول المبيعات)
            Route::get('items', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'items'])->name('items.index');
            Route::get('sales', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'index'])->name('sales.index');
            Route::post('sales/preview', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'preview'])->name('sales.preview');
            Route::post('sales', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'store'])->name('sales.store');
            Route::get('sales/{sale}', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'show'])->name('sales.show');
            Route::put('sales/{sale}', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'update'])->name('sales.update');
            Route::delete('sales/{sale}', [\App\Http\Controllers\Api\RepPortal\RepSaleController::class, 'destroy'])->name('sales.destroy');
        });

    // -------------------------------------------------------------

    // 11. بيانات المستخدم الحالي وتسجيل الخروج
    Route::get('/user', function (Request $request) {
        $user = $request->user()->load(
            'roles:id,name',
            'roles.permissions:id,name',
            'costCenter:id,code,name,is_active',
            'store:id,name,is_active,wholesale_only,default_to_largest_unit,barcode_invoice_enabled',
            'treasury:id,name,is_active',
            'bank:id,name,is_active'
        );
        return response()->json($user);
    })->withoutMiddleware(EnsurePasswordChanged::class);

    // تغيير المستخدم لكلمة مروره بنفسه (بلا صلاحية)، وهو المتاح وحده مع الخروج لصاحب الكلمة المؤقتة
    Route::put('/account/password', [AccountPasswordController::class, 'update'])
        ->withoutMiddleware(EnsurePasswordChanged::class)
        ->middleware('throttle:10,1')
        ->name('account.password.update');
    Route::post('/logout', [AuthController::class, 'logout'])->withoutMiddleware(EnsurePasswordChanged::class);

});