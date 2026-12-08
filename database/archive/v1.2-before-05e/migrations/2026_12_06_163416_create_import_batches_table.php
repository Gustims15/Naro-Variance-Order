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
        Schema::create('dbo.ImportBatches', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('CustomerId')->nullable();
            $table->integer('UserId');
            $table->uuid('StagingId');
            $table->rawColumn('OriginalFileName', 'varchar(255)');
            $table->rawColumn('FilePath', 'varchar(500)');
            $table->rawColumn('FileHash', 'char(64)');
            $table->bigInteger('FileSize');
            $table->rawColumn('ImportType', 'varchar(20)')->nullable();
            $table->integer('TargetSnapshotId')->nullable();
            $table->date('SnapshotDate')->nullable();
            $table->date('ActualUntilDate')->nullable();
            $table->rawColumn('RevisionReason', 'varchar(500)')->nullable();
            $table->integer('TotalWorksheets')->nullable();
            $table->integer('TotalCarModels')->nullable();
            $table->integer('TotalProducts')->nullable();
            $table->integer('TotalErrors')->default(0);
            $table->integer('TotalWarnings')->default(0);
            $table->dateTime('WarningsConfirmedAt')->nullable();
            $table->rawColumn('Status', 'varchar(20)');
            $table->dateTime('StartedAt')->nullable();
            $table->dateTime('CompletedAt')->nullable();
            $table->dateTime('ExpiredAt')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_ImportBatches');
            $table->unique('StagingId', 'UX_ImportBatches_StagingId');
            $table->unique(['CustomerId', 'Id'], 'UX_ImportBatches_CustomerId_Id');
            $table->index(['CustomerId', 'FileHash'], 'IX_ImportBatches_CustomerId_FileHash');
            $table->index(['CustomerId', 'RegisterDate'], 'IX_ImportBatches_CustomerId_RegisterDate');

            $table->foreign('CustomerId', 'FK_ImportBatches_Customers')
                ->references('Id')
                ->on('dbo.Customers')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('UserId', 'FK_ImportBatches_Users')
                ->references('Id')
                ->on('dbo.Users')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign(['CustomerId', 'TargetSnapshotId'], 'FK_ImportBatches_TargetSnapshot')
                ->references(['CustomerId', 'Id'])
                ->on('dbo.Snapshots')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ImportBatches] ADD
                CONSTRAINT [CK_ImportBatches_ImportType]
                    CHECK ([ImportType] COLLATE Latin1_General_100_BIN2_UTF8 IN ('NEW', 'REVISION')
                        AND DATALENGTH([ImportType]) = LEN([ImportType])),
                CONSTRAINT [CK_ImportBatches_Status]
                    CHECK ([Status] COLLATE Latin1_General_100_BIN2_UTF8 IN
                        ('QUEUED', 'PROCESSING', 'READY', 'COMMITTING', 'COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED')
                        AND DATALENGTH([Status]) = LEN([Status])),
                CONSTRAINT [CK_ImportBatches_NonnegativeTotals]
                    CHECK ([FileSize] >= 0 AND [TotalWorksheets] >= 0 AND [TotalCarModels] >= 0
                        AND [TotalProducts] >= 0 AND [TotalErrors] >= 0 AND [TotalWarnings] >= 0),
                CONSTRAINT [CK_ImportBatches_TargetSnapshotCustomer]
                    CHECK ([TargetSnapshotId] IS NULL OR [CustomerId] IS NOT NULL),
                CONSTRAINT [CK_ImportBatches_RelativeFilePath]
                    CHECK (LEN([FilePath]) > 0 AND LEFT(LTRIM([FilePath]), 1) NOT IN ('/', CHAR(92))
                        AND CHARINDEX(':', [FilePath]) = 0)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.ImportBatches');
    }
};
