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
        Schema::create('dbo.Customers', function (Blueprint $table): void {
            $table->increments('Id');
            $table->rawColumn('CustomerName', 'varchar(150)');
            $table->boolean('IsActive')->default(true);
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_Customers');
            $table->unique('CustomerName', 'UX_Customers_CustomerName');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.Customers');
    }
};
