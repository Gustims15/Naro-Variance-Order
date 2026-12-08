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
        Schema::create('dbo.ExportRequests', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('UserId');
            $table->integer('CustomerId');
            $table->rawColumn('ReportType', 'varchar(30)');
            $table->rawColumn('FilterParameters', 'varchar(max)')->nullable();
            $table->rawColumn('SourceReferences', 'varchar(max)')->nullable();
            $table->rawColumn('FileName', 'varchar(255)')->nullable();
            $table->rawColumn('FilePath', 'varchar(500)')->nullable();
            $table->bigInteger('FileSize')->nullable();
            $table->rawColumn('Status', 'varchar(20)');
            $table->dateTime('StartedAt')->nullable();
            $table->dateTime('CompletedAt')->nullable();
            $table->bigInteger('ProcessingTimeMs')->nullable();
            $table->dateTime('ExpiredAt')->nullable();
            $table->rawColumn('ErrorMessage', 'varchar(1000)')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_ExportRequests');
            $table->index(['UserId', 'RegisterDate'], 'IX_ExportRequests_UserId_RegisterDate');

            $table->foreign('UserId', 'FK_ExportRequests_Users')
                ->references('Id')
                ->on('dbo.Users')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('CustomerId', 'FK_ExportRequests_Customers')
                ->references('Id')
                ->on('dbo.Customers')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ExportRequests] ADD
                CONSTRAINT [CK_ExportRequests_Status]
                    CHECK ([Status] COLLATE Latin1_General_100_BIN2_UTF8 IN ('QUEUED', 'PROCESSING', 'COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED')
                        AND DATALENGTH([Status]) = LEN([Status])),
                CONSTRAINT [CK_ExportRequests_FilterParametersJson]
                    CHECK ([FilterParameters] IS NULL OR ISJSON([FilterParameters]) = 1),
                CONSTRAINT [CK_ExportRequests_SourceReferencesJson]
                    CHECK ([SourceReferences] IS NULL OR ISJSON([SourceReferences]) = 1),
                CONSTRAINT [CK_ExportRequests_NonnegativeMetrics]
                    CHECK ([FileSize] >= 0 AND [ProcessingTimeMs] >= 0),
                CONSTRAINT [CK_ExportRequests_RelativeFilePath]
                    CHECK ([FilePath] IS NULL OR (LEN([FilePath]) > 0
                        AND LEFT(LTRIM([FilePath]), 1) NOT IN ('/', CHAR(92))
                        AND CHARINDEX(':', [FilePath]) = 0))
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.ExportRequests');
    }
};
