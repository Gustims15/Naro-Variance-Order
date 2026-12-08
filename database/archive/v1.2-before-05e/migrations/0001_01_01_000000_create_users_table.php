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
        Schema::create('dbo.Users', function (Blueprint $table): void {
            $table->increments('Id');
            $table->rawColumn('User', 'varchar(50)');
            $table->rawColumn('Password', 'varchar(255)');
            $table->rawColumn('Nik', 'varchar(50)');
            $table->rawColumn('FullName', 'varchar(150)');
            $table->rawColumn('Role', 'varchar(20)');
            $table->boolean('IsActive')->default(true);
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_Users');
            $table->unique('User', 'UX_Users_User');
            $table->unique('Nik', 'UX_Users_Nik');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[Users] ADD CONSTRAINT [CK_Users_Role]
                CHECK ([Role] COLLATE Latin1_General_100_BIN2_UTF8 IN ('Admin', 'Staff')
                    AND DATALENGTH([Role]) = 5)
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.Users');
    }
};
