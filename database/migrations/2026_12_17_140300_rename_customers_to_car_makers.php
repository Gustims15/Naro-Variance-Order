<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RELATED = ['CarModels', 'ExportRequests', 'ImportBatches', 'Snapshots', 'SnapshotVersions'];

    public function up(): void
    {
        $this->rename('Customer', 'CarMaker');
    }

    public function down(): void
    {
        $this->rename('CarMaker', 'Customer');
    }

    private function rename(string $from, string $to): void
    {
        if (DB::connection()->getDriverName() !== 'sqlsrv') {
            throw new RuntimeException('This migration requires SQL Server.');
        }

        DB::transaction(function () use ($from, $to): void {
            $master = $from.'s';
            $target = $to.'s';
            $column = $from.'Id';
            $targetColumn = $to.'Id';
            $check = 'CK_ImportBatches_TargetSnapshot'.$from;
            $targetCheck = 'CK_ImportBatches_TargetSnapshot'.$to;
            $tables = [$master, ...self::RELATED];

            // A deployment must be quiescent; do not delete or cancel queued work here.
            if (DB::table('dbo.jobs')->exists()
                || DB::table('dbo.ImportBatches')->whereIn('Status', ['QUEUED', 'PROCESSING', 'READY', 'COMMITTING'])->exists()
                || DB::table('dbo.ExportRequests')->whereIn('Status', ['QUEUED', 'PENDING', 'PROCESSING'])->exists()
                || DB::table('dbo.VarianceRuns')->whereIn('Status', ['PENDING', 'PROCESSING'])->exists()) {
                throw new RuntimeException('Finish or cancel active imports/exports/variance through the application before renaming.');
            }

            // Fail before touching schema if the source or target differs from the audited structure.
            if (DB::selectOne('SELECT OBJECT_ID(?, ?) AS Id', ['dbo.'.$target, 'U'])->Id !== null) {
                throw new RuntimeException('The target table already exists.');
            }
            foreach ($tables as $table) {
                $old = $table === $master ? $from.'Name' : $column;
                $new = $table === $master ? $to.'Name' : $targetColumn;
                $state = DB::selectOne('SELECT COL_LENGTH(?, ?) AS OldLength, COL_LENGTH(?, ?) AS NewLength',
                    ['dbo.'.$table, $old, 'dbo.'.$table, $new]);
                if ($state->OldLength === null || $state->NewLength !== null) {
                    throw new RuntimeException('Unexpected rename source or destination: '.$table.'.'.$old);
                }
            }

            // SQL modules and filtered-index predicates are not safe to rewrite blindly.
            if (DB::selectOne('SELECT TOP (1) object_id FROM sys.sql_modules WHERE definition LIKE ?', ['%'.$from.'%']) !== null
                || DB::selectOne('SELECT TOP (1) object_id FROM sys.indexes WHERE filter_definition LIKE ?', ['%'.$from.'%']) !== null) {
                throw new RuntimeException('Review dependent SQL modules or filtered indexes before renaming.');
            }

            // The original migration defines this one check containing the renamed column.
            // Recreate its exact condition, rather than leaving a stale definition.
            $checks = DB::select('SELECT name, definition, is_disabled, is_not_trusted, is_not_for_replication
                FROM sys.check_constraints WHERE definition LIKE ?', ['%'.$column.'%']);
            $expected = 'targetsnapshotidisnullor'.strtolower($column).'isnotnull';
            if (count($checks) !== 1
                || $checks[0]->name !== $check
                || strtolower(preg_replace('/[\s\[\]()]+/', '', $checks[0]->definition)) !== $expected
                || (bool) $checks[0]->is_disabled || (bool) $checks[0]->is_not_trusted
                || (bool) $checks[0]->is_not_for_replication) {
                throw new RuntimeException('Unexpected check constraint definition or trust state; no schema changes made.');
            }

            // Capture constraint names and standalone index names first. Renaming PK/UQ
            // constraints also renames their backing indexes; never rename them twice.
            $constraints = [];
            $indexes = [];
            foreach ($tables as $table) {
                foreach (DB::select("SELECT name FROM sys.objects WHERE parent_object_id = OBJECT_ID(?) AND type IN ('PK','UQ','F','C','D')",
                    ['dbo.'.$table]) as $item) {
                    if ($item->name !== $check && str_contains($item->name, $from)) {
                        $constraints[] = $item->name;
                    }
                }
                foreach (DB::select('SELECT name FROM sys.indexes WHERE object_id = OBJECT_ID(?) AND name IS NOT NULL AND is_primary_key = 0 AND is_unique_constraint = 0',
                    ['dbo.'.$table]) as $item) {
                    if (str_contains($item->name, $from)) {
                        $indexes[] = [$table, $item->name];
                    }
                }
            }

            DB::statement('ALTER TABLE [dbo].[ImportBatches] DROP CONSTRAINT '.$this->identifier($check));

            $this->renameObject('dbo.'.$this->identifier($master).'.'.$this->identifier($from.'Name'), $to.'Name', 'COLUMN');
            foreach (self::RELATED as $table) {
                $this->renameObject('dbo.'.$this->identifier($table).'.'.$this->identifier($column), $targetColumn, 'COLUMN');
            }
            foreach ($constraints as $name) {
                $this->renameObject('dbo.'.$this->identifier($name), str_replace($from, $to, $name), 'OBJECT');
            }
            foreach ($indexes as [$table, $name]) {
                $this->renameObject('dbo.'.$this->identifier($table).'.'.$this->identifier($name), str_replace($from, $to, $name), 'INDEX');
            }
            $this->renameObject('dbo.'.$this->identifier($master), $target, 'OBJECT');

            DB::statement('ALTER TABLE [dbo].[ImportBatches] WITH CHECK ADD CONSTRAINT '
                .$this->identifier($targetCheck).' CHECK ([TargetSnapshotId] IS NULL OR '
                .$this->identifier($targetColumn).' IS NOT NULL)');
        });
    }

    private function renameObject(string $object, string $name, string $type): void
    {
        DB::statement('EXEC sys.sp_rename @objname = ?, @newname = ?, @objtype = ?', [$object, $name, $type]);
    }

    private function identifier(string $name): string
    {
        return '['.str_replace(']', ']]', $name).']';
    }
};
