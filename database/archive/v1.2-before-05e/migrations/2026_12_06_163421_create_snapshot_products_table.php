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
        Schema::create('dbo.SnapshotProducts', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('SnapshotWorksheetId');
            $table->rawColumn('ProductNo', 'varchar(100)');
            $table->rawColumn('Family', 'varchar(100)')->nullable();
            $table->rawColumn('JigType', 'varchar(100)')->nullable();
            $table->rawColumn('LineNumber', 'varchar(50)')->nullable();
            $table->integer('SourceRowNumber');
            $table->decimal('OpeningBalance', 18, 3)->nullable();
            $table->rawColumn('OpeningBalanceSource', 'varchar(20)')->nullable();
            $table->integer('DuplicateOfProductId')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_SnapshotProducts');
            $table->unique(['SnapshotWorksheetId', 'SourceRowNumber'], 'UX_SnapshotProducts_Worksheet_SourceRow');
            $table->unique(['Id', 'SnapshotWorksheetId'], 'UX_SnapshotProducts_Id_Worksheet');
            $table->index(['SnapshotWorksheetId', 'ProductNo'], 'IX_SnapshotProducts_Worksheet_ProductNo');

            $table->foreign('SnapshotWorksheetId', 'FK_SnapshotProducts_SnapshotWorksheets')
                ->references('Id')
                ->on('dbo.SnapshotWorksheets')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign(['DuplicateOfProductId', 'SnapshotWorksheetId'], 'FK_SnapshotProducts_DuplicateOf')
                ->references(['Id', 'SnapshotWorksheetId'])
                ->on('dbo.SnapshotProducts')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[SnapshotProducts] ADD CONSTRAINT [CK_SnapshotProducts_DuplicateNotSelf]
                CHECK ([DuplicateOfProductId] <> [Id])
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.SnapshotProducts');
    }
};
