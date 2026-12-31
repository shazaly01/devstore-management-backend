<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\ChangePasswordRequest;
use Illuminate\Http\JsonResponse;

/**
 * كلمة المرور ملك لصاحب الحساب: كل مستخدم يغيّر كلمته هو فقط، بلا صلاحية.
 */
class AccountPasswordController extends Controller
{
    public function update(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        $user->update([
            'password'             => $request->validated('password'),
            'must_change_password' => false,
        ]);

        $user->revokeOtherTokens();

        return response()->json(['message' => 'تم تغيير كلمة المرور بنجاح.']);
    }
}
