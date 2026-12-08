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
        Schema::create('dbo.MasterCvs', function (Blueprint $table): void {
            $table->increments('Id');
            $table->rawColumn('CvCode', 'varchar(50)');
            $table->boolean('IsActive')->default(true);
            $table->rawColumn('User', 'varchar(50)');
            $table->rawColumn('Role', 'varchar(20)')->nullable();
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_MasterCvs');
            $table->unique('CvCode', 'UX_MasterCvs_CvCode');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[MasterCvs] WITH CHECK ADD
                CONSTRAINT [CK_MasterCvs_Role]
                    CHECK ([Role] IS NULL OR ([Role] COLLATE Latin1_General_100_BIN2_UTF8 IN ('Admin', 'Staff')
                        AND DATALENGTH([Role]) = 5)),
                CONSTRAINT [CK_MasterCvs_CvCode_NotBlank]
                    CHECK (LEN([CvCode]) > 0)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.MasterCvs');
    }
};
