<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CvVersion;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Cv\CvVersionLock;
use DateTime;
use DateTimeImmutable;
use Fiber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\Support\CvTestDatabase;

class AuditManagementTest extends TestCase
{
    public function test_context_is_immutable_and_normalized_to_utc(): void
    {
        $clock = new DateTime('2026-02-01T10:00:00.123+07:00');
        $context = new AuditContext('operator-01', 'verified-terminal', $clock);
        $clock->modify('+1 day');
        $this->assertSame('UTC', $context->timestamp->getTimezone()->getName());

        $audit = app(AuditService::class);
        $this->assertSame([
            'RegisterDate' => '2026-02-01T03:00:00.123',
            'RegisterUser' => 'operator-01',
            'RegisterPc' => 'verified-terminal',
            'UpdateDate' => null,
            'UpdateUser' => null,
            'UpdatePc' => null,
        ], $audit->insertAttributes($context));

        $this->assertSame([
            'CustomerName' => 'Changed',
            'UpdateDate' => '2026-02-01T03:00:00.123',
            'UpdateUser' => 'operator-01',
            'UpdatePc' => 'verified-terminal',
        ], $audit->updateAttributes($context, ['CustomerName' => 'Changed', 'RegisterUser' => 'spoof', 'UpdateUser' => 'spoof']));
    }

