<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE [dbo].[Users] ADD [IsDeleted] BIT NOT NULL CONSTRAINT [DF_Users_IsDeleted] DEFAULT 0');
        DB::statement('ALTER TABLE [dbo].[Users] ADD CONSTRAINT [CK_Users_ActiveNotDeleted] CHECK ([IsDeleted] = 0 OR [IsActive] = 0)');
    }

    public function down(): void
    {
        if (DB::table('dbo.Users')->where('IsDeleted', true)->exists()) {
            throw new RuntimeException('Cannot remove the deletion marker while deleted users exist.');
        }

        DB::statement('ALTER TABLE [dbo].[Users] DROP CONSTRAINT [CK_Users_ActiveNotDeleted], [DF_Users_IsDeleted]');
        DB::statement('ALTER TABLE [dbo].[Users] DROP COLUMN [IsDeleted]');
    }
};
