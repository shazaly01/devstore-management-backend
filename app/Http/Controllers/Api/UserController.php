<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\Api\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function __construct()
    {
        $this->authorizeResource(User::class, 'user');
    }

    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 15);

        $users = User::with(['roles', 'store', 'treasury', 'bank', 'costCenter', 'salesRepresentative', 'employee'])
            ->when($request->filled('type'), function ($query) use ($request) {
                $query->where('type', $request->type);
            })
            ->latest()
            ->paginate($perPage);

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request)
    {
        $validated = $request->validated();

        DB::beginTransaction();
        try {
            $userData = [
                'full_name'               => $validated['full_name'],
                'username'                => $validated['username'],
                'email'                   => $validated['email'] ?? null,
                'phone'                   => $validated['phone'] ?? null,
                'password'                => Hash::make($validated['password']),
                'type'                    => $validated['type'],
                'store_id'                => $validated['store_id'] ?? null,
                'treasury_id'             => $validated['treasury_id'] ?? null,
                'bank_id'                 => $validated['bank_id'] ?? null,
                'cost_center_id'          => $validated['cost_center_id'] ?? null,
                'sales_representative_id' => $validated['sales_representative_id'] ?? null,
                'employee_id'             => $validated['employee_id'] ?? null,
                'price_list_id'           => $validated['price_list_id'] ?? null,
                'stock_control'           => (bool) ($validated['stock_control'] ?? false),
            ];

            $user = User::create($userData);

            $user->assignRole($validated['roles']);
            DB::commit();

            return new UserResource($user->load(['roles', 'store', 'treasury', 'bank', 'costCenter', 'salesRepresentative', 'employee']));
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Failed to create user.', 'error' => $e->getMessage()], 500);
        }
    }

    public function show(User $user)
    {
        return new UserResource($user->load(['roles', 'store', 'treasury', 'bank', 'costCenter', 'salesRepresentative', 'employee']));
    }

    public function update(UpdateUserRequest $request, User $user)
    {
        $validated = $request->validated();

        DB::beginTransaction();
        try {
            $userData = [
                'full_name'     => $validated['full_name'],
                'username'      => $validated['username'],
                'email'         => $validated['email'] ?? $user->email,
                'phone'         => array_key_exists('phone', $validated) ? $validated['phone'] : $user->phone,
                'type'          => $validated['type'],
                'store_id'       => $validated['store_id'] ?? $user->store_id,
                'treasury_id'    => $validated['treasury_id'] ?? $user->treasury_id,
                'bank_id'        => $validated['bank_id'] ?? $user->bank_id,
                'cost_center_id' => array_key_exists('cost_center_id', $validated)
                    ? $validated['cost_center_id']
                    : $user->cost_center_id,
                'sales_representative_id' => array_key_exists('sales_representative_id', $validated)
                    ? $validated['sales_representative_id']
                    : $user->sales_representative_id,
                'employee_id'    => array_key_exists('employee_id', $validated)
                    ? $validated['employee_id']
                    : $user->employee_id,
                'price_list_id'  => array_key_exists('price_list_id', $validated)
                    ? $validated['price_list_id']
                    : $user->price_list_id,
                'stock_control'  => isset($validated['stock_control']) 
                    ? (bool) $validated['stock_control'] 
                    : (bool) $user->stock_control,
            ];

            if (!empty($validated['password'])) {
                $userData['password'] = Hash::make($validated['password']);
            }

            $user->update($userData);

            $user->syncRoles($validated['roles']);
            DB::commit();

            return new UserResource($user->fresh()->load(['roles', 'store', 'treasury', 'bank', 'costCenter', 'salesRepresentative', 'employee']));
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Failed to update user.', 'error' => $e->getMessage()], 500);
        }
    }

    public function destroy(User $user)
    {
        if ($user->hasRole('Super Admin')) {
            abort(Response::HTTP_FORBIDDEN, 'Cannot delete a Super Admin user.');
        }

        $user->delete();
        return response()->noContent();
    }
}