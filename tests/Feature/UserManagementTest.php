<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\Support\CvTestDatabase;

class UserManagementTest extends TestCase
{
    private const string DATABASE = 'Nora_ppc_BF05_Test';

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

    public function test_provisioning_refuses_to_run_without_interactive_input(): void
    {
        $this->artisan('nora:create-super-admin', ['--no-interaction' => true])
            ->expectsOutputToContain('terminal interaktif')->assertFailed();
    }

    public function test_bootstrap_uses_verified_sql_operator_and_only_runs_on_empty_users(): void
    {
        $this->useIsolatedDatabase();
        $password = $this->secret();
        $this->artisan('nora:create-super-admin')
            ->expectsQuestion('Ketik nama database tujuan untuk konfirmasi', 'Nora_ppc')
            ->expectsOutputToContain('tidak cocok')->assertFailed();
        $this->assertSame(0, User::query()->count());

        $this->runProvisioningCommand('bootstrap-test', $password)->assertSuccessful();
        $user = User::query()->sole();
        $this->assertSame(UserRole::SuperAdmin, $user->Role);
        $this->assertTrue($user->IsActive);
        $this->assertSame('0004440', $user->Nik);
        $this->assertTrue(Hash::check($password, $user->Password));
        $this->assertSame('bcrypt', password_get_info($user->Password)['algoName']);
        $this->assertSame(DB::scalar('SELECT ORIGINAL_LOGIN()'), $user->RegisterUser);
        $this->assertNull($user->RegisterPc);
        $this->assertNull($user->UpdateDate);

        $this->runProvisioningCommand('second-bootstrap-test', $this->secret())
            ->expectsOutputToContain('tabel pengguna kosong')->assertFailed();
        $this->assertSame(1, User::query()->count());
    }

    public function test_super_admin_can_create_edit_and_filter_real_users_without_leaking_password_or_audit_input(): void
    {
        $this->useIsolatedDatabase();
        $super = $this->account(UserRole::SuperAdmin);
        $this->signIn($super);
        $input = $this->identity('bf05-target', '0009875', 'Pengguna Percobaan') + $this->passwordInput();
        $this->post(route('users.store'), $input + ['RegisterUser' => 'forged', 'RegisterPc' => 'forged', 'Id' => 12345])
            ->assertRedirect(route('users.index'))->assertSessionHas('status');
        $target = User::query()->where('User', 'bf05-target')->sole();
        $this->assertSame('0009875', $target->Nik);
        $this->assertSame($super->User, $target->RegisterUser);
        $this->assertNull($target->RegisterPc);
        $this->assertNotSame(12345, $target->Id);
        $this->assertTrue(Hash::check($input['password'], $target->Password));
        $this->assertArrayNotHasKey('Password', $target->toArray());

        $this->post(route('users.store'), array_replace($input, ['nik' => '0009876']))
            ->assertSessionHasErrorsIn('createUser', 'username');
        $this->post(route('users.store'), array_replace($input, ['username' => 'bf05-another']))
            ->assertSessionHasErrorsIn('createUser', 'nik');
        $this->assertNull(session()->getOldInput('password'));

        $registration = $target->getRawOriginal('RegisterDate');
        $updated = $this->identity('bf05-target-edited', '0009875', 'Nama Baru', UserRole::Admin);
        $this->put(route('users.update', $target), $updated + ['RegisterDate' => '2022-01-01', 'UpdateUser' => 'forged'])
            ->assertRedirect(route('users.edit', $target));
        $target->refresh();
        $this->assertSame(UserRole::Admin, $target->Role);
        $this->assertSame($registration, $target->getRawOriginal('RegisterDate'));
        $this->assertSame($super->User, $target->UpdateUser);
        $this->assertSame($super->User, $target->RegisterUser);
        $this->assertTrue(Hash::check($input['password'], $target->Password));

        foreach (['bf05-target-edited', 'Nama Baru', '0009875'] as $search) {
            $this->get(route('users.index', ['search' => $search, 'role' => 'Admin', 'status' => 'active']))
                ->assertOk()->assertSee('bf05-target-edited')->assertDontSee($target->Password, false);
        }
        $this->get(route('users.index', ['search' => '0009875', 'status' => 'inactive']))->assertOk()->assertDontSee('bf05-target-edited');
        $this->get(route('users.index', ['search' => '%']))->assertOk()->assertSee('Tidak ada pengguna yang cocok.');
    }

