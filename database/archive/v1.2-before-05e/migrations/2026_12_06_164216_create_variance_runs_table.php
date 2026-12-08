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
        Schema::create('dbo.VarianceRuns', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('PreviousVersionId')->nullable();
            $table->integer('LatestVersionId');
            $table->date('ActualUntilDate');
            $table->rawColumn('AlgorithmVersion', 'varchar(20)');
            $table->rawColumn('Status', 'varchar(20)');
            $table->boolean('IsCurrent')->default(false);
            $table->dateTime('StartedAt')->nullable();
            $table->dateTime('CompletedAt')->nullable();
            $table->bigInteger('ProcessingTimeMs')->nullable();
            $table->rawColumn('ErrorMessage', 'varchar(1000)')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_VarianceRuns');
            $table->index(['LatestVersionId', 'IsCurrent'], 'IX_VarianceRuns_LatestVersionId_IsCurrent');

            $table->foreign('PreviousVersionId', 'FK_VarianceRuns_PreviousVersion')
                ->references('Id')
                ->on('dbo.SnapshotVersions')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('LatestVersionId', 'FK_VarianceRuns_LatestVersion')
                ->references('Id')
                ->on('dbo.SnapshotVersions')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceRuns] ADD
                CONSTRAINT [CK_VarianceRuns_Status]
                    CHECK ([Status] COLLATE Latin1_General_100_BIN2_UTF8 IN ('BASELINE', 'PENDING', 'PROCESSING', 'COMPLETED', 'STALE', 'FAILED')
                        AND DATALENGTH([Status]) = LEN([Status])),
                CONSTRAINT [CK_VarianceRuns_DistinctVersions]
                    CHECK ([PreviousVersionId] <> [LatestVersionId]),
                CONSTRAINT [CK_VarianceRuns_CurrentStatus]
                    CHECK ([IsCurrent] = 0 OR [Status] NOT IN ('STALE', 'FAILED')),
                CONSTRAINT [CK_VarianceRuns_ProcessingTime]
                    CHECK ([ProcessingTimeMs] >= 0)
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_VarianceRuns_CurrentLatestVersion]
                ON [dbo].[VarianceRuns] ([LatestVersionId]) WHERE [IsCurrent] = 1
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.VarianceRuns');
    }
};
