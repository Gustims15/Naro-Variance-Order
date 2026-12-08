<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dbo.SnapshotPeriods', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('SnapshotWorksheetId');
            $table->rawColumn('SrNumber', 'varchar(100)')->nullable();
            $table->date('SrIssueDate');
            $table->date('EtdPort')->nullable();
            $table->integer('SourceColumnNumber');
            $table->integer('PeriodOrder');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_SnapshotPeriods');
            $table->unique(['SnapshotWorksheetId', 'SourceColumnNumber'], 'UX_SnapshotPeriods_Worksheet_SourceColumn');
            $table->unique(['SnapshotWorksheetId', 'PeriodOrder'], 'UX_SnapshotPeriods_Worksheet_PeriodOrder');
            $table->unique(['Id', 'SnapshotWorksheetId'], 'UX_SnapshotPeriods_Id_Worksheet');
            $table->index(['SnapshotWorksheetId', 'SrIssueDate'], 'IX_SnapshotPeriods_Worksheet_SrIssueDate');

            $table->foreign('SnapshotWorksheetId', 'FK_SnapshotPeriods_SnapshotWorksheets')
                ->references('Id')
                ->on('dbo.SnapshotWorksheets')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.SnapshotPeriods');
    }
};