    public function test_staff_is_forbidden_and_admin_cannot_manage_privileged_targets(): void
    {
        $this->useIsolatedDatabase();
        $super = $this->account(UserRole::SuperAdmin);
        $admin = $this->account(UserRole::Admin);
        $staff = $this->account(UserRole::Staff);
        $this->signIn($staff);
        $this->get(route('users.index'))->assertForbidden();
        $this->post(route('users.store'), $this->identity() + $this->passwordInput())->assertForbidden();

        $this->post(route('logout'));
        $this->signIn($admin);
        $this->get(route('users.index'))->assertOk()->assertSee($staff->User)->assertDontSee($super->User)->assertDontSee($admin->User);
        $this->get(route('users.edit', $super))->assertForbidden();
        $this->put(route('users.update', $admin), $this->identity())->assertForbidden();
        $this->patch(route('users.status', $super), ['is_active' => '0'])->assertForbidden();
        $this->put(route('users.password', $admin), $this->passwordInput())->assertForbidden();
        $this->post(route('users.store'), $this->identity(role: UserRole::SuperAdmin) + $this->passwordInput())->assertForbidden();
        $this->put(route('users.update', $staff), $this->identity(role: UserRole::Admin))->assertForbidden();

        $this->post(route('users.store'), $this->identity('bf05-admin-added') + $this->passwordInput())->assertRedirect(route('users.index'));
        $this->put(route('users.update', $staff), $this->identity('bf05-staff-edited', $staff->Nik))->assertRedirect(route('users.edit', $staff));
        $this->assertSame(UserRole::Staff, $staff->fresh()->Role);
    }

    public function test_pagination_and_filters_keep_admins_inside_staff_scope(): void
    {
        $this->useIsolatedDatabase();
        $admin = $this->account(UserRole::Admin);
        $this->signIn($admin);
        app(AuditService::class)->runWithContext(new AuditContext('bf05-test'), fn () => User::factory()->count(16)->create([
            'FullName' => 'Daftar Uji',
        ]));
        $this->get(route('users.index', ['search' => 'Daftar Uji', 'role' => 'Staff', 'status' => 'active']))
            ->assertOk()->assertSee('1–15 dari 16 pengguna')->assertSee('Berikutnya')->assertDontSee($admin->User);
        $this->get(route('users.index', ['search' => 'Daftar Uji', 'role' => 'Staff', 'status' => 'active', 'page' => 2]))
            ->assertOk()->assertSee('16–16 dari 16 pengguna');
        $this->get(route('users.index', ['role' => 'Admin']))->assertOk()->assertDontSee($admin->User);
    }

    public function test_last_super_admin_cannot_be_deactivated_or_demoted_and_other_accounts_can_be_activated(): void
    {
        $this->useIsolatedDatabase();
        $super = $this->account(UserRole::SuperAdmin);
        $staff = $this->account(UserRole::Staff);
        $this->signIn($super);
        $this->patch(route('users.status', $super), ['is_active' => '0'])->assertSessionHasErrors('is_active');
        $this->put(route('users.update', $super), $this->identity($super->User, $super->Nik, role: UserRole::Admin))
            ->assertSessionHasErrors(['role' => 'Minimal satu akun Super Admin harus tetap aktif.']);
        $this->assertTrue($super->fresh()->IsActive);
        $this->assertSame(UserRole::SuperAdmin, $super->fresh()->Role);
        $this->patch(route('users.status', $staff), ['is_active' => '0'])->assertRedirect();
        $this->assertFalse($staff->fresh()->IsActive);
        $this->patch(route('users.status', $staff), ['is_active' => '1'])->assertRedirect();
        $this->assertTrue($staff->fresh()->IsActive);
        $this->delete(route('users.update', $staff))->assertMethodNotAllowed();
    }

    public function test_password_reset_rejects_old_session_and_password_after_reset(): void
    {
        $this->useIsolatedDatabase();
        $admin = $this->account(UserRole::Admin);
        $staff = $this->account(UserRole::Staff);
        $this->signIn($staff);
        $this->assertIsString(session()->get('password_hash_web'));
        $oldSession = session()->all();
        $this->post(route('logout'));
        $this->signIn($admin);

        $new = $this->passwordInput();
        $this->put(route('users.password', $staff), $new)->assertRedirect(route('users.edit', $staff));
        $this->assertTrue(Hash::check($new['password'], $staff->fresh()->Password));
        $this->assertSame($admin->User, $staff->fresh()->UpdateUser);
        $this->post(route('logout'));
        app('auth')->forgetGuards();
        $this->withSession($oldSession)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->post(route('login.store'), ['nik' => $staff->Nik, 'password' => $this->oldPassword()])
            ->assertSessionHasErrors('nik');
        $this->post(route('login.store'), ['nik' => $staff->Nik, 'password' => $new['password']])
            ->assertRedirect(route('dashboard'));
    }

