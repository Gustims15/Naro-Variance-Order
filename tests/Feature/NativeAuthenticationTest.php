<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Middleware\BindUserAuditContext;
use App\Http\Middleware\RequireActiveUser;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\Support\CvTestDatabase;

class NativeAuthenticationTest extends TestCase
{
    private const string DATABASE = 'Nora_ppc_BF03_Test';

    private bool $transactionStarted = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_guests_cannot_use_preview_or_get_logout(): void
    {
        $this->get('/login?preview=admin')->assertOk()->assertDontSee('Preview Admin');
        foreach (['dashboard', 'imports.index', 'customers.index', 'master-cv.index', 'users.index'] as $route) {
            $this->get(route($route, ['preview' => 'admin']))->assertRedirect(route('login'));
        }
        $this->get('/logout')->assertMethodNotAllowed();
        $this->assertGuest('web');
    }

    public function test_empty_input_requires_both_fields(): void
    {
        $this->from(route('login'))->post(route('login.store'), ['nik' => '', 'password' => ''])
            ->assertRedirect(route('login'))->assertSessionHasErrors(['nik', 'password']);
        $this->assertGuest('web');
    }

    public function test_csrf_rejects_login_and_logout_without_a_valid_token(): void
    {
        $this->app->instance('env', 'local');

        $this->post(route('login.store'), ['nik' => 'csrf-check', 'password' => 'irrelevant'])->assertStatus(419);
        $this->post(route('logout'), ['_token' => 'invalid'])->assertStatus(419);
        $this->assertGuest('web');
    }

