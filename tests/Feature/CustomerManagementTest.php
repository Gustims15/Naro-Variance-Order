<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\ImportBatch;
use App\Models\Snapshot;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Customers\CustomerManagement;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\CvTestDatabase;

class CustomerManagementTest extends TestCase
{
    private const string DATABASE = 'Nora_ppc_BF06_Test';

    private bool $transactionStarted = false;

    private ?string $fixturePassword = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->useIsolatedDatabase();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionStarted) {
                DB::connection('sqlsrv')->rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    // =====================================================
    // CUSTOMER CREATION
    // =====================================================

    public function test_super_admin_can_create_active_and_inactive_customers(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->signIn($super);

        $this->post(route('customers.store'), [
            'name' => 'BF06 Active Customer',
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $active = Customer::query()
            ->where('CustomerName', 'BF06 Active Customer')
            ->sole();

        $this->assertTrue($active->IsActive);
        $this->assertNotNull($active->RegisterDate);
        $this->assertSame($super->User, $active->RegisterUser);
        $this->assertNull($active->RegisterPc);
        $this->assertNull($active->UpdateDate);
        $this->assertNull($active->UpdateUser);
        $this->assertNull($active->UpdatePc);

        $this->post(route('customers.store'), [
            'name' => 'BF06 Inactive Customer',
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $inactive = Customer::query()
            ->where('CustomerName', 'BF06 Inactive Customer')
            ->sole();

        $this->assertFalse($inactive->IsActive);
        $this->assertSame($super->User, $inactive->RegisterUser);

        $this->assertSame(2, Customer::query()->count());
    }

    // =====================================================
    // CUSTOMER UPDATE AND AUDIT
    // =====================================================

    public function test_customer_update_preserves_registration_audit(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Original Customer');

        $this->signIn($super);

        $originalId = $customer->Id;
        $originalRegisterDate = $customer->getRawOriginal('RegisterDate');
        $originalRegisterUser = $customer->RegisterUser;
        $originalRegisterPc = $customer->RegisterPc;

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 Updated Customer',
            'status' => 'inactive',
            'RegisterDate' => '2020-01-01',
            'RegisterUser' => 'forged-user',
            'RegisterPc' => 'forged-pc',
            'UpdateUser' => 'forged-user',
            'UpdatePc' => 'forged-pc',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $customer->refresh();

        $this->assertSame($originalId, $customer->Id);
        $this->assertSame(
            'BF06 Updated Customer',
            $customer->CustomerName
        );

        $this->assertFalse($customer->IsActive);

        $this->assertSame(
            $originalRegisterDate,
            $customer->getRawOriginal('RegisterDate')
        );

        $this->assertSame(
            $originalRegisterUser,
            $customer->RegisterUser
        );

        $this->assertSame(
            $originalRegisterPc,
            $customer->RegisterPc
        );

        $this->assertNotNull($customer->UpdateDate);
        $this->assertSame($super->User, $customer->UpdateUser);
        $this->assertNull($customer->UpdatePc);

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // CUSTOMER STATUS
    // =====================================================

    public function test_customer_can_be_deactivated_and_reactivated(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Status Customer');

        $this->signIn($super);

        $this->assertTrue($customer->IsActive);

        $registration = $customer->getRawOriginal('RegisterDate');

        $this->patch(route('customers.status', $customer), [
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $customer->refresh();

        $this->assertFalse($customer->IsActive);
        $this->assertNotNull($customer->UpdateDate);
        $this->assertSame($super->User, $customer->UpdateUser);

        $this->patch(route('customers.status', $customer), [
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $customer->refresh();

        $this->assertTrue($customer->IsActive);
        $this->assertSame($super->User, $customer->UpdateUser);

        $this->assertSame(
            $registration,
            $customer->getRawOriginal('RegisterDate')
        );

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // NO HARD DELETE
    // =====================================================

    public function test_customer_has_no_hard_delete_endpoint(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Protected Customer');

        $this->signIn($super);

        $this->delete(route('customers.update', $customer))
            ->assertMethodNotAllowed();

        $this->assertTrue(
            Customer::query()->whereKey($customer->Id)->exists()
        );

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // SEARCH AND STATUS FILTER
    // =====================================================

    public function test_customer_search_and_status_filters(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->customer('BF06 Alpha Active');
        $this->customer('BF06 Alpha Inactive', false);
        $this->customer('BF06 Beta Active');

        $this->signIn($super);

        $this->get(route('customers.index', [
            'search' => 'Alpha',
        ]))
            ->assertOk()
            ->assertSee('BF06 Alpha Active')
            ->assertSee('BF06 Alpha Inactive')
            ->assertDontSee('BF06 Beta Active');

        $this->get(route('customers.index', [
            'search' => 'Alpha',
            'status' => 'active',
        ]))
            ->assertOk()
            ->assertSee('BF06 Alpha Active')
            ->assertDontSee('BF06 Alpha Inactive')
            ->assertDontSee('BF06 Beta Active');

        $this->get(route('customers.index', [
            'status' => 'inactive',
        ]))
            ->assertOk()
            ->assertSee('BF06 Alpha Inactive')
            ->assertDontSee('BF06 Alpha Active')
            ->assertDontSee('BF06 Beta Active');

        $this->get(route('customers.index', [
            'search' => 'Nonexistent Customer',
        ]))
            ->assertOk()
            ->assertSee('Tidak ada Customer yang cocok.');
    }

    // =====================================================
    // LITERAL SQL LIKE SEARCH
    // =====================================================

    public function test_customer_search_treats_sql_like_wildcards_as_literal_characters(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->customer('BF06 100% Customer');
        $this->customer('BF06 Under_score');
        $this->customer('BF06 [Bracket]');
        $this->customer('BF06 Ordinary Customer');

        $this->signIn($super);

        $this->get(route('customers.index', [
            'search' => '%',
        ]))
            ->assertOk()
            ->assertSee('BF06 100% Customer')
            ->assertDontSee('BF06 Ordinary Customer');

        $this->get(route('customers.index', [
            'search' => '_',
        ]))
            ->assertOk()
            ->assertSee('BF06 Under_score')
            ->assertDontSee('BF06 Ordinary Customer');

        $this->get(route('customers.index', [
            'search' => '[',
        ]))
            ->assertOk()
            ->assertSee('BF06 [Bracket]')
            ->assertDontSee('BF06 Ordinary Customer');
    }

    // =====================================================
    // SERVER-SIDE PAGINATION
    // =====================================================

    public function test_customer_pagination_is_limited_to_fifteen_records(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        for ($number = 1; $number <= 16; $number++) {
            $this->customer(sprintf(
                'BF06 Pagination %02d',
                $number
            ));
        }

        $this->signIn($super);

        $this->get(route('customers.index', [
            'search' => 'BF06 Pagination',
            'status' => 'active',
        ]))
            ->assertOk()
            ->assertSee('BF06 Pagination 01')
            ->assertSee('BF06 Pagination 15')
            ->assertDontSee('BF06 Pagination 16')
            ->assertSee('1–15')
            ->assertSee('dari 16 Customer');

        $this->get(route('customers.index', [
            'search' => 'BF06 Pagination',
            'status' => 'active',
            'page' => 2,
        ]))
            ->assertOk()
            ->assertSee('BF06 Pagination 16')
            ->assertDontSee('BF06 Pagination 01')
            ->assertSee('16–16')
            ->assertSee('dari 16 Customer');
    }

    // =====================================================
    // AUTHORIZATION: ADMIN
    // =====================================================

    public function test_admin_can_manage_customers(): void
    {
        $admin = $this->account(UserRole::Admin);

        $this->signIn($admin);

        $this->get(route('customers.index'))
            ->assertOk();

        $this->post(route('customers.store'), [
            'name' => 'BF06 Admin Customer',
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHas('status');

        $customer = Customer::query()
            ->where('CustomerName', 'BF06 Admin Customer')
            ->sole();

        $this->assertSame($admin->User, $customer->RegisterUser);
        $this->assertTrue($customer->IsActive);

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 Admin Updated Customer',
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'));

        $customer->refresh();

        $this->assertSame(
            'BF06 Admin Updated Customer',
            $customer->CustomerName
        );

        $this->assertSame($admin->User, $customer->UpdateUser);

        $this->patch(route('customers.status', $customer), [
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'));

        $this->assertFalse($customer->fresh()->IsActive);
    }

    // =====================================================
    // AUTHORIZATION: STAFF
    // =====================================================

    public function test_staff_cannot_manage_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer('BF06 Protected Customer');

        $this->signIn($staff);

        $this->get(route('customers.index'))
            ->assertForbidden();

        $this->post(route('customers.store'), [
            'name' => 'BF06 Unauthorized Customer',
            'status' => 'active',
        ])
            ->assertForbidden();

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 Unauthorized Update',
            'status' => 'inactive',
        ])
            ->assertForbidden();

        $this->patch(route('customers.status', $customer), [
            'status' => 'inactive',
        ])
            ->assertForbidden();

        $customer->refresh();

        $this->assertSame(
            'BF06 Protected Customer',
            $customer->CustomerName
        );

        $this->assertTrue($customer->IsActive);
        $this->assertNull($customer->UpdateDate);
        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // AUTHORIZATION: GUEST
    // =====================================================

    public function test_guest_cannot_access_customer_management(): void
    {
        $customer = $this->customer('BF06 Guest Protected Customer');

        $this->assertGuest('web');

        $this->get(route('customers.index'))
            ->assertRedirect(route('login'));

        $this->post(route('customers.store'), [
            'name' => 'BF06 Guest Customer',
            'status' => 'active',
        ])
            ->assertRedirect(route('login'));

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 Guest Update',
            'status' => 'inactive',
        ])
            ->assertRedirect(route('login'));

        $this->patch(route('customers.status', $customer), [
            'status' => 'inactive',
        ])
            ->assertRedirect(route('login'));

        $customer->refresh();

        $this->assertSame(
            'BF06 Guest Protected Customer',
            $customer->CustomerName
        );

        $this->assertTrue($customer->IsActive);
        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // DUPLICATE CUSTOMER VALIDATION
    // =====================================================

    public function test_duplicate_customer_name_is_rejected(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->customer('BF06 Duplicate Customer');

        $this->signIn($super);

        foreach ([
            'BF06 Duplicate Customer',
            'bf06 duplicate customer',
            '  BF06 Duplicate Customer  ',
        ] as $duplicateName) {
            $this->post(route('customers.store'), [
                'name' => $duplicateName,
                'status' => 'active',
            ])
                ->assertSessionHasErrorsIn(
                    'createCustomer',
                    'name'
                );
        }

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // DUPLICATE CUSTOMER UPDATE VALIDATION
    // =====================================================

    public function test_customer_update_cannot_use_another_customer_name(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $first = $this->customer('BF06 First Customer');
        $second = $this->customer('BF06 Second Customer');

        $this->signIn($super);

        $this->put(route('customers.update', $second), [
            'name' => $first->CustomerName,
            'status' => 'active',
        ])
            ->assertSessionHasErrorsIn(
                'editCustomer',
                'name'
            );

        $this->assertSame(
            'BF06 Second Customer',
            $second->fresh()->CustomerName
        );

        $this->assertSame(2, Customer::query()->count());
    }

    // =====================================================
    // CUSTOMER CAN RETAIN ITS OWN NAME
    // =====================================================

    public function test_customer_can_retain_its_own_name_when_updated(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Same Name Customer');

        $this->signIn($super);

        $this->put(route('customers.update', $customer), [
            'name' => $customer->CustomerName,
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasNoErrors();

        $customer->refresh();

        $this->assertSame(
            'BF06 Same Name Customer',
            $customer->CustomerName
        );

        $this->assertFalse($customer->IsActive);
        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // REQUIRED NAME AND UTF-8 BYTE LIMIT
    // =====================================================

    public function test_customer_name_validation(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->signIn($super);

        foreach ([
            '',
            '   ',
            str_repeat('A', 151),
            str_repeat('é', 76),
            "Invalid\0Customer",
        ] as $invalidName) {
            $this->post(route('customers.store'), [
                'name' => $invalidName,
                'status' => 'active',
            ])
                ->assertSessionHasErrorsIn(
                    'createCustomer',
                    'name'
                );
        }

        $this->assertSame(0, Customer::query()->count());
    }

    // =====================================================
    // VALID CUSTOMER NAME BOUNDARY
    // =====================================================

    public function test_customer_name_accepts_exactly_150_bytes(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->signIn($super);

        $name = str_repeat('A', 150);

        $this->post(route('customers.store'), [
            'name' => $name,
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasNoErrors();

        $customer = Customer::query()->sole();

        $this->assertSame($name, $customer->CustomerName);
        $this->assertSame(150, strlen($customer->CustomerName));
    }

    // =====================================================
    // CUSTOMER STATUS VALIDATION
    // =====================================================

    public function test_invalid_customer_status_is_rejected(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Status Validation');

        $this->signIn($super);

        foreach (['', 'unknown', 'deleted'] as $invalidStatus) {
            $this->post(route('customers.store'), [
                'name' => 'BF06 Invalid Status',
                'status' => $invalidStatus,
            ])
                ->assertSessionHasErrorsIn(
                    'createCustomer',
                    'status'
                );

            $this->put(route('customers.update', $customer), [
                'name' => $customer->CustomerName,
                'status' => $invalidStatus,
            ])
                ->assertSessionHasErrorsIn(
                    'editCustomer',
                    'status'
                );

            $this->patch(route('customers.status', $customer), [
                'status' => $invalidStatus,
            ])
                ->assertSessionHasErrorsIn(
                    'customerStatus',
                    'status'
                );
        }

        $this->assertTrue($customer->fresh()->IsActive);
        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // CSRF PROTECTION
    // =====================================================

    public function test_customer_writes_require_csrf_protection(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 CSRF Customer');

        $this->signIn($super);

        $this->app->instance('env', 'local');

        $this->post(route('customers.store'), [
            'name' => 'BF06 Invalid CSRF',
            'status' => 'active',
        ])
            ->assertStatus(419);

        $this->put(route('customers.update', $customer), [
            '_token' => 'invalid',
            'name' => 'BF06 Invalid Update',
            'status' => 'inactive',
        ])
            ->assertStatus(419);

        $this->patch(route('customers.status', $customer), [
            '_token' => 'invalid',
            'status' => 'inactive',
        ])
            ->assertStatus(419);

        $this->assertTrue($customer->fresh()->IsActive);
        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // IMPORT DATA CUSTOMER INTEGRATION
    // =====================================================

    public function test_import_data_only_displays_active_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer('BF06 Import Active');
        $inactive = $this->customer('BF06 Import Inactive', false);

        $this->signIn($staff);

        $response = $this->get(route('imports.index'));

        $response
            ->assertOk()
            ->assertViewIs('imports.index')
            ->assertSee('BF06 Import Active')
            ->assertDontSee('BF06 Import Inactive');

        $customers = $response->viewData('customers');

        $this->assertCount(1, $customers);

        $this->assertSame(
            $active->Id,
            $customers->first()->Id
        );

        $this->assertFalse(
            $customers->contains('Id', $inactive->Id)
        );
    }

    // =====================================================
    // DASHBOARD CUSTOMER INTEGRATION
    // =====================================================

    public function test_dashboard_excludes_inactive_customers_without_history(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer('BF06 Dashboard Active');
        $inactive = $this->customer(
            'BF06 Dashboard Inactive',
            false
        );

        $this->signIn($staff);

        $response = $this->get(route('dashboard'));

        $response
            ->assertOk()
            ->assertViewIs('dashboard.index')
            ->assertSee('BF06 Dashboard Active')
            ->assertDontSee('BF06 Dashboard Inactive');

        $customers = $response->viewData('customers');

        $this->assertCount(1, $customers);

        $this->assertSame(
            $active->Id,
            $customers->first()->Id
        );

        $this->assertFalse(
            $customers->contains('Id', $inactive->Id)
        );
    }

    // =====================================================
    // CUSTOMER NAME SYNCHRONIZATION
    // =====================================================

    public function test_customer_name_update_is_reflected_in_import_and_dashboard(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Original Name');

        $originalId = $customer->Id;

        $this->signIn($super);

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 New Customer Name',
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'));

        foreach (['imports.index', 'dashboard'] as $route) {
            $response = $this->get(route($route));

            $response
                ->assertOk()
                ->assertSee('BF06 New Customer Name')
                ->assertDontSee('BF06 Original Name');

            $customers = $response->viewData('customers');

            $this->assertCount(1, $customers);

            $this->assertSame(
                $originalId,
                $customers->first()->Id
            );

            $this->assertSame(
                'BF06 New Customer Name',
                $customers->first()->CustomerName
            );
        }
    }

    // =====================================================
    // CUSTOMER STATUS SYNCHRONIZATION
    // =====================================================

    public function test_customer_status_changes_are_reflected_in_import_and_dashboard(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Status Integration');

        $this->signIn($super);

        foreach (['imports.index', 'dashboard'] as $route) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee($customer->CustomerName);
        }

        $this->patch(route('customers.status', $customer), [
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'));

        foreach (['imports.index', 'dashboard'] as $route) {
            $response = $this->get(route($route));

            $response
                ->assertOk()
                ->assertDontSee($customer->CustomerName);

            $this->assertCount(
                0,
                $response->viewData('customers')
            );
        }

        $this->patch(route('customers.status', $customer), [
            'status' => 'active',
        ])
            ->assertRedirect(route('customers.index'));

        foreach (['imports.index', 'dashboard'] as $route) {
            $response = $this->get(route($route));

            $response
                ->assertOk()
                ->assertSee($customer->CustomerName);

            $this->assertCount(
                1,
                $response->viewData('customers')
            );
        }
    }

    // =====================================================
    // EMPTY CUSTOMER INTEGRATION
    // =====================================================

    public function test_import_and_dashboard_handle_empty_customer_database(): void
    {
        $staff = $this->account(UserRole::Staff);

        $this->signIn($staff);

        $this->assertSame(0, Customer::query()->count());

        $import = $this->get(route('imports.index'));

        $import
            ->assertOk()
            ->assertSee('Belum ada Customer aktif');

        $this->assertCount(
            0,
            $import->viewData('customers')
        );

        $dashboard = $this->get(route('dashboard'));

        $dashboard
            ->assertOk()
            ->assertSee('Semua Customer');

        $this->assertCount(
            0,
            $dashboard->viewData('customers')
        );
    }

    // =====================================================
    // HISTORICAL CUSTOMER INTEGRATION
    // =====================================================

    public function test_inactive_customer_with_history_remains_available_on_dashboard(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $historical = $this->customer('BF06 Historical Customer');
        $ordinary = $this->customer('BF06 Ordinary Customer');
        $inactive = $this->customer('BF06 Inactive No History', false);

        $this->createCustomerHistory($historical, $super);

        $this->signIn($super);

        // Customer aktif dengan histori tersedia pada kedua halaman.
        foreach (['imports.index', 'dashboard'] as $route) {
            $response = $this->get(route($route));

            $response
                ->assertOk()
                ->assertSee($historical->CustomerName)
                ->assertSee($ordinary->CustomerName)
                ->assertDontSee($inactive->CustomerName);

            $this->assertCount(
                2,
                $response->viewData('customers')
            );
        }

        // Nonaktifkan Customer yang memiliki histori.
        $this->patch(route('customers.status', $historical), [
            'status' => 'inactive',
        ])
            ->assertRedirect(route('customers.index'));

        $this->assertFalse($historical->fresh()->IsActive);

        // Form Impor hanya boleh menawarkan Customer aktif.
        // Modal Export tetap menyediakan Customer dengan histori.
        $import = $this->get(route('imports.index'));

        $import
            ->assertOk()
            ->assertSee($ordinary->CustomerName)
            ->assertSee($historical->CustomerName.' (Nonaktif)')
            ->assertDontSee($inactive->CustomerName)
            ->assertSee(
                'id="importExportCustomerOptions"',
                false
            );

        // =====================================================
        // IMPORT CUSTOMER AVAILABILITY
        // =====================================================

        $importCustomers = $import->viewData('customers');

        $this->assertCount(1, $importCustomers);

        $this->assertSame(
            $ordinary->Id,
            $importCustomers->first()->Id
        );

        $this->assertFalse(
            $importCustomers->contains('Id', $historical->Id)
        );

        $this->assertFalse(
            $importCustomers->contains('Id', $inactive->Id)
        );

        // =====================================================
        // EXPORT CUSTOMER AVAILABILITY
        // =====================================================

        $exportCustomers = $import->viewData('exportCustomers');

        $this->assertCount(2, $exportCustomers);

        $this->assertTrue(
            $exportCustomers->contains('Id', $ordinary->Id)
        );

        $this->assertTrue(
            $exportCustomers->contains('Id', $historical->Id)
        );

        $this->assertFalse(
            $exportCustomers->contains('Id', $inactive->Id)
        );

        $historicalExportCustomer = $exportCustomers
            ->firstWhere('Id', $historical->Id);

        $this->assertNotNull($historicalExportCustomer);

        $this->assertFalse(
            $historicalExportCustomer->IsActive
        );

        // Dashboard harus mempertahankan Customer dengan histori.
        $dashboard = $this->get(route('dashboard'));

        $dashboard
            ->assertOk()
            ->assertSee('BF06 Historical Customer (Nonaktif)')
            ->assertSee($ordinary->CustomerName)
            ->assertDontSee($inactive->CustomerName);

        $dashboardCustomers = $dashboard->viewData('customers');

        $this->assertCount(2, $dashboardCustomers);

        $this->assertTrue(
            $dashboardCustomers->contains('Id', $historical->Id)
        );

        $this->assertFalse(
            $dashboardCustomers->contains('Id', $inactive->Id)
        );

        // Histori tetap tersedia setelah Customer dinonaktifkan.
        $this->assertSame(
            1,
            Snapshot::query()
                ->where('CustomerId', $historical->Id)
                ->count()
        );

        $this->assertSame(
            1,
            SnapshotVersion::query()
                ->where('CustomerId', $historical->Id)
                ->count()
        );

        $this->assertSame(
            1,
            ImportBatch::query()
                ->where('CustomerId', $historical->Id)
                ->count()
        );
    }

    // =====================================================
    // CUSTOMER WITHOUT SNAPSHOT VERSION
    // =====================================================

    public function test_inactive_customer_with_snapshot_but_without_version_is_excluded(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF06 Incomplete History',
            false
        );

        app(AuditService::class)->runWithContext(
            new AuditContext('bf06-test'),
            fn () => Snapshot::factory()->create([
                'CustomerId' => $customer->Id,
                'SnapshotDate' => '2026-12-01',
            ])
        );

        $this->signIn($staff);

        $this->assertSame(
            1,
            Snapshot::query()
                ->where('CustomerId', $customer->Id)
                ->count()
        );

        $this->assertSame(
            0,
            SnapshotVersion::query()
                ->where('CustomerId', $customer->Id)
                ->count()
        );

        foreach (['imports.index', 'dashboard'] as $route) {
            $response = $this->get(route($route));

            $response
                ->assertOk()
                ->assertDontSee($customer->CustomerName);

            $this->assertCount(
                0,
                $response->viewData('customers')
            );
        }
    }

    // =====================================================
    // HISTORICAL CUSTOMER FIXTURE
    // =====================================================

    private function createCustomerHistory(
        Customer $customer,
        User $actor
    ): SnapshotVersion {
        return app(AuditService::class)->runWithContext(
            new AuditContext('bf06-test'),
            function () use ($customer, $actor): SnapshotVersion {

                $snapshot = Snapshot::factory()->create([
                    'CustomerId' => $customer->Id,
                    'SnapshotDate' => '2026-12-01',
                ]);

                $batch = ImportBatch::factory()->create([
                    'CustomerId' => $customer->Id,
                    'UserId' => $actor->Id,
                    'ImportType' => 'NEW',
                    'SnapshotDate' => '2026-12-01',
                    'ActualUntilDate' => '2026-12-01',
                    'FileSize' => 1024,
                    'Status' => 'COMPLETED',
                    'StartedAt' => now()->utc(),
                    'CompletedAt' => now()->utc(),
                ]);

                return SnapshotVersion::factory()->create([
                    'SnapshotId' => $snapshot->Id,
                    'CustomerId' => $customer->Id,
                    'ImportBatchId' => $batch->Id,
                    'VersionNumber' => 1,
                    'ReceivedDate' => '2026-12-01',
                    'ActualUntilDate' => '2026-12-01',
                    'IsActive' => true,
                ]);
            }
        );
    }

    // =====================================================
    // ARRAY STATUS VALIDATION
    // =====================================================

    public function test_customer_rejects_array_status_input(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Array Status Customer');

        $this->signIn($super);

        $this->post(route('customers.store'), [
            'name' => 'BF06 Invalid Array Customer',
            'status' => ['active'],
        ])
            ->assertSessionHasErrorsIn(
                'createCustomer',
                'status'
            );

        $this->put(route('customers.update', $customer), [
            'name' => 'BF06 Invalid Array Update',
            'status' => ['inactive'],
        ])
            ->assertSessionHasErrorsIn(
                'editCustomer',
                'status'
            );

        $this->patch(route('customers.status', $customer), [
            'status' => ['inactive'],
        ])
            ->assertSessionHasErrorsIn(
                'customerStatus',
                'status'
            );

        $customer->refresh();

        $this->assertTrue($customer->IsActive);

        $this->assertSame(
            'BF06 Array Status Customer',
            $customer->CustomerName
        );

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // CREATE CUSTOMER VALIDATION RECOVERY
    // =====================================================

    public function test_create_validation_preserves_form_input(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Existing Customer');

        $this->signIn($super);

        $this->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => $customer->CustomerName,
                'status' => 'inactive',
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrorsIn(
                'createCustomer',
                'name'
            )
            ->assertSessionHasInput(
                'name',
                $customer->CustomerName
            )
            ->assertSessionHasInput(
                'status',
                'inactive'
            );

        $this->assertTrue($customer->fresh()->IsActive);

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // EDIT CUSTOMER VALIDATION RECOVERY
    // =====================================================

    public function test_edit_validation_preserves_verified_customer_identity(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $first = $this->customer('BF06 Existing Name');
        $second = $this->customer('BF06 Edit Target');

        $this->signIn($super);

        $this->from(route('customers.index'))
            ->put(route('customers.update', $second), [
                'name' => $first->CustomerName,
                'status' => 'inactive',
                '_customer_id' => $first->Id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrorsIn(
                'editCustomer',
                'name'
            )
            ->assertSessionHasInput(
                'name',
                $first->CustomerName
            )
            ->assertSessionHasInput(
                'status',
                'inactive'
            )
            ->assertSessionHasInput(
                '_customer_id',
                $second->Id
            );

        $second->refresh();

        $this->assertSame(
            'BF06 Edit Target',
            $second->CustomerName
        );

        $this->assertTrue($second->IsActive);

        $this->assertTrue($first->fresh()->IsActive);

        $this->assertSame(2, Customer::query()->count());
    }

    // =====================================================
    // CREATE MODAL RECOVERY RENDERING
    // =====================================================

    public function test_create_modal_renders_validation_recovery(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $customer = $this->customer('BF06 Recovery Duplicate');

        $this->signIn($super);

        $this->from(route('customers.index'))
            ->post(route('customers.store'), [
                'name' => $customer->CustomerName,
                'status' => 'inactive',
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrorsIn(
                'createCustomer',
                'name'
            )
            ->assertSessionHasInput(
                'name',
                $customer->CustomerName
            )
            ->assertSessionHasInput(
                'status',
                'inactive'
            );

        $errors = session()->get('errors');
        $oldInput = session()->get('_old_input');

        $this->withCookie(
            config('session.cookie'),
            session()->getId()
        )->withSession([
            'errors' => $errors,
            '_old_input' => $oldInput,
        ])->get(route('customers.index'))
            ->assertOk()
            ->assertSee('data-recovery-mode="create"', false)
            ->assertSee('value="BF06 Recovery Duplicate"', false)
            ->assertSee('Nama Customer sudah terdaftar.')
            ->assertSee('customer-input-invalid')
            ->assertSee('aria-invalid="true"', false);

        $this->assertSame(1, Customer::query()->count());
    }

    // =====================================================
    // EDIT MODAL RECOVERY RENDERING
    // =====================================================

    public function test_edit_modal_renders_correct_customer_recovery(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $first = $this->customer('BF06 Existing Recovery Name');
        $second = $this->customer('BF06 Recovery Edit Target');

        $this->signIn($super);

        $this->from(route('customers.index'))
            ->put(route('customers.update', $second), [
                'name' => $first->CustomerName,
                'status' => 'inactive',
                '_customer_id' => $first->Id,
            ])
            ->assertRedirect(route('customers.index'))
            ->assertSessionHasErrorsIn(
                'editCustomer',
                'name'
            )
            ->assertSessionHasInput(
                'name',
                $first->CustomerName
            )
            ->assertSessionHasInput(
                'status',
                'inactive'
            )
            ->assertSessionHasInput(
                '_customer_id',
                $second->Id
            );

        $errors = session()->get('errors');
        $oldInput = session()->get('_old_input');

        $this->withCookie(
            config('session.cookie'),
            session()->getId()
        )->withSession([
            'errors' => $errors,
            '_old_input' => $oldInput,
        ])->get(route('customers.index'))
            ->assertOk()
            ->assertSee('data-recovery-mode="edit"', false)
            ->assertSee(
                'data-recovery-customer-id="'.$second->Id.'"',
                false
            )
            ->assertSee(
                'data-recovery-update-url="'.
                route('customers.update', $second).'"',
                false
            )
            ->assertSee('Nama Customer sudah terdaftar.');

        $this->assertSame(
            'BF06 Recovery Edit Target',
            $second->fresh()->CustomerName
        );

        $this->assertTrue($second->fresh()->IsActive);

        $this->assertSame(2, Customer::query()->count());
    }

    // =====================================================
    // NORMAL MODAL WITHOUT VALIDATION ERROR
    // =====================================================

    public function test_customer_modal_does_not_recover_without_errors(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $this->signIn($super);

        $this->get(route('customers.index'))
            ->assertOk()
            ->assertSee('data-recovery-mode=""', false)
            ->assertSee('data-recovery-customer-id=""', false)
            ->assertSee('data-recovery-update-url=""', false)
            ->assertDontSee('customer-input-invalid')
            ->assertDontSee('aria-invalid="true"', false);
    }
    // =====================================================
    // DATABASE DUPLICATE CREATE PROTECTION
    // =====================================================

    public function test_customer_service_rejects_duplicate_creation(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $existing = $this->customer('BF06 Database Duplicate');

        $management = app(CustomerManagement::class);

        try {
            $management->create(
                $super,
                $existing->CustomerName,
                true
            );

            $this->fail(
                'Duplicate Customer creation should be rejected.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'name',
                $exception->errors()
            );

            $this->assertContains(
                'Nama Customer sudah terdaftar.',
                $exception->errors()['name']
            );
        }

        $this->assertSame(1, Customer::query()->count());

        $this->assertSame(
            'BF06 Database Duplicate',
            $existing->fresh()->CustomerName
        );
    }

    // =====================================================
    // DATABASE DUPLICATE UPDATE PROTECTION
    // =====================================================

    public function test_customer_service_rejects_duplicate_update(): void
    {
        $super = $this->account(UserRole::SuperAdmin);

        $first = $this->customer('BF06 Database First');
        $second = $this->customer('BF06 Database Second');

        $management = app(CustomerManagement::class);

        try {
            $management->update(
                $super,
                $second,
                $first->CustomerName,
                false
            );

            $this->fail(
                'Duplicate Customer update should be rejected.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'name',
                $exception->errors()
            );

            $this->assertContains(
                'Nama Customer sudah terdaftar.',
                $exception->errors()['name']
            );
        }

        $second->refresh();

        $this->assertSame(
            'BF06 Database Second',
            $second->CustomerName
        );

        $this->assertTrue($second->IsActive);

        $this->assertNull($second->UpdateDate);
        $this->assertNull($second->UpdateUser);

        $this->assertSame(2, Customer::query()->count());
    }

    // =====================================================
    // ISOLATED DATABASE SAFETY
    // =====================================================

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
        if (! $this->usesCvBaseline() && getenv('NORA_BF06_SQL_TEST') !== '1') {
            $this->markTestSkipped(
                'Run explicitly against Nora_ppc_BF06_Test.'
            );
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

        $connections = [
            DB::connection(),
            DB::table('dbo.migrations')->getConnection(),
            Schema::getConnection(),
            (new User)->getConnection(),
            (new Customer)->getConnection(),
            (new Snapshot)->getConnection(),
            (new SnapshotVersion)->getConnection(),
            (new ImportBatch)->getConnection(),
        ];

        foreach ($connections as $connection) {
            $target = $connection->selectOne(
                <<<'SQL'
                SELECT
                    DB_NAME() AS [db],
                    CAST(SERVERPROPERTY('InstanceName') AS varchar(50)) AS [instance],
                    CAST(SERVERPROPERTY('ProductMajorVersion') AS int) AS [major],
                    encrypt_option AS [tls],
                    local_tcp_port AS [port]
                FROM sys.dm_exec_connections
                WHERE session_id = @@SPID
                SQL,
                [],
                false
            );

            $this->assertNotNull($target);

            $this->assertSame($this->isolatedDatabaseName(), $target->db);
            $this->assertSame('SQL2022', $target->instance);
            $this->assertSame(16, (int) $target->major);
            $this->assertSame(14333, (int) $target->port);

            $this->assertSame(
                'TRUE',
                trim($target->tls)
            );

            $this->assertSame(
                'no',
                $connection->getConfig('trust_server_certificate')
            );

            $this->assertSame(
                DB::connection('sqlsrv'),
                $connection
            );
        }

        $this->assertSame(
            ($this->usesCvBaseline() ? 22 : 20),
            DB::table('dbo.migrations')->count()
        );

        $this->assertSame(
            0,
            User::query()->count(),
            'The isolated Users table must be empty.'
        );

        $this->assertSame(
            0,
            Customer::query()->count(),
            'The isolated Customers table must be empty.'
        );

        DB::connection('sqlsrv')->beginTransaction();

        $this->transactionStarted = true;
    }

    // =====================================================
    // TEST FIXTURES
    // =====================================================

    private function account(UserRole $role): User
    {
        return app(AuditService::class)->runWithContext(
            new AuditContext('bf06-test'),
            fn (): User => User::factory()->create([
                'Role' => $role,
                'IsActive' => true,
                'Password' => $this->password(),
            ])
        );
    }

    private function customer(
        string $name,
        bool $isActive = true
    ): Customer {
        return app(AuditService::class)->runWithContext(
            new AuditContext('bf06-test'),
            function () use ($name, $isActive): Customer {
                $customer = new Customer;

                $customer->forceFill([
                    'CustomerName' => $name,
                    'IsActive' => $isActive,
                ]);

                $customer->save();

                return $customer->refresh();
            }
        );
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();

        $this->post(route('login.store'), [
            'nik' => $user->Nik,
            'password' => $this->password(),
        ])
            ->assertRedirect(route('dashboard'));
    }

    private function password(): string
    {
        return $this->fixturePassword ??=
            ' '.bin2hex(random_bytes(16)).' ';
    }
}
