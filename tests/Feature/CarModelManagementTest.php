<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\CarModel;
use App\Models\Customer;
use App\Models\ImportBatch;
use App\Models\Snapshot;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\CarModels\CarModelName;
use App\Support\CarModels\CarModelRegistration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\CvTestDatabase;

class CarModelManagementTest extends TestCase
{
    private const string DATABASE = 'Nora_ppc_BF07_Test';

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
    // ISOLATED DATABASE VERIFICATION
    // =====================================================

    public function test_isolated_database_is_ready(): void
    {
        $connection = DB::connection('sqlsrv');

        $target = $connection->selectOne(
            'SELECT DB_NAME() AS [db]',
            [],
            false
        );

        $this->assertSame(
            $this->isolatedDatabaseName(),
            $target->db
        );

        $this->assertSame(
            1,
            $connection->transactionLevel()
        );

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    // =====================================================
    // CAR MODEL NAME VALIDATION
    // =====================================================

    public function test_car_model_name_accepts_valid_names(): void
    {
        foreach ([
            'MODEL-A',
            'Model Type B',
            '00123',
            'ABC-123/XY',
            'Model (Special)',
            'Model_2026',
            'Model 日本',
        ] as $name) {
            $this->assertSame(
                $name,
                CarModelName::normalize($name)
            );
        }
    }

    public function test_car_model_name_trims_outer_whitespace(): void
    {
        foreach ([
            '  MODEL-A  ',
            "\u{00A0}MODEL-A\u{00A0}",
            "\u{3000}MODEL-A\u{3000}",
        ] as $name) {
            $this->assertSame(
                'MODEL-A',
                CarModelName::normalize($name)
            );
        }
    }

    public function test_car_model_name_preserves_internal_spaces(): void
    {
        $this->assertSame(
            'MODEL  TYPE  A',
            CarModelName::normalize('  MODEL  TYPE  A  ')
        );
    }

    public function test_car_model_name_preserves_case_and_leading_zeros(): void
    {
        $this->assertSame(
            '001Model-a',
            CarModelName::normalize('001Model-a')
        );

        $this->assertSame(
            '000123',
            CarModelName::normalize('000123')
        );
    }

    public function test_car_model_name_accepts_exactly_100_bytes(): void
    {
        foreach ([
            str_repeat('A', 100),
            str_repeat('é', 50),
        ] as $name) {
            $normalized = CarModelName::normalize($name);

            $this->assertSame(
                $name,
                $normalized
            );

            $this->assertSame(
                100,
                strlen($normalized)
            );
        }
    }

    public function test_car_model_name_rejects_values_over_100_bytes(): void
    {
        foreach ([
            str_repeat('A', 101),
            str_repeat('é', 51),
        ] as $name) {
            try {
                CarModelName::normalize($name);

                $this->fail(
                    'Car Model names over 100 bytes must be rejected.'
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'car_model',
                    $exception->errors()
                );
            }
        }
    }

    public function test_car_model_name_rejects_empty_names(): void
    {
        foreach ([
            '',
            ' ',
            '     ',
            "\u{00A0}",
            "\u{3000}",
        ] as $name) {
            try {
                CarModelName::normalize($name);

                $this->fail(
                    'Empty Car Model names must be rejected.'
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'car_model',
                    $exception->errors()
                );
            }
        }
    }

    public function test_car_model_name_rejects_non_string_values(): void
    {
        foreach ([
            null,
            123,
            12.5,
            true,
            false,
            [],
            ['MODEL-A'],
            new \stdClass,
        ] as $name) {
            try {
                CarModelName::normalize($name);

                $this->fail(
                    'Non-string Car Model names must be rejected.'
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'car_model',
                    $exception->errors()
                );
            }
        }
    }

    public function test_car_model_name_rejects_control_characters(): void
    {
        foreach ([
            "MODEL\0A",
            "MODEL\nA",
            "MODEL\rA",
            "MODEL\tA",
            "MODEL\x7FA",
            "\tMODEL-A",
        ] as $name) {
            try {
                CarModelName::normalize($name);

                $this->fail(
                    'Control characters must be rejected.'
                );
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'car_model',
                    $exception->errors()
                );
            }
        }
    }

    public function test_car_model_name_rejects_invalid_utf8(): void
    {
        $this->expectException(
            ValidationException::class
        );

        CarModelName::normalize("\xC3\x28");
    }

    // =====================================================
    // AUTOMATIC CAR MODEL REGISTRATION
    // =====================================================

    public function test_automatically_registers_single_car_model(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Single Model Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertCount(1, $result);

        $model = CarModel::query()->sole();

        $this->assertSame(
            $customer->Id,
            $model->CustomerId
        );

        $this->assertSame(
            'MODEL-A',
            $model->CarModelName
        );

        $this->assertSame([
            [
                'CarModelName' => 'MODEL-A',
                'CarModelId' => (int) $model->Id,
            ],
        ], $result);

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    public function test_automatically_registers_multiple_car_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Multiple Models Customer'
        );