    public function test_self_password_requires_current_password_confirmation_and_bcrypt_byte_limit(): void
    {
        $this->useIsolatedDatabase();
        $staff = $this->account(UserRole::Staff);
        $this->signIn($staff);
        $this->get(route('profile.password'))->assertOk();
        $this->put(route('profile.password.update'), ['current_password' => 'wrong'] + $this->passwordInput())
            ->assertSessionHasErrors('current_password');
        $this->assertNull(session()->getOldInput('current_password'));
        $this->put(route('profile.password.update'), ['current_password' => $this->oldPassword(), 'password' => $this->secret()])
            ->assertSessionHasErrors('password');
        $oversize = str_repeat('é', 37);
        $this->put(route('profile.password.update'), [
            'current_password' => $this->oldPassword(), 'password' => $oversize, 'password_confirmation' => $oversize,
        ])->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check($this->oldPassword(), $staff->fresh()->Password));

        $before = session()->getId();
        $new = $this->passwordInput();
        $this->put(route('profile.password.update'), ['current_password' => $this->oldPassword()] + $new)
            ->assertRedirect(route('profile.password'))->assertDontSee($new['password'], false);
        $this->assertNotSame($before, session()->getId());
        $this->assertTrue(Hash::check($new['password'], $staff->fresh()->Password));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_user_writes_require_csrf_in_the_runtime_middleware(): void
    {
        $this->app->instance('env', 'local');
        $this->post(route('users.store'), $this->identity() + $this->passwordInput())->assertStatus(419);
        $this->put(route('profile.password.update'), ['_token' => 'invalid'])->assertStatus(419);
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
        if (! $this->usesCvBaseline() && getenv('NORA_BF05_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF05_Test.');
        }
        if ($this->usesCvBaseline()) {
            CvTestDatabase::configure();
        } else {
            config(['database.default' => 'sqlsrv', 'database.connections.sqlsrv.database' => $this->isolatedDatabaseName(),
                'database.connections.sqlsrv.url' => null]);
            DB::purge('sqlsrv');
        }
        foreach ([DB::connection(), DB::table('dbo.migrations')->getConnection(), Schema::getConnection(), (new User)->getConnection()] as $connection) {
            $target = $connection->selectOne(<<<'SQL'
                SELECT DB_NAME() AS [db], CAST(SERVERPROPERTY('InstanceName') AS varchar(50)) AS [instance],
                    CAST(SERVERPROPERTY('ProductMajorVersion') AS int) AS [major],
                    encrypt_option AS [tls], local_tcp_port AS [port]
                FROM sys.dm_exec_connections WHERE session_id = @@SPID
                SQL, [], false);
            $this->assertSame($this->isolatedDatabaseName(), $target->db);
            $this->assertSame('SQL2022', $target->instance);
            $this->assertSame(16, (int) $target->major);
            $this->assertSame(14333, (int) $target->port);
            $this->assertSame('TRUE', trim($target->tls));
            $this->assertSame('no', $connection->getConfig('trust_server_certificate'));
        }
        $this->assertSame($this->usesCvBaseline() ? 22 : 20, DB::table('dbo.migrations')->count());
        DB::beginTransaction();
        $this->transactionStarted = true;
    }

    private function account(UserRole $role): User
    {
        return app(AuditService::class)->runWithContext(new AuditContext('bf05-test'),
            fn (): User => User::factory()->create(['Role' => $role, 'Password' => $this->oldPassword()]));
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();
        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $this->oldPassword()])
            ->assertRedirect(route('dashboard'));
    }

    private function runProvisioningCommand(string $username, string $password): PendingCommand
    {
        return $this->artisan('nora:create-super-admin')
            ->expectsQuestion('Ketik nama database tujuan untuk konfirmasi', $this->isolatedDatabaseName())
            ->expectsQuestion('Username', $username)
            ->expectsQuestion('NIK', '0004440')
            ->expectsQuestion('Full Name', 'Operator Fixture')
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm Password', $password)
            ->doesntExpectOutputToContain($password);
    }

    /** @return array{username: string, nik: string, full_name: string, role: string, is_active: string} */
    private function identity(string $username = 'bf05-test-input', string $nik = '0004422', string $name = 'User Fixture', UserRole $role = UserRole::Staff): array
    {
        return ['username' => $username, 'nik' => $nik, 'full_name' => $name, 'role' => $role->value, 'is_active' => '1'];
    }

    private ?string $fixturePassword = null;

    private function oldPassword(): string
    {
        return $this->fixturePassword ??= $this->secret();
    }

    private function secret(): string
    {
        return ' '.bin2hex(random_bytes(16)).' ';
    }

    /** @return array{password: string, password_confirmation: string} */
    private function passwordInput(): array
    {
        $secret = $this->secret();

        return ['password' => $secret, 'password_confirmation' => $secret];
    }
}
