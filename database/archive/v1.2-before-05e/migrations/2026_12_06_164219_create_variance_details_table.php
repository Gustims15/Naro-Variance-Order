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
        Schema::create('dbo.VarianceDetails', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('VarianceResultId');
            $table->date('SrIssueDate');
            $table->integer('PreviousOrderDetailId')->nullable();
            $table->integer('LatestOrderDetailId')->nullable();
            $table->decimal('VarianceQty', 18, 3)->nullable();
            $table->rawColumn('ComparisonStatus', 'varchar(25)');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_VarianceDetails');
            $table->index(['VarianceResultId', 'SrIssueDate'], 'IX_VarianceDetails_Result_SrIssueDate');

            $table->foreign('VarianceResultId', 'FK_VarianceDetails_VarianceResults')
                ->references('Id')
                ->on('dbo.VarianceResults')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('PreviousOrderDetailId', 'FK_VarianceDetails_PreviousOrderDetail')
                ->references('Id')
                ->on('dbo.SnapshotOrderDetails')
                ->noActionOnDelete()
                ->noActionOnUpdate();

            $table->foreign('LatestOrderDetailId', 'FK_VarianceDetails_LatestOrderDetail')
                ->references('Id')
                ->on('dbo.SnapshotOrderDetails')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[VarianceDetails] ADD
                CONSTRAINT [CK_VarianceDetails_OrderDetailReference]
                    CHECK ([PreviousOrderDetailId] IS NOT NULL OR [LatestOrderDetailId] IS NOT NULL),
                CONSTRAINT [CK_VarianceDetails_VarianceQtyReferences]
                    CHECK ([VarianceQty] IS NULL
                        OR ([PreviousOrderDetailId] IS NOT NULL AND [LatestOrderDetailId] IS NOT NULL))
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_VarianceDetails_Result_PreviousOrderDetail]
                ON [dbo].[VarianceDetails] ([VarianceResultId], [PreviousOrderDetailId]) WHERE [PreviousOrderDetailId] IS NOT NULL
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_VarianceDetails_Result_LatestOrderDetail]
                ON [dbo].[VarianceDetails] ([VarianceResultId], [LatestOrderDetailId]) WHERE [LatestOrderDetailId] IS NOT NULL
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.VarianceDetails');
    }
};
