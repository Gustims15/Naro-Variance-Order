<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dbo.VarianceResults', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('VarianceRunId');
            $table->integer('PreviousProductId')->nullable();
            $table->integer('LatestProductId')->nullable();
            $table->rawColumn('Classification', 'varchar(20)');
            $table->decimal('PreviousTotalQty', 18, 3)->nullable();
            $table->decimal('LatestTotalQty', 18, 3)->nullable();
            $table->decimal('TotalIncrease', 18, 3)->nullable();
            $table->decimal('TotalDecrease', 18, 3)->nullable();
            $table->decimal('NetVariance', 18, 3)->nullable();
            $table->integer('ComparedPeriods')->default(0);
            $table->rawColumn('ReviewReason', 'varchar(500)')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_VarianceResults');
            $table->index(['VarianceRunId', 'Classification'], 'IX_VarianceResults_Run_Classification');

            $table->foreign('VarianceRunId', 'FK_VarianceResults_VarianceRuns')
                ->references('Id')
                ->on('dbo.VarianceRuns')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('PreviousProductId', 'FK_VarianceResults_PreviousProduct')
                ->references('Id')
                ->on('dbo.SnapshotProducts')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('LatestProductId', 'FK_VarianceResults_LatestProduct')
                ->references('Id')
                ->on('dbo.SnapshotProducts')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceResults] ADD
                CONSTRAINT [CK_VarianceResults_Classification]
                    CHECK ([Classification] COLLATE Latin1_General_100_BIN2_UTF8 IN ('BASELINE', 'INCREASED', 'DECREASED', 'MIXED', 'UNCHANGED', 'NEW_ORDER', 'RETAIN', 'NEEDS_REVIEW')
                        AND DATALENGTH([Classification]) = LEN([Classification])),
                CONSTRAINT [CK_VarianceResults_ProductReference]
                    CHECK ([PreviousProductId] IS NOT NULL OR [LatestProductId] IS NOT NULL),
                CONSTRAINT [CK_VarianceResults_NewOrderProduct]
                    CHECK ([Classification] <> 'NEW_ORDER'
                        OR ([PreviousProductId] IS NULL AND [LatestProductId] IS NOT NULL)),
                CONSTRAINT [CK_VarianceResults_RetainProduct]
                    CHECK ([Classification] <> 'RETAIN'
                        OR ([PreviousProductId] IS NOT NULL AND [LatestProductId] IS NULL)),
                CONSTRAINT [CK_VarianceResults_NonnegativeTotals]
                    CHECK ([TotalIncrease] >= 0 AND [TotalDecrease] >= 0 AND [ComparedPeriods] >= 0)
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_VarianceResults_Run_PreviousProduct]
                ON [dbo].[VarianceResults] ([VarianceRunId], [PreviousProductId]) WHERE [PreviousProductId] IS NOT NULL
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_VarianceResults_Run_LatestProduct]
                ON [dbo].[VarianceResults] ([VarianceRunId], [LatestProductId]) WHERE [LatestProductId] IS NOT NULL
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.VarianceResults');
    }
};
