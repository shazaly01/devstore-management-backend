<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class AuthController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    public function __construct(
        protected LicenseService $licenseService
    ) {}

    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string',
        ]);

        // المحاولات الخاطئة فقط تُحسب، ولكل اسم مستخدم على حدة حتى لا يتعطل بقية أجهزة المحل على نفس الشبكة
        $throttleKey = 'login:' . sha1(Str::lower($request->username) . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => "محاولات دخول خاطئة كثيرة. حاول مرة أخرى بعد {$seconds} ثانية.",
            ], 429);
        }

        $user = User::where('username', $request->username)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            RateLimiter::hit($throttleKey, 60);

            return response()->json(['message' => 'بيانات الدخول غير صحيحة'], 401);
        }

        RateLimiter::clear($throttleKey);

        // --- تحميل الصلاحيات وبيانات الربط التشغيلي (مركز التكلفة، المخزن، الخزينة، البنك) ---
        $user->load([
            'roles',
            'costCenter:id,code,name,is_active',
            'store:id,name,is_active,wholesale_only,default_to_largest_unit,barcode_invoice_enabled',
            'treasury:id,name,is_active',
            'bank:id,name,is_active',
        ]);
        if ($user->hasRole('Super Admin')) {
             $allPermissions = Permission::all();
             if ($user->roles->isNotEmpty()) {
                 $user->roles->first()->permissions = $allPermissions;
             }
        } else {
            $user->load('roles.permissions');
        }

        // --- إنشاء التوكن (هذا هو المفتاح لتطبيقات الهاتف) ---
        // نحذف التوكنات القديمة لتجنب التراكم
        $user->tokens()->delete();

        // ننشئ توكن جديد
        $token = $user->createToken('api_token')->plainTextToken;

        // جلب حالة ترخيص النظام الحالية لإرسالها مع بيانات الدخول
        $licenseStatus = $this->licenseService->getStatus();

        return response()->json([
            'message' => 'Login successful',
            'access_token' => $token, // نعيد التوكن للفرونت
            'user' => $user,
            'license' => $licenseStatus,
        ]);
    }

    public function logout(Request $request)
    {
        // حذف التوكن الحالي فقط
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Logged out']);
    }
}