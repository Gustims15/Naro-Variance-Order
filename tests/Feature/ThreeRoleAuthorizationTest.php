<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Http\Middleware\BindUserAuditContext;
use App\Http\Middleware\RequireActiveUser;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;
use Tests\Support\CvTestDatabase;

class ThreeRoleAuthorizationTest extends TestCase
{
    private const string DATABASE = 'Nora_ppc_BF04_Test';

    private bool $transactionStarted = false;

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_permission_matrix_denies_unlisted_permissions_and_inactive_users(): void
    {
        $operational = [
            Permission::ViewDashboard, Permission::ImportOrders, Permission::ViewImportHistory, Permission::ReviseSnapshot,
            Permission::SelectExportFilters, Permission::ExportAll, Permission::ExportSelected, Permission::ExportBulk,
            Permission::ExportByCv, Permission::ViewMasterCv,
        ];
        $administrative = [Permission::RestoreSnapshot, Permission::ManageCustomers, Permission::ManageMasterCv, Permission::ImportCv, Permission::ManageUsers];

        foreach (UserRole::cases() as $role) {
            $actor = $this->model($role, 1);
            foreach (Permission::cases() as $permission) {
                $expected = match ($role) {
                    UserRole::SuperAdmin => true,
                    UserRole::Admin => in_array($permission, [...$operational, ...$administrative], true),
                    UserRole::Staff => in_array($permission, $operational, true),
                };
                $this->assertSame($expected, Gate::forUser($actor)->allows($permission->value), "{$role->value} {$permission->value}");
            }
            $this->assertFalse(Gate::forUser($actor)->allows('unknown-permission'));
            $actor->IsActive = false;
            $this->assertFalse(Gate::forUser($actor)->allows(Permission::ViewDashboard->value));
        }
        $this->assertFalse(Gate::allows(Permission::ViewDashboard->value));
    }

    public function test_user_policy_checks_actor_target_and_requested_role(): void
    {
        $staff = $this->model(UserRole::Staff, 1);
        $admin = $this->model(UserRole::Admin, 2);
        $super = $this->model(UserRole::SuperAdmin, 3);
        $otherAdmin = $this->model(UserRole::Admin, 4);

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', User::class));
        foreach (['view', 'update', 'deactivate'] as $ability) {
            $this->assertTrue(Gate::forUser($admin)->allows($ability, $staff));
            $this->assertFalse(Gate::forUser($admin)->allows($ability, $otherAdmin));
            $this->assertFalse(Gate::forUser($admin)->allows($ability, $super));
            $this->assertFalse(Gate::forUser($staff)->allows($ability, $staff));
            $this->assertTrue(Gate::forUser($super)->allows($ability, $otherAdmin));
        }

        foreach (UserRole::cases() as $role) {
            $this->assertSame($role === UserRole::Staff, Gate::forUser($admin)->allows('create', [User::class, $role]));
            $this->assertFalse(Gate::forUser($admin)->allows('changeRole', [$staff, $role]));
            $this->assertFalse(Gate::forUser($staff)->allows('create', [User::class, $role]));
            $this->assertTrue(Gate::forUser($super)->allows('create', [User::class, $role]));
            $this->assertTrue(Gate::forUser($super)->allows('changeRole', [$staff, $role]));
        }

        foreach ([$staff, $admin, $super] as $actor) {
            $this->assertTrue(Gate::forUser($actor)->allows('viewProfile', $actor));
            $this->assertTrue(Gate::forUser($actor)->allows('changeOwnPassword', $actor));
            $this->assertFalse(Gate::forUser($actor)->allows('viewProfile', $otherAdmin));
            $this->assertFalse(Gate::forUser($actor)->allows('changeOwnPassword', $otherAdmin));
        }
    }

    public function test_role_enum_is_case_sensitive_and_display_label_is_distinct(): void
    {
        foreach (UserRole::cases() as $role) {
            $this->assertFalse(Validator::make(['role' => $role->value], ['role' => Rule::enum(UserRole::class)])->fails());
        }

        foreach (['superadmin', 'Super Admin', 'Admin ', 'Owner'] as $role) {
            $this->assertTrue(Validator::make(['role' => $role], ['role' => Rule::enum(UserRole::class)])->fails());
        }

        $this->assertSame('Super Admin', UserRole::SuperAdmin->label());
        $account = $this->model(UserRole::Staff, 1);
        $account->fill(['Role' => UserRole::SuperAdmin]);
        $this->assertSame(UserRole::Staff, $account->Role);
        $this->assertSame('Staff', $account->toArray()['Role']);
    }

