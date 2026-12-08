<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array TABLES = [
        'Customers',
        'CarModels',
        'ImportBatches',
        'ImportValidations',
        'Snapshots',
        'SnapshotVersions',
        'SnapshotWorksheets',
        'SnapshotProducts',
        'SnapshotPeriods',
        'SnapshotOrderDetails',
        'VarianceRuns',
        'VarianceResults',
        'VarianceDetails',
        'ExportRequests',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $populatedTables = [];

        // Hold the emptiness checks through the SQL Server migration transaction.
        foreach (self::TABLES as $table) {
            $totalRows = (int) DB::scalar("SELECT COUNT_BIG(*) FROM [dbo].[{$table}] WITH (TABLOCKX, HOLDLOCK)");

            if ($totalRows > 0) {
                $populatedTables[] = "{$table} ({$totalRows})";
            }
        }

        if ($populatedTables !== []) {
            throw new RuntimeException('A verified actor backfill is required for: '.implode(', ', $populatedTables));
        }

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE [dbo].[{$table}] ADD [User] VARCHAR(50) NOT NULL, [Role] VARCHAR(20) NULL");
            DB::statement(<<<SQL
                ALTER TABLE [dbo].[{$table}] WITH CHECK ADD CONSTRAINT [CK_{$table}_Role]
                    CHECK ([Role] IS NULL OR ([Role] COLLATE Latin1_General_100_BIN2_UTF8 IN ('Admin', 'Staff')
                        AND DATALENGTH([Role]) = 5))
                SQL);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement("ALTER TABLE [dbo].[{$table}] DROP CONSTRAINT [CK_{$table}_Role]");
            DB::statement("ALTER TABLE [dbo].[{$table}] DROP COLUMN [User], [Role]");
        }
    }
};
