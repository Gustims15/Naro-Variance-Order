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
        Schema::create('dbo.CarModels', function (Blueprint $table): void {
            $table->increments('Id');
            $table->integer('CustomerId');
            $table->rawColumn('CarModelName', 'varchar(100)');
            $table->dateTime('RegisterDate')->default(new Expression('GETUTCDATE()'));
            $table->rawColumn('RegisterUser', 'varchar(128)');
            $table->rawColumn('RegisterPc', 'varchar(253)')->nullable();
            $table->dateTime('UpdateDate')->nullable();
            $table->rawColumn('UpdateUser', 'varchar(128)')->nullable();
            $table->rawColumn('UpdatePc', 'varchar(253)')->nullable();

            $table->primary('Id', 'PK_CarModels');
            $table->unique(['CustomerId', 'CarModelName'], 'UX_CarModels_CustomerId_CarModelName');
            $table->foreign('CustomerId', 'FK_CarModels_Customers')
                ->references('Id')
                ->on('dbo.Customers')
                ->noActionOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dbo.CarModels');
    }
};
