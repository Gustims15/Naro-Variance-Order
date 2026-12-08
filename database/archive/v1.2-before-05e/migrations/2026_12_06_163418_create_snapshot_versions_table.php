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
        Schema::create('dbo.SnapshotVersions', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('SnapshotId');
            $table->integer('ImportBatchId');
            $table->integer('CustomerId');
            $table->integer('VersionNumber');
            $table->date('ReceivedDate');
            $table->date('ActualUntilDate');
            $table->rawColumn('RevisionReason', 'varchar(500)')->nullable();
            $table->rawColumn('NormalizedDataHash', 'char(64)');
            $table->boolean('IsActive')->default(false);
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_SnapshotVersions');
            $table->unique(['SnapshotId', 'VersionNumber'], 'UX_SnapshotVersions_SnapshotId_VersionNumber');
            $table->unique('ImportBatchId', 'UX_SnapshotVersions_ImportBatchId');

            $table->foreign(['CustomerId', 'SnapshotId'], 'FK_SnapshotVersions_Snapshots')
                ->references(['CustomerId', 'Id'])
                ->on('dbo.Snapshots')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign(['CustomerId', 'ImportBatchId'], 'FK_SnapshotVersions_ImportBatches')
                ->references(['CustomerId', 'Id'])
                ->on('dbo.ImportBatches')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[SnapshotVersions] ADD CONSTRAINT [CK_SnapshotVersions_VersionNumber]
                CHECK ([VersionNumber] > 0)
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_SnapshotVersions_ActiveSnapshot]
                ON [dbo].[SnapshotVersions] ([SnapshotId]) WHERE [IsActive] = 1
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.SnapshotVersions');
    }
};
