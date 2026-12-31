<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * من دخل بكلمة مرور مؤقتة لا يستخدم النظام قبل اختيار كلمته الخاصة.
 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'success' => false,
                'code'    => 'password_change_required',
                'message' => 'يجب اختيار كلمة مرور جديدة قبل متابعة العمل.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
