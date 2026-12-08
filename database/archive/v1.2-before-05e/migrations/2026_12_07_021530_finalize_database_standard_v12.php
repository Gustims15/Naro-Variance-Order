<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array COLUMN_REMOVALS = [
        'Customers', 'CarModels', 'MasterCvs', 'CvMappings', 'ImportBatches',
        'ImportValidations', 'Snapshots', 'SnapshotVersions', 'SnapshotWorksheets',
        'SnapshotProducts', 'SnapshotPeriods', 'SnapshotOrderDetails', 'VarianceRuns',
        'VarianceResults', 'VarianceDetails', 'ExportRequests',
    ];

    private const array REBUILT_TABLES = ['Users', 'ActivityLogs'];

    public function up(): void
    {
        DB::transaction(function (): void {
            $this->verifyBaseline();

            $foreignKeys = DB::select(<<<'SQL'
                SELECT f.name, OBJECT_NAME(f.parent_object_id) AS source_table, COL_NAME(k.parent_object_id, k.parent_column_id) AS source_column
                FROM sys.foreign_keys f
                JOIN sys.foreign_key_columns k ON k.constraint_object_id = f.object_id
                WHERE f.referenced_object_id = OBJECT_ID('dbo.Users')
                    AND f.delete_referential_action = 0 AND f.update_referential_action = 0
                    AND f.is_disabled = 0 AND f.is_not_trusted = 0 AND f.is_not_for_replication = 0
                    AND COL_NAME(k.referenced_object_id, k.referenced_column_id) = 'Id'
                ORDER BY f.name
                SQL);
            $touchingForeignKeys = (int) DB::scalar(<<<'SQL'
                SELECT COUNT(*) FROM sys.foreign_keys
                WHERE parent_object_id IN (OBJECT_ID('dbo.Users'), OBJECT_ID('dbo.ActivityLogs'))
                   OR referenced_object_id IN (OBJECT_ID('dbo.Users'), OBJECT_ID('dbo.ActivityLogs'))
                SQL);
            if ($touchingForeignKeys !== 3
                || array_column($foreignKeys, 'name') !== ['FK_ActivityLogs_Users', 'FK_ExportRequests_Users', 'FK_ImportBatches_Users']
                || array_unique(array_column($foreignKeys, 'source_column')) !== ['UserId']) {
                throw new RuntimeException('Unexpected Users foreign keys.');
            }

            $tables = [];
            foreach (self::REBUILT_TABLES as $table) {
                $tables[$table] = $this->reconstructionStatements($table);
            }

            foreach ($foreignKeys as $foreignKey) {
                DB::statement('ALTER TABLE [dbo].'.$this->identifier($foreignKey->source_table)
                    .' DROP CONSTRAINT '.$this->identifier($foreignKey->name));
            }

            foreach (self::COLUMN_REMOVALS as $table) {
                DB::statement("ALTER TABLE [dbo].[{$table}] DROP CONSTRAINT [CK_{$table}_Role]");
                DB::statement("ALTER TABLE [dbo].[{$table}] DROP COLUMN [User], [Role]");
            }

            foreach ($tables as $table => $statements) {
                DB::statement("DROP TABLE [dbo].[{$table}]");
                foreach ($statements as $statement) {
                    DB::statement($statement);
                }
            }

            foreach ($foreignKeys as $foreignKey) {
                DB::statement('ALTER TABLE [dbo].'.$this->identifier($foreignKey->source_table)
                    .' WITH CHECK ADD CONSTRAINT '.$this->identifier($foreignKey->name)
                    .' FOREIGN KEY ([UserId]) REFERENCES [dbo].[Users] ([Id]) ON DELETE NO ACTION ON UPDATE NO ACTION');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the verified pre-V1.2 backup to recover the dropped actor columns and original default metadata.');
    }

    private function verifyBaseline(): void
    {
        $targets = [...self::COLUMN_REMOVALS, ...self::REBUILT_TABLES];
        $tables = DB::select(<<<'SQL'
            SELECT t.name
            FROM sys.tables t
            WHERE t.schema_id = SCHEMA_ID('dbo') AND t.name NOT IN ('jobs', 'failed_jobs', 'migrations')
            SQL);
        $names = array_column($tables, 'name');
        if (count($names) !== count($targets) || array_diff($names, $targets) !== []) {
            throw new RuntimeException('Unexpected business tables in the V1.1 baseline.');
        }

        foreach ([...$targets, 'jobs', 'failed_jobs'] as $table) {
            if ((int) DB::scalar("SELECT COUNT_BIG(*) FROM [dbo].[{$table}] WITH (TABLOCKX, HOLDLOCK)") !== 0) {
                throw new RuntimeException("Table {$table} must be empty for the V1.2 migration.");
            }
        }

        if ((int) DB::scalar(<<<'SQL'
            SELECT
                (SELECT COUNT(*) FROM sys.triggers WHERE is_ms_shipped = 0) +
                (SELECT COUNT(*) FROM sys.extended_properties) +
                (SELECT COUNT(*) FROM sys.database_permissions p JOIN sys.tables t ON t.object_id = p.major_id WHERE p.class = 1) +
                (SELECT COUNT(*) FROM sys.tables WHERE principal_id IS NOT NULL OR temporal_type <> 0 OR is_memory_optimized = 1
                    OR is_tracked_by_cdc = 1 OR is_replicated = 1 OR is_merge_published = 1 OR is_filetable = 1) +
                (SELECT COUNT(*) FROM sys.sql_expression_dependencies d JOIN sys.objects o ON o.object_id = d.referencing_id
                    WHERE o.is_ms_shipped = 0 AND o.type NOT IN ('C', 'D', 'F', 'PK', 'UQ')
                    AND (o.type <> 'U' OR d.referenced_id IS NULL OR d.referenced_id <> d.referencing_id)) +
                (SELECT COUNT(*) FROM sys.identity_columns WHERE object_id IN (OBJECT_ID('dbo.Users'), OBJECT_ID('dbo.ActivityLogs'))
                    AND (last_value IS NOT NULL OR is_not_for_replication = 1))
            SQL) !== 0) {
            throw new RuntimeException('Unexpected dependencies, permissions, table features or identity state. Review before rebuilding.');
        }

        foreach (self::COLUMN_REMOVALS as $table) {
            $columns = DB::select(<<<'SQL'
                SELECT name, column_id
                FROM sys.columns
                WHERE object_id = OBJECT_ID(?) AND name NOT IN ('User', 'Role')
                ORDER BY column_id
                SQL, ["dbo.{$table}"]);
            $names = array_column($columns, 'name');
            if (($names[0] ?? null) !== 'Id' || array_slice($names, -6) !== [
                'RegisterDate', 'RegisterUser', 'RegisterPc', 'UpdateDate', 'UpdateUser', 'UpdatePc',
            ]) {
                throw new RuntimeException("Unexpected post-removal column order for {$table}.");
            }
        }
    }

    /** @return list<string> */
    private function reconstructionStatements(string $table): array
    {
        $object = "dbo.{$table}";
        $columns = DB::select(<<<'SQL'
            SELECT c.name, TYPE_NAME(c.user_type_id) AS data_type, c.max_length, c.is_nullable, c.collation_name,
                d.name AS default_name, d.definition AS default_definition,
                CONVERT(int, i.seed_value) AS identity_seed, CONVERT(int, i.increment_value) AS identity_increment
            FROM sys.columns c
            LEFT JOIN sys.default_constraints d ON d.object_id = c.default_object_id
            LEFT JOIN sys.identity_columns i ON i.object_id = c.object_id AND i.column_id = c.column_id
            WHERE c.object_id = OBJECT_ID(?)
            ORDER BY CASE c.name WHEN 'Id' THEN 0 WHEN 'User' THEN 1 WHEN 'Role' THEN 2 ELSE 3 END, c.column_id
            SQL, [$object]);
        $definitions = [];
        foreach ($columns as $column) {
            $definition = $this->identifier($column->name).' ';
            $definition .= match ($column->data_type) {
                'int', 'bit', 'datetime' => $column->data_type,
                'varchar' => 'varchar('.((int) $column->max_length === -1 ? 'max' : (int) $column->max_length).')',
                default => throw new RuntimeException("Unsupported column type on {$table}."),
            };
            if ($column->collation_name !== null) {
                if (! preg_match('/\A[A-Za-z0-9_]+\z/', $column->collation_name)) {
                    throw new RuntimeException("Unsupported collation name on {$table}.");
                }
                $definition .= ' COLLATE '.$column->collation_name;
            }
            if ($column->identity_seed !== null) {
                $definition .= ' IDENTITY('.(int) $column->identity_seed.','.(int) $column->identity_increment.')';
            }
            $definition .= $column->is_nullable ? ' NULL' : ' NOT NULL';
            if ($column->default_name !== null) {
                $definition .= ' CONSTRAINT '.$this->identifier($column->default_name).' DEFAULT '.$column->default_definition;
            }
            $definitions[] = $definition;
        }
        $statements = ["CREATE TABLE [dbo].[{$table}] (".implode(', ', $definitions).') ON [PRIMARY]'];

        $indexes = DB::select(<<<'SQL'
            SELECT i.name, i.is_primary_key, i.is_unique, i.type_desc,
                STRING_AGG(CONVERT(nvarchar(max), QUOTENAME(c.name) + CASE k.is_descending_key WHEN 1 THEN ' DESC' ELSE ' ASC' END), ', ')
                    WITHIN GROUP (ORDER BY k.key_ordinal) AS index_keys
            FROM sys.indexes i
            JOIN sys.index_columns k ON k.object_id = i.object_id AND k.index_id = i.index_id
            JOIN sys.columns c ON c.object_id = k.object_id AND c.column_id = k.column_id
            WHERE i.object_id = OBJECT_ID(?) AND i.type IN (1, 2) AND i.is_unique_constraint = 0
                AND i.has_filter = 0 AND i.is_disabled = 0 AND i.is_hypothetical = 0
                AND i.fill_factor = 0 AND i.is_padded = 0 AND i.ignore_dup_key = 0
                AND i.allow_row_locks = 1 AND i.allow_page_locks = 1 AND i.optimize_for_sequential_key = 0
                AND NOT EXISTS (SELECT 1 FROM sys.index_columns x WHERE x.object_id = i.object_id
                    AND x.index_id = i.index_id AND x.is_included_column = 1)
                AND i.data_space_id = FILEGROUP_ID('PRIMARY')
                AND NOT EXISTS (SELECT 1 FROM sys.partitions p WHERE p.object_id = i.object_id
                    AND p.index_id = i.index_id AND p.data_compression <> 0)
            GROUP BY i.index_id, i.name, i.is_primary_key, i.is_unique, i.type_desc
            ORDER BY i.index_id
            SQL, [$object]);
        $indexCount = (int) DB::scalar('SELECT COUNT(*) FROM sys.indexes WHERE object_id = OBJECT_ID(?)', [$object]);
        if (count($indexes) !== $indexCount || $indexCount !== ($table === 'Users' ? 3 : 2)) {
            throw new RuntimeException("Unexpected index metadata on {$table}.");
        }
        foreach ($indexes as $index) {
            $name = $this->identifier($index->name);
            $statements[] = $index->is_primary_key
                ? "ALTER TABLE [dbo].[{$table}] ADD CONSTRAINT {$name} PRIMARY KEY {$index->type_desc} ({$index->index_keys}) ON [PRIMARY]"
                : 'CREATE '.($index->is_unique ? 'UNIQUE ' : '')."{$index->type_desc} INDEX {$name} ON [dbo].[{$table}] ({$index->index_keys}) ON [PRIMARY]";
        }

        $checks = DB::select(<<<'SQL'
            SELECT name, definition
            FROM sys.check_constraints
            WHERE parent_object_id = OBJECT_ID(?) AND is_disabled = 0 AND is_not_trusted = 0
                AND is_not_for_replication = 0 AND is_system_named = 0
            ORDER BY name
            SQL, [$object]);
        $checkCount = (int) DB::scalar('SELECT COUNT(*) FROM sys.check_constraints WHERE parent_object_id = OBJECT_ID(?)', [$object]);
        if (count($checks) !== $checkCount || $checkCount !== ($table === 'Users' ? 1 : 3)) {
            throw new RuntimeException("Unexpected CHECK metadata on {$table}.");
        }
        foreach ($checks as $check) {
            $statements[] = "ALTER TABLE [dbo].[{$table}] WITH CHECK ADD CONSTRAINT "
                .$this->identifier($check->name).' CHECK '.$check->definition;
        }

        return $statements;
    }

    private function identifier(string $name): string
    {
        return '['.str_replace(']', ']]', $name).']';
    }
};
