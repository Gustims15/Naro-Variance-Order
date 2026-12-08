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
        Schema::create('dbo.SnapshotOrderDetails', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('SnapshotProductId');
            $table->integer('SnapshotPeriodId');
            $table->integer('SnapshotWorksheetId');
            $table->decimal('OriginalQty', 18, 3)->nullable();
            $table->decimal('OriginalCum', 18, 3)->nullable();
            $table->decimal('CalculatedCum', 18, 3)->nullable();
            $table->rawColumn('CumValidationStatus', 'varchar(25)');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_SnapshotOrderDetails');
            $table->unique(['SnapshotProductId', 'SnapshotPeriodId'], 'UX_SnapshotOrderDetails_Product_Period');

            $table->foreign(['SnapshotProductId', 'SnapshotWorksheetId'], 'FK_SnapshotOrderDetails_SnapshotProducts')
                ->references(['Id', 'SnapshotWorksheetId'])
                ->on('dbo.SnapshotProducts')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign(['SnapshotPeriodId', 'SnapshotWorksheetId'], 'FK_SnapshotOrderDetails_SnapshotPeriods')
                ->references(['Id', 'SnapshotWorksheetId'])
                ->on('dbo.SnapshotPeriods')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.SnapshotOrderDetails');
    }
};
