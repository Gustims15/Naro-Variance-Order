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
        Schema::create('dbo.SnapshotWorksheets', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('SnapshotVersionId');
            $table->integer('CarModelId');
            $table->rawColumn('WorksheetName', 'varchar(128)');
            $table->integer('WorksheetOrder');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_SnapshotWorksheets');
            $table->unique(['SnapshotVersionId', 'CarModelId'], 'UX_SnapshotWorksheets_Version_CarModel');
            $table->unique(['SnapshotVersionId', 'WorksheetOrder'], 'UX_SnapshotWorksheets_Version_Order');

            $table->foreign('SnapshotVersionId', 'FK_SnapshotWorksheets_SnapshotVersions')
                ->references('Id')
                ->on('dbo.SnapshotVersions')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('CarModelId', 'FK_SnapshotWorksheets_CarModels')
                ->references('Id')
                ->on('dbo.CarModels')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.SnapshotWorksheets');
    }
};
