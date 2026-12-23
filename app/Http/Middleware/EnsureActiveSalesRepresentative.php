<?php

namespace App\Http\Middleware;

use App\Models\SalesRepresentative;
use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * حارس بوابة المندوب على الجوال:
 * يتحقق من تفعيل نظام المناديب ومن ارتباط المستخدم المسجّل بمندوب نشط،
 * ثم يرفق المندوب بالطلب ليعتمد عليه كل ما بعده بدلاً من قبول معرّف المندوب من المدخلات.
 */
class EnsureActiveSalesRepresentative
{
    /**
     * اسم الخاصية التي يُرفق بها المندوب داخل الطلب: $request->attributes->get(self::ATTRIBUTE)
     */
    public const ATTRIBUTE = 'salesRepresentative';

    public function handle(Request $request, Closure $next): Response
    {
        if (!(bool) Setting::get('sales_enable_representatives', false)) {
            return $this->deny('rep_portal_disabled', 'نظام مناديب المبيعات غير مفعّل حالياً.');
        }

        $salesRepresentativeId = $request->user()?->sales_representative_id;
        if (empty($salesRepresentativeId)) {
            return $this->deny('rep_not_linked', 'حسابك غير مرتبط بمندوب مبيعات. تواصل مع مدير النظام لربط حسابك.');
        }

        // SoftDeletes تستبعد المندوب المحذوف تلقائياً
        $salesRepresentative = SalesRepresentative::query()->find((int) $salesRepresentativeId);
        if (!$salesRepresentative || !$salesRepresentative->is_active) {
            return $this->deny('rep_inactive', 'حساب المندوب المرتبط بك موقوف حالياً. تواصل مع مدير النظام.');
        }

        $request->attributes->set(self::ATTRIBUTE, $salesRepresentative);

        return $next($request);
    }

    /**
     * استجابة رفض موحدة تحمل رمزاً ثابتاً لتعرض الواجهة الشاشة المناسبة للحالة
     */
    protected function deny(string $code, string $message): Response
    {
        return response()->json([
            'success' => false,
            'code'    => $code,
            'message' => $message,
        ], Response::HTTP_FORBIDDEN);
    }
}
