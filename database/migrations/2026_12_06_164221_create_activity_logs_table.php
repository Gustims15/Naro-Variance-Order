<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dbo.ActivityLogs', function (Blueprint $table): void {
            $table->increments('Id');
            $table->rawColumn('User', 'varchar(50)');
            $table->rawColumn('Role', 'varchar(20)')->nullable();
            $table->integer('UserId')->nullable();
            $table->rawColumn('Module', 'varchar(50)');
            $table->rawColumn('Action', 'varchar(50)');
            $table->integer('ReferenceId')->nullable();
            $table->rawColumn('Description', 'varchar(500)');
            $table->rawColumn('OldValues', 'varchar(max)')->nullable();
            $table->rawColumn('NewValues', 'varchar(max)')->nullable();
            $table->rawColumn('IpAddress', 'varchar(45)')->nullable();
            $table->dateTime('RegisterDate');
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_ActivityLogs');
            $table->index(['UserId', 'RegisterDate'], 'IX_ActivityLogs_UserId_RegisterDate');

            $table->foreign('UserId', 'FK_ActivityLogs_Users')
                ->references('Id')
                ->on('dbo.Users')
                ->noActionOnDelete()
                ->noActionOnUpdate();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ActivityLogs] ADD
                CONSTRAINT [DF__ActivityL__Regis__19DFD96B] DEFAULT (GETUTCDATE()) FOR [RegisterDate],
                CONSTRAINT [CK_ActivityLogs_Role]
                    CHECK ([Role] IS NULL
                        OR ([Role] COLLATE Latin1_General_100_BIN2_UTF8 = 'SuperAdmin' AND DATALENGTH([Role]) = 10)
                        OR ([Role] COLLATE Latin1_General_100_BIN2_UTF8 IN ('Admin', 'Staff') AND DATALENGTH([Role]) = 5)),
                CONSTRAINT [CK_ActivityLogs_OldValuesJson]
                    CHECK ([OldValues] IS NULL OR ISJSON([OldValues]) = 1),
                CONSTRAINT [CK_ActivityLogs_NewValuesJson]
                    CHECK ([NewValues] IS NULL OR ISJSON([NewValues]) = 1)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('dbo.ActivityLogs');
    }
};
