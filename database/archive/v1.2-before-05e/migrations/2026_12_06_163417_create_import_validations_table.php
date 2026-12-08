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
        Schema::create('dbo.ImportValidations', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('ImportBatchId');
            $table->rawColumn('Severity', 'varchar(10)');
            $table->rawColumn('ValidationCode', 'varchar(50)');
            $table->rawColumn('WorksheetName', 'varchar(128)')->nullable();
            $table->rawColumn('ProductNo', 'varchar(100)')->nullable();
            $table->integer('RowNumber')->nullable();
            $table->integer('ColumnNumber')->nullable();
            $table->rawColumn('OriginalValue', 'varchar(500)')->nullable();
            $table->rawColumn('ExpectedValue', 'varchar(500)')->nullable();
            $table->rawColumn('Message', 'varchar(1000)');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_ImportValidations');
            $table->index(['ImportBatchId', 'Severity'], 'IX_ImportValidations_ImportBatchId_Severity');

            $table->foreign('ImportBatchId', 'FK_ImportValidations_ImportBatches')
                ->references('Id')
                ->on('dbo.ImportBatches')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ImportValidations] ADD CONSTRAINT [CK_ImportValidations_Severity]
                CHECK ([Severity] COLLATE Latin1_General_100_BIN2_UTF8 IN ('ERROR', 'WARNING')
                    AND DATALENGTH([Severity]) = LEN([Severity]))
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.ImportValidations');
    }
};
