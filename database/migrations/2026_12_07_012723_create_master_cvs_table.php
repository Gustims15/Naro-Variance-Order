<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dbo.MasterCvs', function (Blueprint $table): void {
            $table->increments('Id');
            $table->rawColumn('CvCode', 'varchar(50)');
            $table->boolean('IsActive')->default(true);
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
                CONSTRAINT [CK_MasterCvs_CvCode_NotBlank]
                    CHECK (LEN([CvCode]) > 0)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('dbo.MasterCvs');
    }
};
