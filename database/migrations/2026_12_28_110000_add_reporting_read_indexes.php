<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX IX_VarianceDetails_ComparableDate
            ON dbo.VarianceDetails (SrIssueDate, VarianceResultId)
            INCLUDE (PreviousOrderDetailId, LatestOrderDetailId, VarianceQty, ComparisonStatus)
            WHERE VarianceQty IS NOT NULL
            SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX IX_SnapshotOrderDetails_PeriodProducts
            ON dbo.SnapshotOrderDetails (SnapshotPeriodId, SnapshotWorksheetId, SnapshotProductId)
            INCLUDE (OriginalQty, OriginalCum)
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IX_SnapshotOrderDetails_PeriodProducts ON dbo.SnapshotOrderDetails');
        DB::statement('DROP INDEX IX_VarianceDetails_ComparableDate ON dbo.VarianceDetails');
    }
};
