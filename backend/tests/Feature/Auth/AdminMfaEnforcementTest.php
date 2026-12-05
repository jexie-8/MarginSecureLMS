<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\University;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

class AdminMfaEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Correct-horse-123!';

    private const BROWSER = [
        'Accept' => 'application/json',
        'Origin' => 'http://localhost:3000',
        'Sec-Fetch-Site' => 'same-site',
        'User-Agent' => 'Mozilla/5.0 Test',
    ];

    private function user(string $role, array $extra = []): User
    {
        $university = University::firstOrCreate(['code' => 'U1'], ['name' => 'Uni']);
        $department = Department::firstOrCreate(['university_id' => $university->id, 'code' => 'D1'], ['name' => 'Dept']);

        $user = User::create([
            'name' => 'Sara', 'email' => uniqid('u').'@example.test', 'password' => self::PASSWORD,
            'role' => $role, 'university_id' => $university->id, 'department_id' => $department->id,
            'account_status' => 'active',
        ]);
        // Not fillable, and TestCase enrols new administrators: set it here.
        $user->forceFill(array_merge(['mfa_confirmed_at' => null], $extra))->save();

        return $user;
    }

    public static function adminRoles(): array
    {
        return [['platform_admin'], ['university_admin'], ['department_admin']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adminRoles')]
    public function test_an_administrator_without_mfa_cannot_reach_any_protected_route(string $role): void
    {
        $admin = $this->user($role);
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! str_starts_with($name, 'margin.') || str_starts_with($name, 'margin.auth.')
                || ! in_array('auth:sanctum', $route->gatherMiddleware(), true)
                || in_array($name, ['margin.mfa.setup', 'margin.mfa.confirm'], true)) {
                continue;
            }
            $method = $route->methods()[0];
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());

            $response = $this->actingAs($admin, 'sanctum')->withHeaders(self::BROWSER)->json($method, $uri);

            $this->assertSame(403, $response->status(), "{$method} {$uri}");
            $this->assertTrue($response->json('mfa_enrolment_required'), "{$method} {$uri}");
            $checked++;
        }

        $this->assertGreaterThan(50, $checked);
    }

    public function test_an_administrator_enrols_at_first_sign_in_and_then_gets_access(): void
    {
        $admin = $this->user('platform_admin');

        $this->withHeaders(self::BROWSER)->postJson('/api/v1/login', ['email' => $admin->email, 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('user.mfa_enabled', false);
        $this->withHeaders(self::BROWSER)->getJson('/api/v1/me')->assertOk();
        $this->withHeaders(self::BROWSER)->getJson('/api/v1/users')->assertForbidden();

        $secret = $this->withHeaders(self::BROWSER)->postJson('/api/v1/mfa/setup', ['password' => self::PASSWORD])
            ->assertOk()->json('secret');
        $code = (new ReflectionMethod(TotpService::class, 'code'))->invoke(new TotpService, $secret, intdiv(time(), 30));
        $this->withHeaders(self::BROWSER)->postJson('/api/v1/mfa/confirm', ['code' => $code])->assertOk();

        $this->withHeaders(self::BROWSER)->getJson('/api/v1/users')->assertOk();
    }

    public function test_an_administrator_cannot_switch_mfa_off(): void
    {
        $admin = $this->user('university_admin', ['mfa_confirmed_at' => now()]);

        $this->actingAs($admin, 'sanctum')->withHeaders(self::BROWSER)
            ->deleteJson('/api/v1/mfa', ['password' => self::PASSWORD])->assertForbidden();

        $this->assertNotNull($admin->fresh()->mfa_confirmed_at);
    }

    public function test_other_roles_are_not_forced_to_enrol(): void
    {
        foreach (['student', 'lecturer', 'teaching_assistant'] as $role) {
            $this->actingAs($this->user($role), 'sanctum')->withHeaders(self::BROWSER)
                ->getJson('/api/v1/courses')->assertOk();
        }
    }

    public function test_the_operator_can_reset_a_lost_authenticator(): void
    {
        $admin = $this->user('department_admin', ['mfa_confirmed_at' => now()]);
        $admin->createToken('phone');

        $this->artisan('margin:mfa-reset', ['email' => $admin->email])->assertSuccessful();

        $this->assertTrue($admin->fresh()->mfaEnrolmentRequired());
        $this->assertSame(0, $admin->tokens()->count());
        $this->assertTrue(AuditLog::query()->where('event', 'mfa.reset_by_operator')->exists());
    }
}