    public function test_login_uses_bcrypt_and_regenerates_session_and_preserves_password_whitespace(): void
    {
        $this->useIsolatedDatabase();
        $password = ' '.bin2hex(random_bytes(18)).' ';
        $user = $this->account($password);

        $this->assertTrue(Hash::check($password, $user->Password));
        $this->assertSame('bcrypt', password_get_info($user->Password)['algoName']);
        $this->assertNotSame($password, $user->Password);
        $this->assertFalse(Hash::check(trim($password), $user->Password));

        $this->withSession(['url.intended' => route('imports.index', ['preview' => 'admin'])]);
        $before = session()->getId();
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password, 'remember' => true])
            ->assertRedirect(route('imports.index'))->assertDontSee($password, false);
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotSame($before, session()->getId());
        $this->get(route('dashboard'))->assertOk()->assertSee($user->FullName)->assertSee('Staff');
        $this->get(route('login'))->assertRedirect(route('dashboard'));
    }

    public function test_login_accepts_alphanumeric_nik_with_leading_zeros_and_rejects_username(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $nik = '00A'.bin2hex(random_bytes(5));
        $user = app(AuditService::class)->runWithContext(new AuditContext('bf03-test'),
            fn () => User::factory()->create(['Nik' => $nik, 'Password' => $password, 'IsActive' => true, 'Role' => UserRole::Staff]));

        $this->assertSame($nik, $user->fresh()->Nik);
        $this->assertNotSame($user->User, $user->Nik);
        $this->assertFalse(User::query()->where('Nik', $user->User)->exists());

        $this->from(route('login'))->post(route('login.store'), ['username' => $user->User, 'password' => $password])
            ->assertSessionHasErrors('nik');
        $this->assertGuest('web');
        $this->from(route('login'))->post(route('login.store'), ['nik' => $user->User, 'password' => $password])
            ->assertSessionHasErrors('nik');
        $this->assertGuest('web');

        $this->post(route('login.store'), ['nik' => $nik, 'password' => $password])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_bad_password_unknown_user_and_inactive_account_return_the_same_generic_error(): void
    {
        $this->useIsolatedDatabase();
        Log::spy();
        $password = bin2hex(random_bytes(18));
        $active = $this->account($password);
        $inactive = $this->account($password, active: false);

        foreach ([[$active->Nik, 'incorrect-'.$password], ['unregistered-'.bin2hex(random_bytes(5)), $password],
            [$inactive->Nik, $password]] as [$nik, $supplied]) {
            $response = $this->from(route('login'))->post(route('login.store'), [
                'nik' => $nik,
                'password' => $supplied,
                'preview' => 'admin',
            ]);
            $response->assertRedirect(route('login'))->assertSessionHasErrors(['nik' => 'NIK atau password tidak valid.'])
                ->assertDontSee($supplied, false);
            $this->assertNull(session()->getOldInput('password'));
            $this->assertGuest('web');
        }

        foreach (['debug', 'info', 'warning', 'error', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_credential_limit_normalizes_nik_and_expires(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);

        foreach (range(1, 5) as $attempt) {
            $this->post(route('login.store'), ['nik' => $attempt % 2 ? $user->Nik : strtoupper($user->Nik), 'password' => 'wrong'])
                ->assertSessionHasErrors('nik');
        }
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])
            ->assertStatus(429)->assertHeader('Retry-After')->assertSee('Terlalu banyak percobaan masuk');
        $this->assertGuest('web');
        $this->travel(61)->seconds();
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_ip_limit_covers_many_niks_and_success_clears_credential_counter(): void
    {
        $this->useIsolatedDatabase();
        config(['auth.login_limits.ip_attempts' => 3]);
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);
        $ip = '192.0.2.9';
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => 'wrong'])->assertSessionHasErrors('nik');
        $credentialKey = 'login:nik:'.hash('sha256', $user->Nik."\0".$ip);
        $this->assertSame(1, RateLimiter::attempts($credentialKey));
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])->assertRedirect(route('dashboard'));
        $this->assertSame(0, RateLimiter::attempts($credentialKey));
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login.store'), ['nik' => 'unknown-login-1', 'password' => 'wrong'])->assertSessionHasErrors('nik');
        $this->post(route('login.store'), ['nik' => 'unknown-login-2', 'password' => 'wrong'])->assertSessionHasErrors('nik');
        $this->post(route('login.store'), ['nik' => 'unknown-login-3', 'password' => 'wrong'])->assertStatus(429);
        $this->assertGuest('web');
    }

    public function test_staff_preview_cannot_elevate_and_external_intended_url_is_ignored(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $staff = $this->account($password);

        $this->withSession(['url.intended' => 'https://invalid.example/dashboard'])
            ->post(route('login.store', ['preview' => 'admin']), [
                'nik' => $staff->Nik,
                'password' => $password,
                'Role' => 'Admin',
            ])->assertRedirect(route('dashboard'));
        $this->get('/master-cv?preview=admin')->assertOk()->assertDontSee('manualCvModal', false);
        $this->get('/customers?preview=admin')->assertForbidden();
        $this->get('/kelola-pengguna?preview=admin')->assertForbidden();

        $this->post(route('logout'));
        $admin = $this->account($password, role: UserRole::Admin);
        $this->post(route('login.store'), ['nik' => $admin->Nik, 'password' => $password])->assertRedirect(route('dashboard'));
        $this->get('/customers?preview=staff')->assertOk();
        $this->get('/kelola-pengguna')->assertOk();
        $this->get('/master-cv')->assertOk()->assertSee('belum diaktifkan')->assertDontSee('manualCvModal', false);
    }

    public function test_logout_invalidates_the_session_and_rotates_the_csrf_token(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password]);
        $id = session()->getId();
        $token = session()->token();
        $this->withSession(['retire-me' => 'old-state']);
        $this->post(route('logout'))->assertRedirect(route('login'))->assertSessionMissing('retire-me');
        $this->assertNotSame($id, session()->getId());
        $this->assertNotSame($token, session()->token());
        $this->assertGuest('web');
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_disabled_account_is_removed_from_an_existing_session(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])->assertRedirect(route('dashboard'));

        app(AuditService::class)->runWithContext(new AuditContext('bf03-test'), fn () => $user->forceFill(['IsActive' => false])->save());
        app('auth')->forgetGuards();
        $this->get(route('master-cv.index'))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_request_audit_uses_authenticated_user_and_cleans_up_on_exception(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);
        $audit = app(AuditService::class);
        Route::middleware(['web', 'auth:web', RequireActiveUser::class, BindUserAuditContext::class])
            ->get('/bf03-test/audit', fn () => [
                'actor' => $audit->requireContext()->verifiedActor,
                'device' => $audit->requireContext()->verifiedDevice,
            ]);
        Route::middleware(['web', 'auth:web', RequireActiveUser::class, BindUserAuditContext::class])
            ->get('/bf03-test/audit-error', fn () => throw new RuntimeException('fixture request failed'));

        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password]);
        $this->get('/bf03-test/audit?username=forged&Role=Admin&device=forged')
            ->assertOk()->assertExactJson(['actor' => $user->User, 'device' => null]);
        $this->assertAuditContextCleared($audit);

        $this->withoutExceptionHandling();
        try {
            $this->get('/bf03-test/audit-error');
            $this->fail('Expected the fixture request to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('fixture request failed', $exception->getMessage());
        }
        $this->assertAuditContextCleared($audit);
    }

    public function test_native_password_rehash_has_verified_audit_context(): void
    {
        $this->useIsolatedDatabase();
        $password = bin2hex(random_bytes(18));
        $user = $this->account($password);
        $previousHash = $user->Password;
        $hasher = Hash::driver('bcrypt');
        $hasher->setRounds((int) password_get_info($previousHash)['options']['cost'] + 1);

        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])->assertRedirect(route('dashboard'));
        $stored = $user->fresh();
        $this->assertNotSame($previousHash, $stored->Password);
        $this->assertTrue(Hash::check($password, $stored->Password));
        $this->assertSame($stored->User, $stored->UpdateUser);
        $this->assertNull($stored->UpdatePc);
        $this->assertAuditContextCleared(app(AuditService::class));
    }

    private function account(string $password, bool $active = true, UserRole $role = UserRole::Staff): User
    {
        return app(AuditService::class)->runWithContext(new AuditContext('bf03-test'),
            fn () => User::factory()->create(['Password' => $password, 'IsActive' => $active, 'Role' => $role]));
    }

    private function assertAuditContextCleared(AuditService $audit): void
    {
        try {
            $audit->requireContext();
            $this->fail('Audit context remained bound.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('verified audit actor', $exception->getMessage());
        }
    }

    private function usesCvBaseline(): bool
    {
        return getenv('NORA_BF08_SQL_TEST') === '1';
    }

    private function isolatedDatabaseName(): string
    {
        return $this->usesCvBaseline() ? CvTestDatabase::NAME : self::DATABASE;
    }

    private function useIsolatedDatabase(): void
    {
        if (! $this->usesCvBaseline() && getenv('NORA_BF03_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF03_Test.');
        }

        if ($this->usesCvBaseline()) {
            CvTestDatabase::configure();
        } else {
            config([
                'database.default' => 'sqlsrv',
                'database.connections.sqlsrv.database' => $this->isolatedDatabaseName(),
                'database.connections.sqlsrv.url' => null,
            ]);
            DB::purge('sqlsrv');
        }

        foreach ([DB::connection(), DB::table('dbo.migrations')->getConnection(), Schema::getConnection(), (new User)->getConnection()] as $connection) {
            $result = $connection->selectOne(<<<'SQL'
                SELECT DB_NAME() AS [db], CAST(SERVERPROPERTY('InstanceName') AS varchar(50)) AS [instance],
                    CAST(SERVERPROPERTY('ProductMajorVersion') AS int) AS [major],
                    encrypt_option AS [tls], local_tcp_port AS [port]
                FROM sys.dm_exec_connections WHERE session_id = @@SPID
                SQL, [], false);
            $this->assertSame($this->isolatedDatabaseName(), $result->db);
            $this->assertSame('SQL2022', $result->instance);
            $this->assertSame(16, (int) $result->major);
            $this->assertSame(14333, (int) $result->port);
            $this->assertSame('TRUE', trim($result->tls));
            $this->assertSame('no', $connection->getConfig('trust_server_certificate'));
        }
        $this->assertSame($this->usesCvBaseline() ? 22 : 20, DB::table('dbo.migrations')->count());

        DB::beginTransaction();
        $this->transactionStarted = true;
    }
}
