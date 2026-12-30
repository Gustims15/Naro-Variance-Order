<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TABLES = [
        'Users', 'CarMakers', 'CarModels', 'Snapshots', 'ImportBatches', 'ImportValidations',
        'SnapshotVersions', 'SnapshotWorksheets', 'SnapshotProducts', 'SnapshotPeriods',
        'SnapshotOrderDetails', 'VarianceRuns', 'VarianceResults', 'VarianceDetails',
        'ExportRequests', 'ActivityLogs', 'MasterCvs', 'CvMappings', 'CvVersions',
        'SnapshotCvBindingChanges',
    ];

    public function up(): void
    {
        $this->replaceDefaults('getutcdate', 'getdate');
    }

    public function down(): void
    {
        $this->replaceDefaults('getdate', 'getutcdate');
    }

    private function replaceDefaults(string $from, string $to): void
    {
        if (DB::connection()->getDriverName() !== 'sqlsrv') {
            throw new RuntimeException('Business timestamp defaults require SQL Server.');
        }

        DB::transaction(function () use ($from, $to): void {
            // GETDATE follows the server clock, not Laravel's configured timezone.
            if ($to === 'getdate' && (int) DB::selectOne('SELECT DATEPART(TZOFFSET, SYSDATETIMEOFFSET()) AS OffsetMinutes')->OffsetMinutes !== 420) {
                throw new RuntimeException('SQL Server must use WIB (UTC+07:00) before enabling GETDATE defaults.');
            }

            $placeholders = implode(', ', array_fill(0, count(self::TABLES), '?'));
            $columns = DB::select("SELECT t.name AS TableName, ty.name AS TypeName,
                    dc.name AS ConstraintName, dc.definition AS Definition
                FROM sys.tables t
                JOIN sys.schemas s ON s.schema_id = t.schema_id
                JOIN sys.columns c ON c.object_id = t.object_id AND c.name = 'RegisterDate'
                JOIN sys.types ty ON ty.user_type_id = c.user_type_id
                LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id
                WHERE s.name = 'dbo' AND t.name IN ({$placeholders})", self::TABLES);

            if (count($columns) !== count(self::TABLES)) {
                throw new RuntimeException('Unexpected business table inventory; no timestamp defaults were changed.');
            }
            // Preflight the entire inventory before executing any DDL.
            foreach ($columns as $column) {
                $definition = strtolower(preg_replace('/[\s()]+/', '', $column->Definition ?? ''));
                if ($column->TypeName !== 'datetime' || $column->ConstraintName === null || ! in_array($definition, [$from, $to], true)) {
                    throw new RuntimeException('Unexpected RegisterDate definition on '.$column->TableName.'.');
                }
            }

            $quote = static fn (string $name): string => '['.str_replace(']', ']]', $name).']';
            foreach ($columns as $column) {
                if (strtolower(preg_replace('/[\s()]+/', '', $column->Definition)) === $to) {
                    continue;
                }
                $table = '[dbo].'.$quote($column->TableName);
                $constraint = $quote($column->ConstraintName);
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} DEFAULT (".strtoupper($to)."()) FOR [RegisterDate]");
            }
        });
    }
};