        $names = [
            'MODEL-A',
            'MODEL-B',
            'MODEL-C',
        ];

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            $names
        );

        $this->assertCount(3, $result);

        $this->assertSame(
            3,
            CarModel::query()
                ->where('CustomerId', $customer->Id)
                ->count()
        );

        foreach ($result as $item) {
            $model = CarModel::query()->findOrFail(
                $item['CarModelId']
            );

            $this->assertSame(
                $customer->Id,
                $model->CustomerId
            );

            $this->assertSame(
                $item['CarModelName'],
                $model->CarModelName
            );
        }
    }

    public function test_registration_normalizes_car_model_names(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Normalization Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                '  MODEL-A  ',
                "\u{3000}MODEL-B\u{3000}",
                '  MODEL  C  ',
            ]
        );

        $this->assertSame([
            'MODEL-A',
            'MODEL-B',
            'MODEL  C',
        ], array_column($result, 'CarModelName'));

        foreach ($result as $item) {
            $this->assertSame(
                $item['CarModelName'],
                CarModel::query()
                    ->findOrFail($item['CarModelId'])
                    ->CarModelName
            );
        }

        $this->assertSame(
            3,
            CarModel::query()->count()
        );
    }

    public function test_registration_preserves_input_order(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Registration Order Customer'
        );

        $names = [
            'MODEL-Z',
            'MODEL-A',
            'MODEL-M',
        ];

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            $names
        );

        $this->assertSame(
            $names,
            array_column($result, 'CarModelName')
        );

        $this->assertCount(
            3,
            array_unique(
                array_column($result, 'CarModelId')
            )
        );
    }

    public function test_registration_preserves_leading_zeros(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Leading Zero Customer'
        );

        $names = [
            '00123',
            '000456',
            '001Model-A',
        ];

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            $names
        );

        $this->assertSame(
            $names,
            array_column($result, 'CarModelName')
        );

        foreach ($result as $item) {
            $model = CarModel::query()->findOrFail(
                $item['CarModelId']
            );

            $this->assertSame(
                $item['CarModelName'],
                $model->CarModelName
            );
        }
    }

    public function test_registration_preserves_utf8_names_in_database(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 UTF8 Customer'
        );

        $names = [
            'Model 日本',
            'Modèle-A',
            str_repeat('é', 50),
            str_repeat('A', 100),
        ];

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            $names
        );

        $this->assertCount(4, $result);

        foreach ($result as $index => $item) {
            $model = CarModel::query()->findOrFail(
                $item['CarModelId']
            );

            $this->assertSame(
                $names[$index],
                $model->CarModelName
            );

            $this->assertSame(
                strlen($names[$index]),
                strlen($model->CarModelName)
            );
        }
    }

    public function test_registration_rejects_empty_model_list(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Empty Registration Customer'
        );

        try {
            $this->registration()->resolveOrCreate(
                $staff,
                $customer->Id,
                []
            );

            $this->fail(
                'Empty Car Model registration must be rejected.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'car_model',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_registration_rejects_entire_batch_with_invalid_name(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Invalid Batch Customer'
        );

        try {
            $this->registration()->resolveOrCreate(
                $staff,
                $customer->Id,
                [
                    'MODEL-A',
                    '',
                    'MODEL-C',
                ]
            );

            $this->fail(
                'Registration batch with invalid names must be rejected.'
            );
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'car_model',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            CarModel::query()->count(),
            'Invalid registration must not persist partial Car Models.'
        );
    }

    // =====================================================
    // CAR MODEL DUPLICATE PREVENTION
    // =====================================================

    public function test_repeated_registration_reuses_existing_car_model(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Repeated Registration Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertSame($first, $second);

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    public function test_duplicate_names_in_same_batch_reuse_same_id(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Duplicate Batch Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                'MODEL-A',
                'MODEL-A',
                'MODEL-B',
                'MODEL-A',
            ]
        );

        $this->assertCount(4, $result);

        $this->assertSame(
            $result[0]['CarModelId'],
            $result[1]['CarModelId']
        );

        $this->assertSame(
            $result[0]['CarModelId'],
            $result[3]['CarModelId']
        );

        $this->assertNotSame(
            $result[0]['CarModelId'],
            $result[2]['CarModelId']
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );
    }

    public function test_registration_prevents_case_insensitive_duplicates(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Case Duplicate Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                'MODEL-A',
                'model-a',
                'Model-A',
            ]
        );

        $this->assertCount(3, $result);

        $this->assertCount(
            1,
            array_unique(
                array_column($result, 'CarModelId')
            )
        );

        $this->assertSame(
            1,
            CarModel::query()->count()
        );

        $this->assertSame(
            'MODEL-A',
            CarModel::query()->sole()->CarModelName
        );
    }

    public function test_registration_prevents_whitespace_duplicates(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Whitespace Duplicate Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                'MODEL-A',
                '  MODEL-A  ',
                "\u{3000}MODEL-A\u{3000}",
            ]
        );

        $this->assertCount(3, $result);

        $this->assertCount(
            1,
            array_unique(
                array_column($result, 'CarModelId')
            )
        );

        $this->assertSame([
            'MODEL-A',
            'MODEL-A',
            'MODEL-A',
        ], array_column($result, 'CarModelName'));

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    public function test_registration_only_creates_new_car_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Rolling Registration Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                'MODEL-A',
                'MODEL-B',
            ]
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            [
                'MODEL-A',
                'MODEL-B',
                'MODEL-C',
            ]
        );

        $this->assertSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $this->assertSame(
            $first[1]['CarModelId'],
            $second[1]['CarModelId']
        );

        $this->assertNotContains(
            $second[2]['CarModelId'],
            array_column($first, 'CarModelId')
        );

        $this->assertSame(
            3,
            CarModel::query()->count()
        );

        $this->assertSame([
            'MODEL-A',
            'MODEL-B',
            'MODEL-C',
        ], CarModel::query()
            ->orderBy('CarModelName')
            ->pluck('CarModelName')
            ->all());
    }

    public function test_registration_preserves_original_stored_name(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Original Model Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['Model-A']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $model = CarModel::query()->sole();

        $this->assertSame(
            'Model-A',
            $model->CarModelName
        );

        $this->assertNull($model->UpdateDate);
        $this->assertNull($model->UpdateUser);
        $this->assertNull($model->UpdatePc);
    }

    public function test_registration_does_not_merge_distinct_similar_names(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Distinct Model Customer'
        );

        $names = [
            'MODEL-A',
            'MODEL-A1',
            'MODELA',
            'MODEL A',
            '00123',
            '123',
        ];

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            $names
        );

        $this->assertSame(
            $names,
            array_column($result, 'CarModelName')
        );

        $this->assertCount(
            6,
            array_unique(
                array_column($result, 'CarModelId')
            )
        );

        $this->assertSame(
            6,
            CarModel::query()->count()
        );
    }

    public function test_database_rejects_duplicate_car_model_for_same_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Database Duplicate Customer'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        try {
            DB::connection('sqlsrv')->transaction(
                function () use ($customer): void {
                    app(AuditService::class)->runWithContext(
                        new AuditContext('bf07-test'),
                        function () use ($customer): void {
                            $duplicate = new CarModel;

                            $duplicate->forceFill([
                                'CustomerId' => $customer->Id,
                                'CarModelName' => 'MODEL-A',
                            ]);

                            $duplicate->save();
                        }
                    );
                }
            );

            $this->fail(
                'Database must reject duplicate Car Models.'
            );

        } catch (QueryException $exception) {
            $this->assertContains(
                (int) ($exception->errorInfo[1] ?? 0),
                [2601, 2627]
            );
        }

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    // =====================================================
    // CUSTOMER ISOLATION
    // =====================================================

    public function test_same_model_name_can_exist_across_different_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Isolation Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Isolation Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-X']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-X']
        );

        $this->assertNotSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );

        $this->assertDatabaseHas('dbo.CarModels', [
            'Id' => $first[0]['CarModelId'],
            'CustomerId' => $firstCustomer->Id,
            'CarModelName' => 'MODEL-X',
        ]);

        $this->assertDatabaseHas('dbo.CarModels', [
            'Id' => $second[0]['CarModelId'],
            'CustomerId' => $secondCustomer->Id,
            'CarModelName' => 'MODEL-X',
        ]);
    }

    public function test_registration_assigns_models_to_correct_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Assignment Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Assignment Customer B'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-A', 'MODEL-C']
        );

        $this->assertSame([
            'MODEL-A',
            'MODEL-B',
        ], CarModel::query()
            ->where('CustomerId', $firstCustomer->Id)
            ->orderBy('CarModelName')
            ->pluck('CarModelName')
            ->all());

        $this->assertSame([
            'MODEL-A',
            'MODEL-C',
        ], CarModel::query()
            ->where('CustomerId', $secondCustomer->Id)
            ->orderBy('CarModelName')
            ->pluck('CarModelName')
            ->all());

        $this->assertSame(
            4,
            CarModel::query()->count()
        );
    }

    public function test_repeated_registration_reuses_customer_specific_model_id(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Reuse Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Reuse Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-X']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-X']
        );

        $firstRepeated = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-X']
        );

        $secondRepeated = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-X']
        );

        $this->assertSame($first, $firstRepeated);

        $this->assertSame($second, $secondRepeated);

        $this->assertNotSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );
    }

    public function test_registration_does_not_modify_another_customers_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Independent Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Independent Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['Model-X']
        );

        $original = CarModel::query()->findOrFail(
            $first[0]['CarModelId']
        );

        $originalAttributes = $original->getAttributes();

        $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-X', 'MODEL-Y']
        );

        $original->refresh();

        $this->assertSame(
            $originalAttributes,
            $original->getAttributes()
        );

        $this->assertSame(
            1,
            CarModel::query()
                ->where('CustomerId', $firstCustomer->Id)
                ->count()
        );

        $this->assertSame(
            2,
            CarModel::query()
                ->where('CustomerId', $secondCustomer->Id)
                ->count()
        );
    }

    public function test_registration_rejects_invalid_customer_ids(): void
    {
        $staff = $this->account(UserRole::Staff);

        foreach ([0, -1, -100] as $customerId) {
            try {
                $this->registration()->resolveOrCreate(
                    $staff,
                    $customerId,
                    ['MODEL-A']
                );

                $this->fail(
                    'Invalid Customer ID must be rejected.'
                );

            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'customer_id',
                    $exception->errors()
                );
            }
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_registration_rejects_nonexistent_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customerId = 2147483647;

        $this->assertFalse(
            Customer::query()
                ->whereKey($customerId)
                ->exists()
        );

        try {
            $this->registration()->resolveOrCreate(
                $staff,
                $customerId,
                ['MODEL-A']
            );

            $this->fail(
                'Nonexistent Customer must be rejected.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'customer_id',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_registration_rejects_inactive_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Inactive Customer',
            false
        );

        try {
            $this->registration()->resolveOrCreate(
                $staff,
                $customer->Id,
                ['MODEL-A']
            );

            $this->fail(
                'Inactive Customer must be rejected.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'customer_id',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_inactive_customer_preserves_existing_models_but_rejects_registration(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Deactivated Model Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $existingModel = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $originalAttributes =
            $existingModel->getAttributes();

        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use ($customer): void {
                $customer->forceFill([
                    'IsActive' => false,
                ]);

                $customer->save();
            }
        );

        $this->assertFalse(
            $customer->fresh()->IsActive
        );

        foreach ([
            ['MODEL-A'],
            ['MODEL-B'],
        ] as $names) {
            try {
                $this->registration()->resolveOrCreate(
                    $staff,
                    $customer->Id,
                    $names
                );

                $this->fail(
                    'Registration for inactive Customer must be rejected.'
                );

            } catch (ValidationException $exception) {
                $this->assertArrayHasKey(
                    'customer_id',
                    $exception->errors()
                );
            }
        }

        $this->assertSame(
            1,
            CarModel::query()->count()
        );

        $this->assertSame(
            $originalAttributes,
            $existingModel->fresh()->getAttributes()
        );
    }

    // =====================================================
    // AUDIT AND TRANSACTION INTEGRITY
    // =====================================================

    public function test_registration_populates_correct_audit_columns(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Registration Audit Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $this->assertNotNull($model->RegisterDate);

        $this->assertSame(
            $staff->User,
            $model->RegisterUser
        );

        $this->assertNull($model->RegisterPc);
        $this->assertNull($model->UpdateDate);
        $this->assertNull($model->UpdateUser);
        $this->assertNull($model->UpdatePc);
    }

    public function test_multiple_models_have_consistent_registration_audit(): void
    {
        $admin = $this->account(UserRole::Admin);

        $customer = $this->customer(
            'BF07 Multiple Audit Customer'
        );

        $this->registration()->resolveOrCreate(
            $admin,
            $customer->Id,
            [
                'MODEL-A',
                'MODEL-B',
                'MODEL-C',
            ]
        );

        $models = CarModel::query()
            ->where('CustomerId', $customer->Id)
            ->get();

        $this->assertCount(3, $models);

        $registerDates = [];

        foreach ($models as $model) {
            $this->assertSame(
                $admin->User,
                $model->RegisterUser
            );

            $this->assertNotNull($model->RegisterDate);
            $this->assertNull($model->RegisterPc);
            $this->assertNull($model->UpdateDate);
            $this->assertNull($model->UpdateUser);
            $this->assertNull($model->UpdatePc);

            $registerDates[] =
                $model->getRawOriginal('RegisterDate');
        }

        $this->assertCount(
            1,
            array_unique($registerDates)
        );
    }

    public function test_repeated_registration_preserves_original_audit(): void
    {
        $staff = $this->account(UserRole::Staff);
        $admin = $this->account(UserRole::Admin);

        $customer = $this->customer(
            'BF07 Preserve Audit Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['Model-A']
        );

        $model = CarModel::query()->findOrFail(
            $first[0]['CarModelId']
        );

        $originalAttributes = $model->getAttributes();

        $second = $this->registration()->resolveOrCreate(
            $admin,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $model->refresh();

        $this->assertSame(
            $originalAttributes,
            $model->getAttributes()
        );

        $this->assertSame(
            $staff->User,
            $model->RegisterUser
        );

        $this->assertNull($model->UpdateDate);
        $this->assertNull($model->UpdateUser);
        $this->assertNull($model->UpdatePc);
    }

    public function test_new_models_record_the_correct_registration_actor(): void
    {
        $staff = $this->account(UserRole::Staff);
        $admin = $this->account(UserRole::Admin);

        $customer = $this->customer(
            'BF07 Different Actor Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $second = $this->registration()->resolveOrCreate(
            $admin,
            $customer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $this->assertSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $firstModel = CarModel::query()->findOrFail(
            $first[0]['CarModelId']
        );

        $secondModel = CarModel::query()->findOrFail(
            $second[1]['CarModelId']
        );

        $this->assertSame(
            $staff->User,
            $firstModel->RegisterUser
        );

        $this->assertSame(
            $admin->User,
            $secondModel->RegisterUser
        );

        $this->assertNull($firstModel->UpdateDate);
        $this->assertNull($secondModel->UpdateDate);
    }

    public function test_registration_uses_verified_database_actor(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Verified Actor Customer'
        );

        $originalUsername = $staff->User;

        // Modify only the in-memory User instance.
        // The persisted database identity remains unchanged.
        $staff->forceFill([
            'User' => 'forged-audit-user',
        ]);

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $this->assertSame(
            $originalUsername,
            $model->RegisterUser
        );

        $this->assertNotSame(
            'forged-audit-user',
            $model->RegisterUser
        );

        $this->assertSame(
            $originalUsername,
            $staff->fresh()->User
        );
    }

    public function test_outer_transaction_rollback_removes_new_car_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Transaction Rollback Customer'
        );

        $connection = DB::connection('sqlsrv');

        $initialLevel = $connection->transactionLevel();

        try {
            $connection->transaction(
                function () use ($staff, $customer): void {

                    $this->registration()->resolveOrCreate(
                        $staff,
                        $customer->Id,
                        ['MODEL-A', 'MODEL-B']
                    );

                    $this->assertSame(
                        2,
                        CarModel::query()
                            ->where('CustomerId', $customer->Id)
                            ->count()
                    );

                    throw new \RuntimeException(
                        'BF07 simulated import failure.'
                    );
                }
            );

            $this->fail(
                'The simulated transaction must fail.'
            );

        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'BF07 simulated import failure.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $initialLevel,
            $connection->transactionLevel()
        );

        $this->assertSame(
            0,
            CarModel::query()
                ->where('CustomerId', $customer->Id)
                ->count()
        );

        $this->assertTrue(
            Customer::query()
                ->whereKey($customer->Id)
                ->exists()
        );
    }

    public function test_rollback_preserves_models_created_before_transaction(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Existing Model Rollback Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $existingModel = CarModel::query()->findOrFail(
            $first[0]['CarModelId']
        );

        $originalAttributes =
            $existingModel->getAttributes();

        $connection = DB::connection('sqlsrv');

        $initialLevel = $connection->transactionLevel();

        try {
            $connection->transaction(
                function () use ($staff, $customer): void {

                    $this->registration()->resolveOrCreate(
                        $staff,
                        $customer->Id,
                        ['MODEL-A', 'MODEL-B', 'MODEL-C']
                    );

                    $this->assertSame(
                        3,
                        CarModel::query()->count()
                    );

                    throw new \RuntimeException(
                        'BF07 simulated partial import failure.'
                    );
                }
            );

            $this->fail(
                'The simulated transaction must fail.'
            );

        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'BF07 simulated partial import failure.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            $initialLevel,
            $connection->transactionLevel()
        );

        $this->assertSame(
            1,
            CarModel::query()->count()
        );

        $this->assertSame(
            $originalAttributes,
            $existingModel->fresh()->getAttributes()
        );

        $this->assertFalse(
            CarModel::query()
                ->where('CustomerId', $customer->Id)
                ->whereIn('CarModelName', [
                    'MODEL-B',
                    'MODEL-C',
                ])
                ->exists()
        );
    }

    public function test_registration_restores_previous_audit_context(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Audit Context Customer'
        );

        $audit = app(AuditService::class);

        $outerContext = new AuditContext(
            'bf07-outer-context'
        );

        $audit->runWithContext(
            $outerContext,
            function () use (
                $audit,
                $outerContext,
                $staff,
                $customer
            ): void {

                $this->assertSame(
                    $outerContext,
                    $audit->requireContext()
                );

                $result = $this->registration()->resolveOrCreate(
                    $staff,
                    $customer->Id,
                    ['MODEL-A']
                );

                $model = CarModel::query()->findOrFail(
                    $result[0]['CarModelId']
                );

                $this->assertSame(
                    $staff->User,
                    $model->RegisterUser
                );

                $this->assertSame(
                    $outerContext,
                    $audit->requireContext()
                );

                $additionalCustomer = new Customer;

                $additionalCustomer->forceFill([
                    'CustomerName' => 'BF07 Outer Audit Customer',
                    'IsActive' => true,
                ]);

                $additionalCustomer->save();

                $this->assertSame(
                    'bf07-outer-context',
                    $additionalCustomer->fresh()->RegisterUser
                );
            }
        );
    }

    // =====================================================
    // CAR MODEL ROLE AUTHORIZATION
    // =====================================================

    public function test_super_admin_can_register_car_models(): void
    {
        $super = $this->account(
            UserRole::SuperAdmin
        );

        $customer = $this->customer(
            'BF07 Super Admin Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $super,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertCount(1, $result);

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $this->assertSame(
            $super->User,
            $model->RegisterUser
        );

        $this->assertSame(
            $customer->Id,
            $model->CustomerId
        );
    }

    public function test_admin_can_register_car_models(): void
    {
        $admin = $this->account(
            UserRole::Admin
        );

        $customer = $this->customer(
            'BF07 Admin Registration Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $admin,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertCount(1, $result);

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $this->assertSame(
            $admin->User,
            $model->RegisterUser
        );

        $this->assertSame(
            $customer->Id,
            $model->CustomerId
        );
    }

    public function test_staff_can_register_car_models(): void
    {
        $staff = $this->account(
            UserRole::Staff
        );

        $customer = $this->customer(
            'BF07 Staff Registration Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->assertCount(1, $result);

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $this->assertSame(
            $staff->User,
            $model->RegisterUser
        );

        $this->assertSame(
            $customer->Id,
            $model->CustomerId
        );
    }

    public function test_inactive_actor_cannot_register_car_models(): void
    {
        $customer = $this->customer(
            'BF07 Inactive Actor Customer'
        );

        foreach ([
            UserRole::SuperAdmin,
            UserRole::Admin,
            UserRole::Staff,
        ] as $role) {

            $actor = $this->account(
                $role,
                false
            );

            try {
                $this->registration()->resolveOrCreate(
                    $actor,
                    $customer->Id,
                    ['MODEL-A']
                );

                $this->fail(
                    'Inactive actor must not register Car Models.'
                );

            } catch (AuthorizationException $exception) {
                $this->assertSame(
                    'Akun pengguna tidak aktif.',
                    $exception->getMessage()
                );
            }
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_registration_rejects_stale_active_actor(): void
    {
        $staff = $this->account(
            UserRole::Staff
        );

        $customer = $this->customer(
            'BF07 Stale Actor Customer'
        );

        // Keep the original in-memory User instance.
        $staleActor = $staff;

        // Deactivate a separate instance in the database.
        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use ($staff): void {

                $persistedActor = User::query()
                    ->findOrFail($staff->Id);

                $persistedActor->forceFill([
                    'IsActive' => false,
                ]);

                $persistedActor->save();
            }
        );

        $this->assertTrue(
            $staleActor->IsActive
        );

        $this->assertFalse(
            $staff->fresh()->IsActive
        );

        try {
            $this->registration()->resolveOrCreate(
                $staleActor,
                $customer->Id,
                ['MODEL-A']
            );

            $this->fail(
                'Stale active actor must be rejected.'
            );

        } catch (AuthorizationException $exception) {
            $this->assertSame(
                'Akun pengguna tidak aktif.',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_super_admin_can_access_car_model_endpoint(): void
    {
        $super = $this->account(
            UserRole::SuperAdmin
        );

        $this->signIn($super);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);
    }

    public function test_admin_can_access_car_model_endpoint(): void
    {
        $admin = $this->account(
            UserRole::Admin
        );

        $this->signIn($admin);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);
    }

    public function test_staff_can_access_car_model_endpoint(): void
    {
        $staff = $this->account(
            UserRole::Staff
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);
    }

    public function test_guest_cannot_access_car_model_endpoint(): void
    {
        $this->assertGuest('web');

        $this->get(route('car-models.index'))
            ->assertRedirect(route('login'));

        $this->getJson(route('car-models.index'))
            ->assertUnauthorized();

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_deactivated_account_cannot_access_car_model_endpoint(): void
    {
        $staff = $this->account(
            UserRole::Staff
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk();

        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use ($staff): void {

                $persistedActor = User::query()
                    ->findOrFail($staff->Id);

                $persistedActor->forceFill([
                    'IsActive' => false,
                ]);

                $persistedActor->save();
            }
        );

        $this->assertFalse(
            $staff->fresh()->IsActive
        );

        Auth::forgetGuards();

        $response = $this->get(
            route('car-models.index')
        );

        $response->assertRedirect(
            route('login')
        );

        $this->assertGuest('web');

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    // =====================================================
    // CAR MODEL ENDPOINT INTEGRATION
    // =====================================================

    public function test_car_model_endpoint_returns_correct_json_structure(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 JSON Structure Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    [
                        'id' => $result[0]['CarModelId'],
                        'customer_id' => (int) $customer->Id,
                        'customer_name' => $customer->CustomerName,
                        'name' => 'MODEL-A',
                    ],
                ],
            ]);
    }

    public function test_endpoint_returns_models_from_all_available_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Endpoint Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Endpoint Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-C']
        );

        $this->signIn($staff);

        $response = $this->getJson(
            route('car-models.index')
        );

        $response->assertOk()
            ->assertJsonCount(3, 'data');

        $models = $response->json('data');

        $this->assertEqualsCanonicalizing(
            [
                $first[0]['CarModelId'],
                $first[1]['CarModelId'],
                $second[0]['CarModelId'],
            ],
            array_column($models, 'id')
        );

        $this->assertEqualsCanonicalizing(
            [
                $firstCustomer->Id,
                $firstCustomer->Id,
                $secondCustomer->Id,
            ],
            array_column($models, 'customer_id')
        );
    }

    public function test_endpoint_filters_models_by_selected_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Filter Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Filter Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-C']
        );

        $this->signIn($staff);

        $firstResponse = $this->getJson(
            route('car-models.index', [
                'customer_id' => $firstCustomer->Id,
            ])
        );

        $firstResponse->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertSame(
            array_column($first, 'CarModelId'),
            array_column(
                $firstResponse->json('data'),
                'id'
            )
        );

        $this->assertSame(
            [
                $firstCustomer->Id,
                $firstCustomer->Id,
            ],
            array_column(
                $firstResponse->json('data'),
                'customer_id'
            )
        );

        $secondResponse = $this->getJson(
            route('car-models.index', [
                'customer_id' => $secondCustomer->Id,
            ])
        );

        $secondResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $second[0]['CarModelId']
            )
            ->assertJsonPath(
                'data.0.customer_id',
                $secondCustomer->Id
            )
            ->assertJsonPath(
                'data.0.name',
                'MODEL-C'
            );
    }

    public function test_endpoint_preserves_same_model_names_across_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Shared Model Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Shared Model Customer B'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-X']
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-X']
        );

        $this->signIn($staff);

        $response = $this->getJson(
            route('car-models.index')
        );

        $response->assertOk()
            ->assertJsonCount(2, 'data');

        $models = $response->json('data');

        $this->assertSame([
            'MODEL-X',
            'MODEL-X',
        ], array_column($models, 'name'));

        $this->assertEqualsCanonicalizing([
            $first[0]['CarModelId'],
            $second[0]['CarModelId'],
        ], array_column($models, 'id'));

        $this->assertNotSame(
            $models[0]['customer_id'],
            $models[1]['customer_id']
        );

        $this->assertNotSame(
            $models[0]['id'],
            $models[1]['id']
        );
    }

    public function test_endpoint_returns_models_in_alphabetical_order(): void
    {
        $staff = $this->account(UserRole::Staff);

        $firstCustomer = $this->customer(
            'BF07 Ordering Customer A'
        );

        $secondCustomer = $this->customer(
            'BF07 Ordering Customer B'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $firstCustomer->Id,
            ['MODEL-Z', 'MODEL-M', 'MODEL-A']
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $secondCustomer->Id,
            ['MODEL-M', 'MODEL-B']
        );

        $this->signIn($staff);

        $response = $this->getJson(
            route('car-models.index')
        );

        $response->assertOk()
            ->assertJsonCount(5, 'data');

        $models = $response->json('data');

        $this->assertSame([
            'MODEL-A',
            'MODEL-B',
            'MODEL-M',
            'MODEL-M',
            'MODEL-Z',
        ], array_column($models, 'name'));

        $this->assertSame(
            $firstCustomer->Id,
            $models[2]['customer_id']
        );

        $this->assertSame(
            $secondCustomer->Id,
            $models[3]['customer_id']
        );
    }

    public function test_endpoint_returns_empty_data_for_customer_without_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $emptyCustomer = $this->customer(
            'BF07 Empty Endpoint Customer'
        );

        $otherCustomer = $this->customer(
            'BF07 Populated Endpoint Customer'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $otherCustomer->Id,
            ['MODEL-A']
        );

        $this->signIn($staff);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $emptyCustomer->Id,
            ])
        )->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    public function test_endpoint_rejects_invalid_customer_parameters(): void
    {
        $staff = $this->account(UserRole::Staff);

        $this->signIn($staff);

        foreach ([
            '0',
            '-1',
            '-100',
            'invalid',
            'all',
            '1.5',
            '2147483648',
            ['1', '2'],
        ] as $customerId) {

            $this->getJson(
                route('car-models.index', [
                    'customer_id' => $customerId,
                ])
            )->assertUnprocessable()
                ->assertJsonValidationErrors([
                    'customer_id',
                ]);
        }

        $this->assertSame(
            0,
            CarModel::query()->count()
        );
    }

    public function test_endpoint_rejects_nonexistent_customer(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customerId = 2147483647;

        $this->assertFalse(
            Customer::query()
                ->whereKey($customerId)
                ->exists()
        );

        $this->signIn($staff);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customerId,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors([
                'customer_id',
            ]);
    }

    public function test_endpoint_excludes_inactive_customer_without_history(): void
    {
        $staff = $this->account(UserRole::Staff);

        $activeCustomer = $this->customer(
            'BF07 Available Endpoint Customer'
        );

        $inactiveCustomer = $this->customer(
            'BF07 Unavailable Endpoint Customer'
        );

        $active = $this->registration()->resolveOrCreate(
            $staff,
            $activeCustomer->Id,
            ['MODEL-A']
        );

        $inactive = $this->registration()->resolveOrCreate(
            $staff,
            $inactiveCustomer->Id,
            ['MODEL-B']
        );

        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use ($inactiveCustomer): void {

                $inactiveCustomer->forceFill([
                    'IsActive' => false,
                ]);

                $inactiveCustomer->save();
            }
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $active[0]['CarModelId']
            );

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $inactiveCustomer->Id,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors([
                'customer_id',
            ]);

        $this->assertTrue(
            CarModel::query()
                ->whereKey($inactive[0]['CarModelId'])
                ->exists()
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );
    }

    public function test_endpoint_does_not_modify_car_models_or_audit_columns(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Read Only Endpoint Customer'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $before = CarModel::query()
            ->orderBy('Id')
            ->get()
            ->map(
                fn (CarModel $model): array => $model->getAttributes()
            )
            ->all();

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertOk()
            ->assertJsonCount(2, 'data');

        $after = CarModel::query()
            ->orderBy('Id')
            ->get()
            ->map(
                fn (CarModel $model): array => $model->getAttributes()
            )
            ->all();

        $this->assertSame(
            $before,
            $after
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );
    }

    // =====================================================
    // HISTORICAL CUSTOMER INTEGRATION
    // =====================================================

    public function test_active_customer_with_history_has_available_car_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Active Historical Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->createCustomerHistory(
            $customer,
            $staff
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $result[0]['CarModelId']
            )
            ->assertJsonPath(
                'data.0.customer_id',
                $customer->Id
            );
    }

    public function test_inactive_customer_with_history_keeps_available_car_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Inactive Historical Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $this->createCustomerHistory(
            $customer,
            $staff
        );

        $this->setCustomerActiveStatus(
            $customer,
            false
        );

        $this->assertFalse(
            $customer->fresh()->IsActive
        );

        $this->signIn($staff);

        $response = $this->getJson(
            route('car-models.index')
        );

        $response->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertSame(
            array_column($result, 'CarModelId'),
            array_column(
                $response->json('data'),
                'id'
            )
        );
    }

    public function test_endpoint_can_filter_inactive_customer_with_history(): void
    {
        $staff = $this->account(UserRole::Staff);

        $historicalCustomer = $this->customer(
            'BF07 Historical Filter Customer'
        );

        $activeCustomer = $this->customer(
            'BF07 Active Filter Customer'
        );

        $historical = $this->registration()->resolveOrCreate(
            $staff,
            $historicalCustomer->Id,
            ['MODEL-A']
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $activeCustomer->Id,
            ['MODEL-B']
        );

        $this->createCustomerHistory(
            $historicalCustomer,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historicalCustomer,
            false
        );

        $this->signIn($staff);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $historicalCustomer->Id,
            ])
        )->assertOk()
            ->assertExactJson([
                'data' => [
                    [
                        'id' => $historical[0]['CarModelId'],
                        'customer_id' => (int) $historicalCustomer->Id,
                        'customer_name' => $historicalCustomer->CustomerName,
                        'name' => 'MODEL-A',
                    ],
                ],
            ]);
    }

    public function test_endpoint_applies_mixed_customer_availability_rules(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer(
            'BF07 Mixed Active Customer'
        );

        $historical = $this->customer(
            'BF07 Mixed Historical Customer'
        );

        $unavailable = $this->customer(
            'BF07 Mixed Unavailable Customer'
        );

        $activeModels = $this->registration()->resolveOrCreate(
            $staff,
            $active->Id,
            ['MODEL-A']
        );

        $historicalModels = $this->registration()->resolveOrCreate(
            $staff,
            $historical->Id,
            ['MODEL-B']
        );

        $unavailableModels = $this->registration()->resolveOrCreate(
            $staff,
            $unavailable->Id,
            ['MODEL-C']
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->setCustomerActiveStatus(
            $unavailable,
            false
        );

        $this->signIn($staff);

        $response = $this->getJson(
            route('car-models.index')
        );

        $response->assertOk()
            ->assertJsonCount(2, 'data');

        $ids = array_column(
            $response->json('data'),
            'id'
        );

        $this->assertContains(
            $activeModels[0]['CarModelId'],
            $ids
        );

        $this->assertContains(
            $historicalModels[0]['CarModelId'],
            $ids
        );

        $this->assertNotContains(
            $unavailableModels[0]['CarModelId'],
            $ids
        );

        $this->assertSame(
            3,
            CarModel::query()->count()
        );
    }

    public function test_snapshot_without_version_does_not_make_inactive_customer_available(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Snapshot Without Version Customer'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use ($customer): void {

                Snapshot::factory()->create([
                    'CustomerId' => $customer->Id,
                    'SnapshotDate' => '2026-12-01',
                ]);
            }
        );

        $this->assertSame(
            1,
            Snapshot::query()->count()
        );

        $this->assertSame(
            0,
            SnapshotVersion::query()->count()
        );

        $this->setCustomerActiveStatus(
            $customer,
            false
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors([
                'customer_id',
            ]);

        $this->assertSame(
            1,
            CarModel::query()->count()
        );
    }

    public function test_inactive_historical_customer_cannot_register_new_models(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Historical Registration Protection'
        );

        $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->createCustomerHistory(
            $customer,
            $staff
        );

        $this->setCustomerActiveStatus(
            $customer,
            false
        );

        try {
            $this->registration()->resolveOrCreate(
                $staff,
                $customer->Id,
                ['MODEL-B']
            );

            $this->fail(
                'Inactive historical Customer must not register new models.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'customer_id',
                $exception->errors()
            );
        }

        $this->assertSame(
            1,
            CarModel::query()->count()
        );

        $this->signIn($staff);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.name',
                'MODEL-A'
            );
    }

    public function test_historical_model_data_is_preserved_after_customer_deactivation(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Historical Preservation Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $version = $this->createCustomerHistory(
            $customer,
            $staff
        );

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $originalModel = $model->refresh()->getAttributes();

        $originalVersion = $version->refresh()->getAttributes();

        $this->setCustomerActiveStatus(
            $customer,
            false
        );

        $this->signIn($staff);

        $this->getJson(route('car-models.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame(
            $originalModel,
            $model->fresh()->getAttributes()
        );

        $this->assertSame(
            $originalVersion,
            $version->fresh()->getAttributes()
        );

        $this->assertSame(
            1,
            Snapshot::query()->count()
        );

        $this->assertSame(
            1,
            SnapshotVersion::query()->count()
        );
    }

    public function test_reactivated_customer_can_register_models_again(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Reactivation Customer'
        );

        $first = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->createCustomerHistory(
            $customer,
            $staff
        );

        $this->setCustomerActiveStatus(
            $customer,
            false
        );

        $this->assertFalse(
            $customer->fresh()->IsActive
        );

        $this->setCustomerActiveStatus(
            $customer,
            true
        );

        $this->assertTrue(
            $customer->fresh()->IsActive
        );

        $second = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A', 'MODEL-B']
        );

        $this->assertSame(
            $first[0]['CarModelId'],
            $second[0]['CarModelId']
        );

        $this->assertNotSame(
            $second[0]['CarModelId'],
            $second[1]['CarModelId']
        );

        $this->assertSame(
            2,
            CarModel::query()->count()
        );

        $this->signIn($staff);

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertOk()
            ->assertJsonCount(2, 'data');
    }

    // =====================================================
    // CROSS-PAGE EXPORT INTEGRATION
    // =====================================================

    public function test_dashboard_customer_filter_includes_active_and_historical_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer(
            'BF07 Dashboard Active Customer'
        );

        $historical = $this->customer(
            'BF07 Dashboard Historical Customer'
        );

        $unavailable = $this->customer(
            'BF07 Dashboard Unavailable Customer',
            false
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->signIn($staff);

        $response = $this->get(
            route('dashboard')
        );

        $response->assertOk();

        $customers = $response->viewData(
            'customers'
        );

        $ids = $customers->pluck('Id')->all();

        $this->assertContains(
            $active->Id,
            $ids
        );

        $this->assertContains(
            $historical->Id,
            $ids
        );

        $this->assertNotContains(
            $unavailable->Id,
            $ids
        );

        $this->assertCount(2, $customers);
    }

    public function test_import_customer_selection_only_includes_active_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer(
            'BF07 Import Active Customer'
        );

        $historical = $this->customer(
            'BF07 Import Historical Customer'
        );

        $unavailable = $this->customer(
            'BF07 Import Unavailable Customer',
            false
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->signIn($staff);

        $response = $this->get(
            route('imports.index')
        );

        $response->assertOk();

        $customers = $response->viewData(
            'customers'
        );

        $ids = $customers->pluck('Id')->all();

        $this->assertContains(
            $active->Id,
            $ids
        );

        $this->assertNotContains(
            $historical->Id,
            $ids
        );

        $this->assertNotContains(
            $unavailable->Id,
            $ids
        );

        $this->assertCount(1, $customers);
    }

    public function test_import_export_customer_selection_includes_historical_customers(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer(
            'BF07 Export Active Customer'
        );

        $historical = $this->customer(
            'BF07 Export Historical Customer'
        );

        $unavailable = $this->customer(
            'BF07 Export Unavailable Customer',
            false
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->signIn($staff);

        $response = $this->get(
            route('imports.index')
        );

        $response->assertOk();

        $customers = $response->viewData(
            'exportCustomers'
        );

        $ids = $customers->pluck('Id')->all();

        $this->assertContains(
            $active->Id,
            $ids
        );

        $this->assertContains(
            $historical->Id,
            $ids
        );

        $this->assertNotContains(
            $unavailable->Id,
            $ids
        );

        $this->assertCount(2, $customers);
    }

    public function test_dashboard_and_import_export_use_consistent_customer_availability(): void
    {
        $staff = $this->account(UserRole::Staff);

        $this->customer(
            'BF07 Consistent Active Customer'
        );

        $historical = $this->customer(
            'BF07 Consistent Historical Customer'
        );

        $this->customer(
            'BF07 Consistent Unavailable Customer',
            false
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->signIn($staff);

        $dashboard = $this->get(
            route('dashboard')
        );

        $dashboard->assertOk();

        $imports = $this->get(
            route('imports.index')
        );

        $imports->assertOk();

        $dashboardIds = $dashboard
            ->viewData('customers')
            ->pluck('Id')
            ->all();

        $exportIds = $imports
            ->viewData('exportCustomers')
            ->pluck('Id')
            ->all();

        $this->assertEqualsCanonicalizing(
            $dashboardIds,
            $exportIds
        );

        $this->assertCount(
            2,
            $dashboardIds
        );

        $this->assertCount(
            2,
            $exportIds
        );
    }

    public function test_import_and_export_customer_selections_are_independent(): void
    {
        $staff = $this->account(UserRole::Staff);

        $active = $this->customer(
            'BF07 Independent Import Customer'
        );

        $historical = $this->customer(
            'BF07 Independent Export Customer'
        );

        $this->createCustomerHistory(
            $historical,
            $staff
        );

        $this->setCustomerActiveStatus(
            $historical,
            false
        );

        $this->signIn($staff);

        $response = $this->get(
            route('imports.index')
        );

        $response->assertOk();

        $importIds = $response
            ->viewData('customers')
            ->pluck('Id')
            ->all();

        $exportIds = $response
            ->viewData('exportCustomers')
            ->pluck('Id')
            ->all();

        $this->assertSame(
            [$active->Id],
            $importIds
        );

        $this->assertEqualsCanonicalizing(
            [
                $active->Id,
                $historical->Id,
            ],
            $exportIds
        );

        $response->assertSee(
            'id="importExportCustomerOptions"',
            false
        );

        $response->assertSee(
            $historical->CustomerName.' (Nonaktif)'
        );
    }

    public function test_cross_page_customer_and_model_data_remains_empty_without_business_records(): void
    {
        $staff = $this->account(UserRole::Staff);

        $this->signIn($staff);

        $dashboard = $this->get(
            route('dashboard')
        );

        $dashboard->assertOk();

        $this->assertCount(
            0,
            $dashboard->viewData('customers')
        );

        $imports = $this->get(
            route('imports.index')
        );

        $imports->assertOk();

        $this->assertCount(
            0,
            $imports->viewData('customers')
        );

        $this->assertCount(
            0,
            $imports->viewData('exportCustomers')
        );

        $this->getJson(
            route('car-models.index')
        )->assertOk()
            ->assertExactJson([
                'data' => [],
            ]);
    }

    public function test_dashboard_and_import_export_reference_shared_car_model_endpoint(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Shared Endpoint Integration Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $this->signIn($staff);

        $endpoint = route('car-models.index');

        $dashboard = $this->get(
            route('dashboard')
        );

        $dashboard->assertOk()
            ->assertSee(
                'id="dashboardModelType"',
                false
            )
            ->assertSee(
                'id="exportModelType"',
                false
            )
            ->assertSee(
                'data-source-url="'.$endpoint.'"',
                false
            );

        $imports = $this->get(
            route('imports.index')
        );

        $imports->assertOk()
            ->assertSee(
                'id="exportModelType"',
                false
            )
            ->assertSee(
                'data-source-url="'.$endpoint.'"',
                false
            );

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath(
                'data.0.id',
                $result[0]['CarModelId']
            )
            ->assertJsonPath(
                'data.0.name',
                'MODEL-A'
            );
    }

    public function test_cross_page_requests_do_not_modify_customer_or_car_model_data(): void
    {
        $staff = $this->account(UserRole::Staff);

        $customer = $this->customer(
            'BF07 Cross Page Read Only Customer'
        );

        $result = $this->registration()->resolveOrCreate(
            $staff,
            $customer->Id,
            ['MODEL-A']
        );

        $model = CarModel::query()->findOrFail(
            $result[0]['CarModelId']
        );

        $originalCustomer = $customer
            ->refresh()
            ->getAttributes();

        $originalModel = $model
            ->refresh()
            ->getAttributes();

        $this->signIn($staff);

        $this->get(
            route('dashboard')
        )->assertOk();

        $this->get(
            route('imports.index')
        )->assertOk();

        $this->getJson(
            route('car-models.index')
        )->assertOk();

        $this->getJson(
            route('car-models.index', [
                'customer_id' => $customer->Id,
            ])
        )->assertOk();

        $this->assertSame(
            $originalCustomer,
            $customer->fresh()->getAttributes()
        );

        $this->assertSame(
            $originalModel,
            $model->fresh()->getAttributes()
        );

        $this->assertSame(
            1,
            Customer::query()->count()
        );

        $this->assertSame(
            1,
            CarModel::query()->count()
        );

        $this->assertSame(
            0,
            Snapshot::query()->count()
        );

        $this->assertSame(
            0,
            SnapshotVersion::query()->count()
        );

        $this->assertSame(
            0,
            ImportBatch::query()->count()
        );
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
        if (! $this->usesCvBaseline() && getenv('NORA_BF07_SQL_TEST') !== '1') {
            $this->markTestSkipped(
                'Run explicitly against Nora_ppc_BF07_Test.'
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
            (new CarModel)->getConnection(),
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

            $this->assertSame(
                $this->isolatedDatabaseName(),
                $target->db
            );

            $this->assertSame(
                'SQL2022',
                $target->instance
            );

            $this->assertSame(
                16,
                (int) $target->major
            );

            $this->assertSame(
                14333,
                (int) $target->port
            );

            $this->assertSame(
                'TRUE',
                trim($target->tls)
            );

            $this->assertSame(
                'no',
                $connection->getConfig(
                    'trust_server_certificate'
                )
            );

            $this->assertSame(
                DB::connection('sqlsrv'),
                $connection
            );
        }

        $structure = DB::connection('sqlsrv')->selectOne(
            <<<'SQL'
            SELECT
                COUNT(*) AS [total]
            FROM sys.tables
            WHERE is_ms_shipped = 0
            SQL,
            [],
            false
        );

        $this->assertSame(
            ($this->usesCvBaseline() ? 24 : 21),
            (int) $structure->total
        );

        $this->assertSame(
            ($this->usesCvBaseline() ? 22 : 20),
            DB::table('dbo.migrations')->count()
        );

        foreach ([
            User::class,
            Customer::class,
            CarModel::class,
            Snapshot::class,
            SnapshotVersion::class,
            ImportBatch::class,
        ] as $model) {
            $this->assertSame(
                0,
                $model::query()->count(),
                "The isolated {$model} table must be empty."
            );
        }

        DB::connection('sqlsrv')->beginTransaction();

        $this->transactionStarted = true;
    }

    // =====================================================
    // USER FIXTURE
    // =====================================================

    private function account(
        UserRole $role,
        bool $isActive = true
    ): User {
        return app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            fn (): User => User::factory()->create([
                'Role' => $role,
                'IsActive' => $isActive,
                'Password' => $this->password(),
            ])
        );
    }

    // =====================================================
    // CUSTOMER FIXTURE
    // =====================================================

    private function customer(
        string $name,
        bool $isActive = true
    ): Customer {
        return app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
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

    // =====================================================
    // HISTORICAL CUSTOMER FIXTURE
    // =====================================================

    private function createCustomerHistory(
        Customer $customer,
        User $actor
    ): SnapshotVersion {

        return app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use (
                $customer,
                $actor
            ): SnapshotVersion {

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
    // CUSTOMER STATUS FIXTURE
    // =====================================================

    private function setCustomerActiveStatus(
        Customer $customer,
        bool $isActive
    ): void {

        app(AuditService::class)->runWithContext(
            new AuditContext('bf07-test'),
            function () use (
                $customer,
                $isActive
            ): void {

                $customer->forceFill([
                    'IsActive' => $isActive,
                ]);

                $customer->save();
            }
        );

        $customer->refresh();
    }

    // =====================================================
    // CAR MODEL REGISTRATION SERVICE
    // =====================================================

    private function registration(): CarModelRegistration
    {
        return app(CarModelRegistration::class);
    }

    // =====================================================
    // NATIVE AUTHENTICATION
    // =====================================================

    private function signIn(User $user): void
    {
        Auth::forgetGuards();

        $this->post(route('login.store'), [
            'nik' => $user->Nik,
            'password' => $this->password(),
        ])->assertRedirect(route('dashboard'));
    }

    private function password(): string
    {
        return $this->fixturePassword ??=
            ' '.bin2hex(random_bytes(16)).' ';
    }
}
