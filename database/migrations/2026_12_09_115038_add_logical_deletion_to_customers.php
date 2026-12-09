<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE [dbo].[Customers] ADD [IsDeleted] BIT NOT NULL CONSTRAINT [DF_Customers_IsDeleted] DEFAULT 0');
        DB::statement('ALTER TABLE [dbo].[Customers] ADD CONSTRAINT [CK_Customers_ActiveNotDeleted] CHECK ([IsDeleted] = 0 OR [IsActive] = 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('dbo.Customers')->where('IsDeleted', true)->exists()) {
            throw new RuntimeException('Cannot remove the deletion marker while deleted customers exist.');
        }

        DB::statement('ALTER TABLE [dbo].[Customers] DROP CONSTRAINT [CK_Customers_ActiveNotDeleted], [DF_Customers_IsDeleted]');
        DB::statement('ALTER TABLE [dbo].[Customers] DROP COLUMN [IsDeleted]');
    }
};
