<?php

use App\Models\Concerns\HasBusinessColumns;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();

function verifyTimestamp(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

class BusinessTimestampAuditRow extends Model
{
    use HasBusinessColumns;

    protected $guarded = [];

    public bool $appendOnly = false;

    protected function isAppendOnly(): bool
    {
        return $this->appendOnly;
    }
}

function exerciseBusinessWrites(string $connection, string $table): void
{
    $audit = app(AuditService::class);
    $make = fn () => (new BusinessTimestampAuditRow)->setConnection($connection)->setTable($table);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-28 23:59:50', AuditContext::TIMEZONE));
    $context = new AuditContext('Timestamp audit', 'test-device');
    try {
        $audit->runWithContext($context, function () use ($make, $context, $audit, $connection, $table): void {
            $row = $make()->forceFill(['Value' => 'insert', 'RegisterDate' => '2000-01-01', 'UpdateDate' => '2000-01-01']);
            $row->saveOrFail();
            $row->refresh();
            $registered = $row->getRawOriginal('RegisterDate');
            verifyTimestamp($row->RegisterDate->format('Y-m-d H:i:s') === '2026-12-28 23:59:50', 'Insert did not store WIB');
            verifyTimestamp($row->UpdateDate === null, 'Insert unexpectedly set UpdateDate');

            // Reuse the same operation context across midnight: update must use the current clock.
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 00:00:10', AuditContext::TIMEZONE));
            $row->forceFill(['Value' => 'updated', 'RegisterDate' => '1999-01-01', 'RegisterUser' => 'spoofed']);
            $row->saveOrFail();
            $row->refresh();
            verifyTimestamp($row->getRawOriginal('RegisterDate') === $registered, 'Update modified RegisterDate');
            verifyTimestamp($row->RegisterUser === 'Timestamp audit', 'Update modified RegisterUser');
            verifyTimestamp($row->UpdateDate->format('Y-m-d H:i:s') === '2026-12-29 00:00:10', 'Update used the stale operation clock');
            verifyTimestamp($row->UpdateUser === 'Timestamp audit' && $row->UpdatePc === 'test-device', 'Update audit identity changed');

            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-29 00:01:00', AuditContext::TIMEZONE));
            $row->forceFill(['RegisterDate' => '1998-01-01', 'UpdateDate' => '1998-01-01'])->saveOrFail();
            $row->refresh();
            verifyTimestamp($row->getRawOriginal('RegisterDate') === $registered && $row->UpdateDate->format('H:i:s') === '00:00:10', 'No-op save changed audit columns');

            $attributes = $audit->updateAttributes($context, ['Value' => 'bulk update', 'RegisterDate' => '1997-01-01']);
            verifyTimestamp(! array_key_exists('RegisterDate', $attributes), 'Bulk update accepts RegisterDate overrides');
            DB::connection($connection)->table($table)->where('Id', $row->Id)->update($attributes);
            $row->refresh();
            verifyTimestamp($row->getRawOriginal('RegisterDate') === $registered && $row->UpdateDate->format('H:i:s') === '00:01:00', 'Bulk update audit timestamps are incorrect');

            $row->appendOnly = true;
            $row->Value = 'forbidden';
            try {
                $row->saveOrFail();
                throw new RuntimeException('Append-only guard was bypassed');
            } catch (LogicException $exception) {
                verifyTimestamp($exception->getMessage() === 'This record is append-only.', 'Unexpected append-only failure');
            }

            // Historical wall-clock values must not be shifted even when the row is updated.
            $historical = $audit->insertAttributes($context, ['Value' => 'historical fixture']);
            $historical['RegisterDate'] = '2025-01-01T01:02:03.000';
            $id = DB::connection($connection)->table($table)->insertGetId($historical, 'Id');
            $old = $make()->findOrFail($id);
            $before = $old->getRawOriginal('RegisterDate');
            $old->Value = 'updated historical fixture';
            $old->saveOrFail();
            $old->refresh();
            verifyTimestamp($old->getRawOriginal('RegisterDate') === $before, 'Historical registration was converted');
        });
    } finally {
        CarbonImmutable::setTestNow();
    }
}

verifyTimestamp(config('app.timezone') === AuditContext::TIMEZONE, 'Application timezone must be Asia/Jakarta');
$explicit = new AuditContext('Test', timestamp: new DateTimeImmutable('2026-12-28T18:15:00+00:00'));
verifyTimestamp($explicit->writeTimestamp()->format('Y-m-d H:i:sP') === '2026-12-29 01:15:00+07:00', 'Explicit timestamp is not normalized to WIB');

if (! in_array('--sqlsrv', $argv, true)) {
    config(['database.connections.timestamp_audit' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::connection('timestamp_audit')->statement('CREATE TABLE TimestampAudit (
        Id INTEGER PRIMARY KEY AUTOINCREMENT, Value varchar(100),
        RegisterDate DATETIME NOT NULL, RegisterUser varchar(128), RegisterPc varchar(253),
        UpdateDate DATETIME NULL, UpdateUser varchar(128), UpdatePc varchar(253))');
    exerciseBusinessWrites('timestamp_audit', 'TimestampAudit');
    DB::purge('timestamp_audit');
    echo "PASS: WIB inserts, current-clock updates, immutable registration, no-op saves, bulk writes, append-only guard, historical preservation (isolated SQLite).\n";
    exit(0);
}

// SQL Server integration: all writes are to a session-local temporary table.
// The real migration is exercised only inside an outer transaction that always rolls back.
$connection = DB::connection();
verifyTimestamp($connection->getDriverName() === 'sqlsrv', 'SQL Server is required for --sqlsrv');
$catalog = static fn () => DB::select("SELECT t.name AS TableName, c.name AS ColumnName, ty.name AS TypeName,
        c.max_length AS MaxLength, c.is_nullable AS IsNullable, dc.name AS ConstraintName, dc.definition AS Definition
    FROM sys.tables t JOIN sys.schemas s ON s.schema_id=t.schema_id
    JOIN sys.columns c ON c.object_id=t.object_id JOIN sys.types ty ON ty.user_type_id=c.user_type_id
    LEFT JOIN sys.default_constraints dc ON dc.object_id=c.default_object_id
    WHERE s.name='dbo' AND c.name IN ('RegisterDate','UpdateDate') ORDER BY t.name,c.name");
$before = $catalog();
$migration = require __DIR__.'/../database/migrations/2026_12_28_100000_use_wib_business_registration_defaults.php';
$connection->beginTransaction();
try {
    $migration->up();
    $after = $catalog();
    $defaults = 0;
    foreach ($after as $i => $column) {
        verifyTimestamp($column->TypeName === 'datetime', 'DATETIME type changed');
        $expected = clone $before[$i];
        if ($column->ColumnName === 'RegisterDate' && $column->ConstraintName !== null) {
            verifyTimestamp(strtolower(preg_replace('/[\s()]+/', '', $column->Definition)) === 'getdate', 'UTC registration default remains');
            $expected->Definition = $column->Definition;
            $defaults++;
        }
        verifyTimestamp($column == $expected, 'Column structure or constraint name changed');
    }
    verifyTimestamp($defaults === 20, 'Unexpected default count');
    $migration->up(); // Repeat is safe and makes no additional changes.

    DB::unprepared('CREATE TABLE #BusinessTimestampAudit (
        Id int IDENTITY PRIMARY KEY, Value varchar(100),
        RegisterDate datetime NOT NULL DEFAULT GETDATE(), RegisterUser varchar(128), RegisterPc varchar(253),
        UpdateDate datetime NULL, UpdateUser varchar(128), UpdatePc varchar(253))');
    DB::table('#BusinessTimestampAudit')->insert(['Value' => 'database default']);
    $default = DB::selectOne('SELECT TOP (1) DATEDIFF(second, RegisterDate, GETDATE()) AS AgeSeconds, UpdateDate FROM #BusinessTimestampAudit');
    verifyTimestamp(abs((int) $default->AgeSeconds) <= 2 && $default->UpdateDate === null, 'SQL default insert is not current server time');
    exerciseBusinessWrites($connection->getName(), '#BusinessTimestampAudit');

    $migration->down();
    foreach ($catalog() as $column) {
        if ($column->ColumnName === 'RegisterDate' && $column->ConstraintName !== null) {
            verifyTimestamp(strtolower(preg_replace('/[\s()]+/', '', $column->Definition)) === 'getutcdate', 'Down migration did not restore UTC default');
        }
    }
} finally {
    $connection->rollBack();
    CarbonImmutable::setTestNow();
}
verifyTimestamp($catalog() == $before, 'Rollback did not restore original catalog');
echo "PASS: 20 SQL Server defaults, DATETIME/constraint preservation, up/down, default insert and audited inserts/updates. Transaction rolled back; no business rows modified.\n";
