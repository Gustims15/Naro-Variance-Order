<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE dbo.SnapshotProducts ADD SourceCarName varchar(100) NULL');
    }

    public function down(): void
    {
        if (DB::table('dbo.SnapshotProducts')->whereNotNull('SourceCarName')->exists()) {
            throw new RuntimeException('Rollback would discard source CARNAME values.');
        }

        DB::statement('ALTER TABLE dbo.SnapshotProducts DROP COLUMN SourceCarName');
    }
};