    public function test_unusable_audit_identity_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuditContext('   ');
    }

    public function test_device_must_fit_the_sql_audit_column(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AuditContext('operator-01', str_repeat('a', 254));
    }

    public function test_audit_binding_budget_counts_six_attributes_per_insert_row(): void
    {
        $audit = app(AuditService::class);
        $this->assertSame(285, $audit->maxRowsPerInsert(1, 5));
        $this->assertSame(1, $audit->maxRowsPerInsert(1994));
        $this->expectException(InvalidArgumentException::class);
        $audit->maxRowsPerInsert(1994, 1);
    }

    public function test_context_is_nested_and_cleared_after_exceptions(): void
    {
        $audit = app(AuditService::class);
        $outer = new AuditContext('operator-outer');
        $inner = new AuditContext('operator-inner');

        $audit->runWithContext($outer, function () use ($audit, $outer, $inner): void {
            $this->assertSame($outer, $audit->requireContext());
            try {
                $audit->runWithContext($inner, function () use ($audit, $inner): never {
                    $this->assertSame($inner, $audit->requireContext());

                    throw new RuntimeException('failed job');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('failed job', $exception->getMessage());
            }
            $this->assertSame($outer, $audit->requireContext());
        });

        $this->expectException(LogicException::class);
        $audit->requireContext();
    }

    public function test_concurrent_fibers_do_not_reuse_each_others_context(): void
    {
        $audit = app(AuditService::class);
        $operator = new AuditContext('fiber-operator');
        $fiber = new Fiber(fn () => $audit->runWithContext($operator, function () use ($audit, $operator): void {
            Fiber::suspend($audit->requireContext());
            $this->assertSame($operator, $audit->requireContext());
        }));

        $this->assertSame($operator, $fiber->start());
        $audit->runWithContext(new AuditContext('other-operator'), function () use ($audit, $fiber): void {
            $fiber->resume();
            $this->assertSame('other-operator', $audit->requireContext()->verifiedActor);
        });
        $this->assertTrue($fiber->isTerminated());
        $this->expectException(LogicException::class);
        $audit->requireContext();
    }

    public function test_insert_without_context_is_rejected_before_query_execution(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A verified audit actor is required');
        (new Customer(['CustomerName' => 'Missing audit context']))->save();
    }

    public function test_sql_server_model_and_batch_audit(): void
    {
        if (getenv('NORA_BF08_SQL_TEST') !== '1') {
            $this->markTestSkipped('Run explicitly against Nora_ppc_BF08_Test.');
        }

        $connection = CvTestDatabase::configure();
        $this->assertSame(22, DB::table('dbo.migrations')->count());
        $connection->beginTransaction();
        $mappings = iterator_to_array(EloquentModelFoundationTest::modelMappings());
        try {
            CvVersionLock::acquire($connection, exclusive: true);
            $created = $this->verifyModelInsertsAndUpdates($mappings);
            $this->verifyAuditGuardrails($created['Customer'], $created['ActivityLog']);
            $this->verifyBatchAudit();
        } finally {
            DB::rollBack();
        }

        $this->assertFalse(DB::table('dbo.Customers')->where('CustomerName', 'BF02 batch left updated')->exists());
    }

    /**
     * @param  array<string, array{class-string<Model>, string}>  $mappings
     * @return array<string, Model>
     */
    private function verifyModelInsertsAndUpdates(array $mappings): array
    {
        $audit = app(AuditService::class);
        $created = [];
        $registration = new AuditContext('verified-registration', timestamp: new DateTimeImmutable('2026-02-01T10:00:00+07:00'));
        $update = new AuditContext('verified-update', 'terminal-verified', new DateTimeImmutable('2026-02-01T11:00:00+07:00'));
        $changes = [
            'User' => ['FullName' => 'Updated fixture'],
            'Customer' => ['CustomerName' => 'Updated customer'],
            'CarModel' => ['CarModelName' => 'Updated model'],
            'MasterCv' => ['IsActive' => false],
            'ImportBatch' => ['Status' => 'READY'],
            'ImportValidation' => ['Message' => 'Updated validation'],
            'Snapshot' => ['SnapshotDate' => '2026-01-03'],
            'SnapshotVersion' => ['RevisionReason' => 'Updated reason'],
            'SnapshotWorksheet' => ['WorksheetOrder' => 2],
            'SnapshotProduct' => ['Family' => 'Updated family'],
            'SnapshotPeriod' => ['EtdPort' => '2026-01-03'],
            'SnapshotOrderDetail' => ['OriginalQty' => '1.235'],
            'VarianceRun' => ['Status' => 'COMPLETED'],
            'VarianceResult' => ['ReviewReason' => 'Updated review'],
            'VarianceDetail' => ['ComparisonStatus' => 'TEST-UPDATED'],
            'ExportRequest' => ['ErrorMessage' => 'Updated report'],
        ];

        foreach ($mappings as $name => [$modelClass]) {
            $record = $audit->runWithContext($registration, fn () => $modelClass::factory()->create([
                'RegisterUser' => 'spoofed-register',
                'RegisterPc' => 'spoofed-device',
                'RegisterDate' => '2020-01-01',
                'UpdateDate' => '2020-01-01',
                'UpdateUser' => 'spoofed-update',
                'UpdatePc' => 'spoofed-update-device',
            ]))->refresh();

            $this->assertSame('verified-registration', $record->RegisterUser, $name);
            $this->assertSame('2026-02-01T03:00:00+00:00', $record->RegisterDate->toIso8601String(), $name);
            $this->assertSame('UTC', $record->RegisterDate->getTimezone()->getName(), $name);
            $this->assertNull($record->RegisterPc, $name);
            $this->assertNull($record->UpdateDate, $name);
            $this->assertNull($record->UpdateUser, $name);
            $this->assertNull($record->UpdatePc, $name);
            foreach (AuditService::COLUMNS as $column) {
                $this->assertFalse($record->isFillable($column), "{$name}.{$column}");
            }

            if ($name === 'CvMapping') {
                $version = $audit->runWithContext($update, fn (): CvVersion => CvVersion::factory()->create());
                $changes[$name] = ['ToVersionId' => $version->Id];
            }

            if (isset($changes[$name])) {
                $audit->runWithContext($update, fn () => $record->forceFill($changes[$name] + [
                    'RegisterUser' => 'spoofed-register-again',
                    'RegisterDate' => '2020-01-01',
                    'RegisterPc' => 'spoofed-device',
                    'UpdateUser' => 'spoofed-update',
                    'UpdateDate' => '2020-01-01',
                    'UpdatePc' => 'spoofed-update-device',
                ])->save());

                $record->refresh();
                $this->assertSame('verified-registration', $record->RegisterUser, $name);
                $this->assertSame('2026-02-01T03:00:00+00:00', $record->RegisterDate->toIso8601String(), $name);
                $this->assertNull($record->RegisterPc, $name);
                $this->assertSame('verified-update', $record->UpdateUser, $name);
                $this->assertSame('2026-02-01T04:00:00+00:00', $record->UpdateDate->toIso8601String(), $name);
                $this->assertSame('terminal-verified', $record->UpdatePc, $name);
            }

            $created[$name] = $record;
        }

        return $created;
    }

    private function verifyAuditGuardrails(Customer $customer, ActivityLog $log): void
    {
        $audit = app(AuditService::class);
        $context = new AuditContext('verified-guardrail', timestamp: new DateTimeImmutable('2026-02-02T00:00:00Z'));
        $oldName = $customer->CustomerName;
        $this->assertWriteRejected(fn () => $customer->fill(['CustomerName' => 'Rejected without actor'])->save(), 'verified audit actor');

        $customer->refresh();
        $this->assertSame($oldName, $customer->CustomerName);
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        try {
            $customer->forceFill(['RegisterUser' => 'spoof', 'UpdateUser' => 'spoof'])->save();
            $this->assertSame([], $connection->getQueryLog());
            $this->assertSame('verified-update', $customer->UpdateUser);

            $audit->runWithContext($context, fn () => $customer->fill(['CustomerName' => 'Verified query count'])->save());
            $this->assertCount(1, $connection->getQueryLog());
            $this->assertStringStartsWith('update ', strtolower($connection->getQueryLog()[0]['query']));
            $connection->flushQueryLog();

            $this->assertWriteRejected(fn () => $audit->runWithContext($context, fn () => $log->forceFill(['Description' => 'Rejected edits'])->save()), 'append-only');
            $this->assertWriteRejected(fn () => $audit->runWithContext($context, fn () => $log->delete()), 'append-only');
            $this->assertWriteRejected(fn () => $customer->increment('Id'), 'atomic counters');
            $this->assertSame([], $connection->getQueryLog());
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertNull($customer->fresh()->UpdatePc);

        $withDevice = $audit->runWithContext(new AuditContext('verified-registration', 'registration-terminal'),
            fn () => Customer::factory()->create());
        $audit->runWithContext($context, fn () => $withDevice->fill(['CustomerName' => 'Updated from unidentified device'])->save());

        $stored = $withDevice->fresh();
        $this->assertSame('registration-terminal', $stored->RegisterPc);
        $this->assertNull($stored->UpdatePc);
    }

    private function verifyBatchAudit(): void
    {
        $audit = app(AuditService::class);
        $insert = new AuditContext('verified-batch-insert', 'batch-terminal', new DateTimeImmutable('2026-02-01T05:00:00Z'));
        $update = new AuditContext('verified-batch-update', timestamp: new DateTimeImmutable('2026-02-01T06:00:00Z'));
        $names = ['BF02 batch left', 'BF02 batch right'];
        $rows = array_map(fn (string $name): array => $audit->insertAttributes($insert, [
            'CustomerName' => $name,
            'UpdateUser' => 'spoof',
        ]), $names);
        DB::table('dbo.Customers')->insert($rows);

        $stored = DB::table('dbo.Customers')->whereIn('CustomerName', $names)->get();
        $this->assertCount(2, $stored);
        foreach ($stored as $row) {
            $this->assertSame('verified-batch-insert', $row->RegisterUser);
            $this->assertSame('batch-terminal', $row->RegisterPc);
            $this->assertNull($row->UpdateUser);
            $this->assertStringStartsWith('2026-02-01 05:00:00', $row->RegisterDate);
        }

        DB::table('dbo.Customers')->where('CustomerName', $names[0])->update($audit->updateAttributes($update, [
            'CustomerName' => 'BF02 batch left updated',
            'RegisterDate' => '2020-01-01',
            'RegisterUser' => 'spoof',
            'RegisterPc' => null,
        ]));
        $updated = DB::table('dbo.Customers')->where('CustomerName', 'BF02 batch left updated')->first();
        $this->assertSame('verified-batch-insert', $updated->RegisterUser);
        $this->assertSame('batch-terminal', $updated->RegisterPc);
        $this->assertStringStartsWith('2026-02-01 05:00:00', $updated->RegisterDate);
        $this->assertSame('verified-batch-update', $updated->UpdateUser);
        $this->assertStringStartsWith('2026-02-01 06:00:00', $updated->UpdateDate);
        $this->assertNull($updated->UpdatePc);

        try {
            DB::transaction(function () use ($audit, $insert): void {
                DB::table('dbo.Customers')->insert($audit->insertAttributes($insert, ['CustomerName' => 'BF02 rolled back']));

                throw new RuntimeException('rollback test');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback test', $exception->getMessage());
        }
        $this->assertFalse(DB::table('dbo.Customers')->where('CustomerName', 'BF02 rolled back')->exists());
    }

    private function assertWriteRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('Expected guarded write to fail.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
