<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * الطلبات هنا بتوكنات حقيقية (لا Sanctum::actingAs) لأن إنهاء الجلسات جزء من السلوك المختبَر.
 */
class AccountPasswordTest extends TestCase
{
    use RefreshDatabase;

    private bool $licenseReadOnly = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturnUsing(fn () => [
                'is_read_only' => $this->licenseReadOnly,
                'status'       => $this->licenseReadOnly ? 'expired' : 'active',
                'message'      => 'license',
            ]);
        });
    }

    public function test_user_without_permissions_changes_own_password_and_other_sessions_end(): void
    {
        $user = $this->createUser('cashier');
        $current = $user->createToken('current')->plainTextToken;
        $other = $user->createToken('other')->plainTextToken;

        $this->as($current)->putJson('/api/account/password', $this->change('OldPass123', 'NewPass456'))->assertOk();

        $this->assertTrue(Hash::check('NewPass456', $user->fresh()->password));
        $this->as($current)->getJson('/api/user')->assertOk();
        $this->as($other)->getJson('/api/user')->assertUnauthorized();
        $this->login('cashier', 'OldPass123')->assertUnauthorized();
        $this->login('cashier', 'NewPass456')->assertOk();
    }

    public function test_change_is_rejected_for_wrong_same_short_or_unconfirmed_password(): void
    {
        $user = $this->createUser('cashier');
        $token = $user->createToken('t')->plainTextToken;

        $this->as($token)->putJson('/api/account/password', $this->change('wrong', 'NewPass456'))
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->as($token)->putJson('/api/account/password', ['password' => 'NewPass456', 'password_confirmation' => 'NewPass456'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->as($token)->putJson('/api/account/password', $this->change('OldPass123', 'OldPass123'))
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->as($token)->putJson('/api/account/password', $this->change('OldPass123', '123'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'كلمة المرور الجديدة يجب ألا تقل عن 8 أحرف أو أرقام.');
        $this->as($token)->putJson('/api/account/password', ['password_confirmation' => 'different1'] + $this->change('OldPass123', 'NewPass456'))
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('OldPass123', $user->fresh()->password));
    }

    public function test_forgotten_password_flow_from_admin_reset_to_user_choosing_new_password(): void
    {
        $admin = $this->createManager();
        $user = $this->createUser('forgetful');
        $oldSession = $user->createToken('old')->plainTextToken;

        $temporary = $this->as($admin->createToken('a')->plainTextToken)
            ->postJson("/api/users/{$user->id}/reset-password")
            ->assertOk()
            ->json('temporary_password');

        $this->assertMatchesRegularExpression('/^\d{6}$/', $temporary);
        $this->as($oldSession)->getJson('/api/user')->assertUnauthorized();

        $login = $this->login('forgetful', $temporary)->assertOk()->assertJsonPath('user.must_change_password', true);
        $token = $login->json('access_token');

        // لا شيء متاح قبل اختيار الكلمة الجديدة إلا بيانات الحساب والتغيير والخروج
        $this->as($token)->getJson('/api/lookups/stores')
            ->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->as($token)->getJson('/api/user')->assertOk()->assertJsonPath('must_change_password', true);

        $this->as($token)->putJson('/api/account/password', ['password' => 'MyOwn789x', 'password_confirmation' => 'MyOwn789x'])
            ->assertOk();

        $this->as($token)->getJson('/api/user')->assertOk()->assertJsonPath('must_change_password', false);
        $this->assertNotSame('password_change_required', $this->as($token)->getJson('/api/lookups/stores')->json('code'));
        $this->login('forgetful', $temporary)->assertUnauthorized();
    }

    public function test_reset_is_limited_to_authorized_managers_and_not_for_self_or_super_admin(): void
    {
        $admin = $this->createManager();
        $adminToken = $admin->createToken('a')->plainTextToken;
        $super = $this->createUser('boss');
        $super->assignRole('Super Admin');
        $user = $this->createUser('cashier');

        $this->as($user->createToken('u')->plainTextToken)
            ->postJson("/api/users/{$admin->id}/reset-password")->assertForbidden();
        $this->as($adminToken)->postJson("/api/users/{$super->id}/reset-password")->assertForbidden();
        $this->as($adminToken)->postJson("/api/users/{$admin->id}/reset-password")->assertUnprocessable();

        foreach ([$admin, $super] as $untouched) {
            $this->assertTrue(Hash::check('OldPass123', $untouched->fresh()->password));
        }
    }

    public function test_password_set_by_manager_through_user_form_is_temporary_too(): void
    {
        $token = $this->createManager()->createToken('a')->plainTextToken;
        $payload = [
            'full_name'             => 'موظف جديد',
            'username'              => 'newbie',
            'password'              => 'First1234',
            'password_confirmation' => 'First1234',
            'roles'                 => ['Data Entry'],
            'type'                  => 'regular',
        ];

        $id = $this->as($token)->postJson('/api/users', $payload)->assertCreated()->json('data.id');
        $user = User::findOrFail($id);
        $this->assertTrue($user->must_change_password);

        // تعديل البيانات دون كلمة مرور لا يمس العلامة ولا الجلسات
        $user->update(['must_change_password' => false]);
        $session = $user->createToken('s')->plainTextToken;
        $this->as($token)->putJson("/api/users/{$id}", array_diff_key($payload, ['password' => 1, 'password_confirmation' => 1]))
            ->assertOk();
        $this->assertFalse($user->fresh()->must_change_password);
        $this->as($session)->getJson('/api/user')->assertOk();

        $this->as($token)->putJson("/api/users/{$id}", ['password' => 'Second123', 'password_confirmation' => 'Second123'] + $payload)
            ->assertOk();
        $this->assertTrue($user->fresh()->must_change_password);
        $this->as($session)->getJson('/api/user')->assertUnauthorized();
    }

    public function test_only_failed_logins_are_limited_and_only_for_the_same_username(): void
    {
        $this->createUser('cashier');
        $this->createUser('neighbour');

        for ($i = 0; $i < 7; $i++) {
            $this->login('neighbour', 'OldPass123')->assertOk();
        }
        for ($i = 0; $i < 5; $i++) {
            $this->login('cashier', 'wrong')->assertUnauthorized();
        }

        $this->login('cashier', 'OldPass123')->assertStatus(429);
        $this->login('neighbour', 'OldPass123')->assertOk();

        $this->travel(61)->seconds();
        $this->login('cashier', 'OldPass123')->assertOk();
    }

    public function test_password_change_and_reset_work_while_license_is_read_only(): void
    {
        $adminToken = $this->createManager()->createToken('a')->plainTextToken;
        $user = $this->createUser('cashier');
        $this->licenseReadOnly = true;

        $this->as($user->createToken('u')->plainTextToken)
            ->putJson('/api/account/password', $this->change('OldPass123', 'NewPass456'))->assertOk();
        $this->as($adminToken)->postJson("/api/users/{$user->id}/reset-password")->assertOk();
        $this->as($adminToken)->postJson('/api/users', [])->assertStatus(402);
    }

    public function test_reset_command_recovers_super_admin_but_refuses_system_account(): void
    {
        $super = $this->createUser('boss');
        $super->assignRole('Super Admin');
        $system = $this->createUser('system_core');

        $this->artisan('user:reset-password', ['username' => 'boss'])
            ->expectsConfirmation("إعادة تعيين كلمة مرور ({$super->full_name}) وإنهاء جلساته المفتوحة؟", 'yes')
            ->assertSuccessful();
        $this->assertTrue($super->fresh()->must_change_password);
        $this->assertFalse(Hash::check('OldPass123', $super->fresh()->password));

        $this->artisan('user:reset-password', ['username' => 'system_core'])->assertFailed();
        $this->artisan('user:reset-password', ['username' => 'nobody'])->assertFailed();
        $this->assertTrue(Hash::check('OldPass123', $system->fresh()->password));
    }

    private function createUser(string $username): User
    {
        return User::factory()->create(['username' => $username, 'password' => 'OldPass123']);
    }

    private function createManager(): User
    {
        $manager = $this->createUser('manager');
        $manager->givePermissionTo(
            Permission::whereIn('name', ['user.view', 'user.create', 'user.update'])->where('guard_name', 'api')->get()
        );

        return $manager;
    }

    private function change(string $current, string $new): array
    {
        return ['current_password' => $current, 'password' => $new, 'password_confirmation' => $new];
    }

    private function login(string $username, string $password)
    {
        return $this->postJson('/api/login', ['username' => $username, 'password' => $password]);
    }

    /**
     * طلب بتوكن محدد مع نسيان المستخدم المحفوظ من الطلب السابق داخل نفس الاختبار
     */
    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
