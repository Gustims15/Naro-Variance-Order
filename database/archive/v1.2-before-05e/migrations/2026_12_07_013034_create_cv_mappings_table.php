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
        Schema::create('dbo.CvMappings', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('CvId');
            $table->integer('CustomerId')->nullable();
            $table->rawColumn('ProductNo', 'varchar(100)');
            $table->boolean('IsActive')->default(true);
            $table->rawColumn('User', 'varchar(50)');
            $table->rawColumn('Role', 'varchar(20)')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_CvMappings');
            $table->foreign('CvId', 'FK_CvMappings_MasterCvs')->references('Id')->on('dbo.MasterCvs')
                ->noActionOnDelete()->noActionOnUpdate();
            $table->foreign('CustomerId', 'FK_CvMappings_Customers')->references('Id')->on('dbo.Customers')
                ->noActionOnDelete()->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[CvMappings] WITH CHECK ADD
                CONSTRAINT [CK_CvMappings_Role]
                    CHECK ([Role] IS NULL OR ([Role] COLLATE Latin1_General_100_BIN2_UTF8 IN ('Admin', 'Staff')
                        AND DATALENGTH([Role]) = 5)),
                CONSTRAINT [CK_CvMappings_ProductNo_NotBlank]
                    CHECK (LEN([ProductNo]) > 0)
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_CvMappings_GlobalActiveProduct]
                ON [dbo].[CvMappings] ([ProductNo]) WHERE [IsActive] = 1 AND [CustomerId] IS NULL
            SQL);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX [UX_CvMappings_CustomerActiveProduct]
                ON [dbo].[CvMappings] ([CustomerId], [ProductNo]) WHERE [IsActive] = 1 AND [CustomerId] IS NOT NULL
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.CvMappings');
    }
};