    public function test_sql_server_persists_exact_roles_and_preserves_activity_log_nullability(): void
    {
        $this->useIsolatedDatabase();
        $audit = app(AuditService::class);
        $context = new AuditContext('bf04-fixture');
        foreach (UserRole::cases() as $role) {
            $user = $this->account($role, bin2hex(random_bytes(18)));
            $log = $audit->runWithContext($context, fn () => ActivityLog::factory()->for($user, 'actor')->create(['Role' => $role]));

            $this->assertSame($role, $user->fresh()->Role);
            $this->assertSame($role, $log->fresh()->Role);
            $this->assertSame($role->value, DB::table('dbo.Users')->where('Id', $user->Id)->value('Role'));
            $this->assertSame($role->value, DB::table('dbo.ActivityLogs')->where('Id', $log->Id)->value('Role'));

            foreach (['superadmin', 'Super Admin', 'SuperAdmin ', 'admin', 'Staff ', 'Owner'] as $invalid) {
                $this->assertConstraintRejects('dbo.Users', $user->Id, $invalid, 'CK_Users_Role');
                $this->assertConstraintRejects('dbo.ActivityLogs', $log->Id, $invalid, 'CK_ActivityLogs_Role');
            }
        }

        $log = $audit->runWithContext($context, fn () => ActivityLog::factory()->create(['Role' => null]));
        $this->assertNull($log->fresh()->Role);
        $checks = DB::select("SELECT is_disabled, is_not_trusted FROM sys.check_constraints WHERE name IN ('CK_Users_Role','CK_ActivityLogs_Role')");
        $this->assertCount(2, $checks);
        foreach ($checks as $check) {
            $this->assertSame(0, (int) $check->is_disabled);
            $this->assertSame(0, (int) $check->is_not_trusted);
        }
    }

    public function test_three_role_login_sidebar_and_protected_urls(): void
    {
        $this->useIsolatedDatabase();
        $this->withoutVite();
        $this->get('/kelola-pengguna?preview=admin')->assertRedirect(route('login'));

        foreach (UserRole::cases() as $role) {
            $password = bin2hex(random_bytes(18));
            $user = $this->account($role, $password);
            $this->post(route('login.store'), [
                'nik' => $user->Nik,
                'password' => $password,
                'Role' => 'SuperAdmin',
            ])->assertRedirect(route($role === UserRole::SuperAdmin ? 'users.index' : 'dashboard'));

            $dashboard = $this->get('/dashboard?preview=admin')->assertOk()->assertSee($user->FullName)
                ->assertSee($role->label())
                ->assertSee('id="profileToggle"', false)
                ->assertSee('id="profileMenu"', false)
                ->assertSee(route('profile.password'));
            $dashboard->assertSee(route('imports.index'))->assertSee(route('master-cv.index'));
            $this->get(route('imports.index'))->assertOk();
            $cv = $this->get('/master-cv?preview=admin')->assertOk();

            if ($role === UserRole::Staff) {
                $dashboard->assertDontSee(route('users.index'))->assertDontSee(route('customers.index'));
                $cv->assertDontSee('manualCvModal', false);
                $this->get('/kelola-pengguna?preview=admin')->assertForbidden();
                $this->get('/customers?preview=superadmin')->assertForbidden();
            } else {
                $dashboard->assertSee(route('users.index'))->assertSee(route('customers.index'));
                $cv->assertSee('belum diaktifkan')->assertDontSee('manualCvModal', false);
                $accounts = $this->get(route('users.index'))->assertOk()->assertSee('value="Staff"', false);
                $this->get(route('customers.index'))->assertOk();

                if ($role === UserRole::SuperAdmin) {
                    $accounts->assertSee('value="Admin"', false)->assertSee('value="SuperAdmin"', false);
                } else {
                    $accounts->assertDontSee('value="Admin"', false)->assertDontSee('value="SuperAdmin"', false);
                }
            }
            $this->delete(route('users.update', $user))->assertMethodNotAllowed();
            $this->post(route('logout'))->assertRedirect(route('login'));
        }
    }

