<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ImportBatches] ADD
                [IsDeleted] BIT NOT NULL CONSTRAINT [DF_ImportBatches_IsDeleted] DEFAULT 0,
                [DeletedAt] DATETIME NULL,
                [DeletedBy] INT NULL
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ImportBatches] ADD
                CONSTRAINT [FK_ImportBatches_DeletedBy]
                    FOREIGN KEY ([DeletedBy]) REFERENCES [dbo].[Users] ([Id])
                    ON DELETE NO ACTION ON UPDATE NO ACTION,
                CONSTRAINT [CK_ImportBatches_DeletedConsistency]
                    CHECK (([IsDeleted] = 0 AND [DeletedAt] IS NULL AND [DeletedBy] IS NULL)
                        OR ([IsDeleted] = 1 AND [DeletedAt] IS NOT NULL AND [DeletedBy] IS NOT NULL))
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX [IX_ImportBatches_UserId_IsDeleted_Id]
                ON [dbo].[ImportBatches] ([UserId], [IsDeleted], [Id])
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[SnapshotVersions] ADD
                [IsDeleted] BIT NOT NULL CONSTRAINT [DF_SnapshotVersions_IsDeleted] DEFAULT 0,
                [DeletedAt] DATETIME NULL,
                [DeletedBy] INT NULL
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[SnapshotVersions] ADD
                CONSTRAINT [FK_SnapshotVersions_DeletedBy]
                    FOREIGN KEY ([DeletedBy]) REFERENCES [dbo].[Users] ([Id])
                    ON DELETE NO ACTION ON UPDATE NO ACTION,
                CONSTRAINT [CK_SnapshotVersions_DeletedConsistency]
                    CHECK (([IsDeleted] = 0 AND [DeletedAt] IS NULL AND [DeletedBy] IS NULL)
                        OR ([IsDeleted] = 1 AND [DeletedAt] IS NOT NULL AND [DeletedBy] IS NOT NULL)),
                CONSTRAINT [CK_SnapshotVersions_ActiveNotDeleted]
                    CHECK ([IsDeleted] = 0 OR [IsActive] = 0)
            SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX [IX_SnapshotVersions_SnapshotId_IsDeleted_VersionNumber]
                ON [dbo].[SnapshotVersions] ([SnapshotId], [IsDeleted], [VersionNumber])
            SQL);
    }

    public function down(): void
    {
        if (DB::table('dbo.ImportBatches')->where('IsDeleted', true)->exists()
            || DB::table('dbo.SnapshotVersions')->where('IsDeleted', true)->exists()) {
            throw new RuntimeException('Cannot roll back logical deletion columns while deleted records exist.');
        }

        DB::statement('DROP INDEX [IX_SnapshotVersions_SnapshotId_IsDeleted_VersionNumber] ON [dbo].[SnapshotVersions]');
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[SnapshotVersions] DROP CONSTRAINT
                [CK_SnapshotVersions_ActiveNotDeleted],
                [CK_SnapshotVersions_DeletedConsistency],
                [FK_SnapshotVersions_DeletedBy],
                [DF_SnapshotVersions_IsDeleted]
            SQL);
        DB::statement('ALTER TABLE [dbo].[SnapshotVersions] DROP COLUMN [IsDeleted], [DeletedAt], [DeletedBy]');

        DB::statement('DROP INDEX [IX_ImportBatches_UserId_IsDeleted_Id] ON [dbo].[ImportBatches]');
        DB::statement(<<<'SQL'
            ALTER TABLE [dbo].[ImportBatches] DROP CONSTRAINT
                [CK_ImportBatches_DeletedConsistency],
                [FK_ImportBatches_DeletedBy],
                [DF_ImportBatches_IsDeleted]
            SQL);
        DB::statement('ALTER TABLE [dbo].[ImportBatches] DROP COLUMN [IsDeleted], [DeletedAt], [DeletedBy]');
    }
};
