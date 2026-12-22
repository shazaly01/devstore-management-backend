<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\WhatsApp\QueryHandlerRegistry;
use App\Services\WhatsApp\Handlers\SalesQueryHandler;
use App\Services\WhatsApp\Handlers\PartyBalanceQueryHandler;
use App\Services\WhatsApp\Handlers\ItemStockQueryHandler;
use App\Services\WhatsApp\Handlers\LatestInvoiceQueryHandler;
use App\Services\WhatsApp\Handlers\TopDebtorsQueryHandler;
use App\Services\WhatsApp\Handlers\LowStockQueryHandler;
use App\Services\WhatsApp\Handlers\LiquidityQueryHandler;
use App\Services\WhatsApp\Handlers\TopCreditorsQueryHandler;
use App\Services\WhatsApp\Handlers\ExpensesQueryHandler;
use App\Services\WhatsApp\Handlers\HelpQueryHandler;
use App\Services\WhatsApp\Handlers\SmallTalkQueryHandler;
use App\Services\WhatsApp\Handlers\ItemBatchReportQueryHandler;
use App\Services\WhatsApp\Handlers\ItemPriceInquiryHandler;
use App\Services\WhatsApp\Handlers\RepCustomersQueryHandler;
use App\Services\WhatsApp\Handlers\RepStatementQueryHandler;
use App\Services\WhatsApp\Handlers\SaleDraftWhatsAppHandler;
use App\Services\WhatsApp\Handlers\PurchaseDraftWhatsAppHandler;
use App\Services\WhatsApp\Handlers\AmbiguousDraftWhatsAppHandler;
use App\Services\WhatsApp\Handlers\CreateItemDraftWhatsAppHandler;
use App\Models\Sale;
use App\Models\Purchase;
use App\Models\Voucher;
use App\Models\Item;
use App\Jobs\ExportCriticalDataJob;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * قائمة معالجات استعلامات الواتساب لتسجيلها في النظام
     *
     * @var array<int, class-string>
     */
    protected array $whatsAppHandlers = [
        SalesQueryHandler::class,
        PartyBalanceQueryHandler::class,
        ItemStockQueryHandler::class,
        LatestInvoiceQueryHandler::class,
        TopDebtorsQueryHandler::class,
        LowStockQueryHandler::class,
        LiquidityQueryHandler::class,
        TopCreditorsQueryHandler::class,
        ExpensesQueryHandler::class,
        HelpQueryHandler::class,
        SmallTalkQueryHandler::class,
        ItemPriceInquiryHandler::class,
        ItemBatchReportQueryHandler::class,
        RepCustomersQueryHandler::class,
        RepStatementQueryHandler::class,
        SaleDraftWhatsAppHandler::class,
        PurchaseDraftWhatsAppHandler::class,
        AmbiguousDraftWhatsAppHandler::class,
        CreateItemDraftWhatsAppHandler::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // تسجيل سجل استعلامات الواتساب المركزي كـ Singleton في حاوية الخدمات
        $this->app->singleton(QueryHandlerRegistry::class, function ($app) {
            $registry = new QueryHandlerRegistry();

            foreach ($this->whatsAppHandlers as $handlerClass) {
                $registry->register($app->make($handlerClass));
            }

            return $registry;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // دالة موحدة تضمن جدولة مهمة التحديث مرة واحدة فقط خلال نفس الطلب
        $triggerEmergencyBackup = function (): void {
            if ($this->app->bound('panda.emergency_backup_dispatched')) {
                return;
            }

            $this->app->instance('panda.emergency_backup_dispatched', true);
            ExportCriticalDataJob::dispatchAfterResponse();
        };

        // تشغيل الزناد الذكي لتحديث إكسيل الطوارئ بعد حفظ أو إلغاء فواتير المبيعات
        Sale::saved($triggerEmergencyBackup);
        Sale::deleted($triggerEmergencyBackup);

        // تشغيل الزناد الذكي لتحديث إكسيل الطوارئ بعد حفظ أو إلغاء فواتير المشتريات
        Purchase::saved($triggerEmergencyBackup);
        Purchase::deleted($triggerEmergencyBackup);

        // تشغيل الزناد الذكي لتحديث إكسيل الطوارئ بعد حفظ أو إلغاء سندات القبض والصرف
        Voucher::saved($triggerEmergencyBackup);
        Voucher::deleted($triggerEmergencyBackup);

        // مسح فهرس مطابقة أصناف الواتساب تلقائياً عند تعديل أو إضافة أو حذف أي صنف
        $forgetItemMatcherCache = static function (): void {
            WhatsAppCatalogMatcherService::forgetItemCache();
        };
        Item::saved($forgetItemMatcherCache);
        Item::deleted($forgetItemMatcherCache);
    }
}