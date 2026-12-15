<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('dbo.SnapshotPeriods', function (Blueprint $table): void {
            $table->rawColumn('User', 'varchar(50)')->nullable();
            $table->rawColumn('Role', 'varchar(20)')->nullable();
            $table->tinyInteger('TimeChartMonth')->nullable();
            $table->tinyInteger('TimeChartWeek')->nullable();
            $table->smallInteger('TimeChartYear')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dbo.SnapshotPeriods', function (Blueprint $table): void {
            $table->dropColumn([
                'User',
                'Role',
                'TimeChartMonth',
                'TimeChartWeek',
                'TimeChartYear',
            ]);
        });
    }
};