    public function test_active_session_uses_updated_database_role_and_audits_real_actor(): void
    {
        $this->useIsolatedDatabase();
        $this->withoutVite();
        $password = bin2hex(random_bytes(18));
        $user = $this->account(UserRole::SuperAdmin, $password);
        $audit = app(AuditService::class);
        Route::middleware(['web', 'auth:web', RequireActiveUser::class, BindUserAuditContext::class])
            ->get('/bf04-test/audit', fn () => ['actor' => $audit->requireContext()->verifiedActor, 'device' => $audit->requireContext()->verifiedDevice]);

        $this->post(route('login.store'), ['nik' => $user->Nik, 'password' => $password])->assertRedirect(route('dashboard'));
        $this->get(route('users.index'))->assertOk();
        $this->get('/bf04-test/audit?username=forged&role=Staff')->assertExactJson(['actor' => $user->User, 'device' => null]);

        $audit->runWithContext(new AuditContext('bf04-fixture'), fn () => $user->forceFill(['Role' => UserRole::Staff])->save());
        app('auth')->forgetGuards();
        $this->get('/kelola-pengguna?preview=admin')->assertForbidden();
        $this->get('/dashboard?preview=admin')
            ->assertOk()
            ->assertSee('Staff')
            ->assertSee('id="profileToggle"', false);

        $this->expectException(LogicException::class);
        $audit->requireContext();
    }

    private function model(UserRole $role, int $id): User
    {
        $user = (new User)->forceFill(['Id' => $id, 'Role' => $role, 'IsActive' => true]);
        $user->exists = true;

        return $user;
    }

    private function account(UserRole $role, string $password): User
    {
        return app(AuditService::class)->runWithContext(new AuditContext('bf04-fixture'),
            fn () => User::factory()->create(['Role' => $role, 'Password' => $password]));
    }

    private function assertConstraintRejects(string $table, int $id, string $invalid, string $constraint): void
    {
        try {
            DB::table($table)->where('Id', $id)->update(['Role' => $invalid]);
            $this->fail("Database accepted invalid role {$invalid}.");
        } catch (QueryException $exception) {
            $this->assertSame(547, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString($constraint, $exception->getMessage());
        }
    }

    private function useIsolatedDatabase(): void
    {
        if (getenv('NORA_BF08_SQL_TEST') === '1') {
            $connection = CvTestDatabase::configure();
            $this->assertSame(22, DB::table('dbo.migrations')->count());
            $connection->beginTransaction();
            $this->transactionStarted = true;

            return;
        }

        if (getenv('NORA_BF04_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF04_Test.');
        }
        config([
            'database.default' => 'sqlsrv',
            'database.connections.sqlsrv.database' => self::DATABASE,
            'database.connections.sqlsrv.url' => null,
        ]);
        DB::purge('sqlsrv');

        foreach ([DB::connection(), DB::table('dbo.migrations')->getConnection(), Schema::getConnection(),
            (new User)->getConnection(), (new ActivityLog)->getConnection()] as $connection) {
            $result = $connection->selectOne(<<<'SQL'
                SELECT DB_NAME() AS [db], CAST(SERVERPROPERTY('InstanceName') AS varchar(50)) AS [instance],
                    CAST(SERVERPROPERTY('ProductMajorVersion') AS int) AS [major],
                    encrypt_option AS [tls], local_tcp_port AS [port]
                FROM sys.dm_exec_connections WHERE session_id = @@SPID
                SQL, [], false);
            $this->assertSame(self::DATABASE, $result->db);
            $this->assertSame('SQL2022', $result->instance);
            $this->assertSame(16, (int) $result->major);
            $this->assertSame(14333, (int) $result->port);
            $this->assertSame('TRUE', trim($result->tls));
            $this->assertSame('no', $connection->getConfig('trust_server_certificate'));
        }
        $this->assertSame(20, DB::table('dbo.migrations')->count());

        DB::beginTransaction();
        $this->transactionStarted = true;
    }
}
