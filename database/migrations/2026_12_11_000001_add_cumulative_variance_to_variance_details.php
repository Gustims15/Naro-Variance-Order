<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] ADD [VarianceCum] decimal(19,3) NULL');
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] DROP CONSTRAINT [CK_VarianceDetails_VarianceQtyReferences]');
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] ALTER COLUMN [VarianceQty] decimal(19,3) NULL');
        DB::statement('ALTER TABLE [dbo].[VarianceResults] DROP CONSTRAINT [CK_VarianceResults_NonnegativeTotals]');
        foreach (['PreviousTotalQty', 'LatestTotalQty', 'TotalIncrease', 'TotalDecrease', 'NetVariance'] as $column) {
            DB::statement("ALTER TABLE [dbo].[VarianceResults] ALTER COLUMN [$column] decimal(38,3) NULL");
        }
        $this->restoreTotalsConstraint();
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceDetails] ADD
                CONSTRAINT [CK_VarianceDetails_VarianceCumReferences]
                    CHECK ([VarianceCum] IS NULL OR ([PreviousOrderDetailId] IS NOT NULL AND [LatestOrderDetailId] IS NOT NULL)),
                CONSTRAINT [CK_VarianceDetails_VarianceQtyReferences]
                    CHECK ([VarianceQty] IS NULL
                        OR ([PreviousOrderDetailId] IS NOT NULL AND [LatestOrderDetailId] IS NOT NULL)
                        OR ([PreviousOrderDetailId] IS NULL AND [LatestOrderDetailId] IS NOT NULL
                            AND [ComparisonStatus] COLLATE Latin1_General_100_BIN2_UTF8 = 'NEW_ORDER'
                            AND DATALENGTH([ComparisonStatus]) = 9))
            SQL);
    }

    public function down(): void
    {
        if (DB::table('dbo.VarianceResults')->exists()) {
            throw new RuntimeException('Cannot roll back variance precision and baseline rules while results exist.');
        }
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] DROP CONSTRAINT [CK_VarianceDetails_VarianceQtyReferences]');
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] DROP CONSTRAINT [CK_VarianceDetails_VarianceCumReferences]');
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] DROP COLUMN [VarianceCum]');
        DB::statement('ALTER TABLE [dbo].[VarianceDetails] ALTER COLUMN [VarianceQty] decimal(18,3) NULL');
        DB::statement('ALTER TABLE [dbo].[VarianceResults] DROP CONSTRAINT [CK_VarianceResults_NonnegativeTotals]');
        foreach (['PreviousTotalQty', 'LatestTotalQty', 'TotalIncrease', 'TotalDecrease', 'NetVariance'] as $column) {
            DB::statement("ALTER TABLE [dbo].[VarianceResults] ALTER COLUMN [$column] decimal(18,3) NULL");
        }
        $this->restoreTotalsConstraint();
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceDetails] ADD CONSTRAINT [CK_VarianceDetails_VarianceQtyReferences]
                CHECK ([VarianceQty] IS NULL OR ([PreviousOrderDetailId] IS NOT NULL AND [LatestOrderDetailId] IS NOT NULL))
            SQL);
    }

    private function restoreTotalsConstraint(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceResults] ADD CONSTRAINT [CK_VarianceResults_NonnegativeTotals]
                CHECK ([TotalIncrease] >= 0 AND [TotalDecrease] >= 0 AND [ComparedPeriods] >= 0)
            SQL);
    }
};
