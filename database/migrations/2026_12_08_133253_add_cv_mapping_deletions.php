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
        DB::unprepared(<<<'SQL'
            CREATE TABLE dbo.CvMappingDeletions (
                MappingId int NOT NULL CONSTRAINT PK_CvMappingDeletions PRIMARY KEY
                    CONSTRAINT FK_CvMappingDeletions_Mapping REFERENCES dbo.CvMappings(Id),
                VersionId int NOT NULL CONSTRAINT UQ_CvMappingDeletions_Version UNIQUE
                    CONSTRAINT FK_CvMappingDeletions_Version REFERENCES dbo.CvVersions(Id),
                RegisterDate datetime NOT NULL,
                RegisterUser varchar(128) NOT NULL,
                RegisterPc varchar(253) NULL,
                UpdateDate datetime NULL,
                UpdateUser varchar(128) NULL,
                UpdatePc varchar(253) NULL,
                CONSTRAINT CK_CvMappingDeletions_Registration CHECK (
                    UpdateDate IS NULL AND UpdateUser IS NULL AND UpdatePc IS NULL
                )
            );
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_CvMappingDeletions_Publication ON dbo.CvMappingDeletions
            WITH EXECUTE AS OWNER AFTER INSERT, UPDATE, DELETE AS
            BEGIN
                SET NOCOUNT ON;
                IF EXISTS (SELECT 1 FROM deleted)
                    THROW 51101, 'CV mapping deletions are append-only.', 1;
                IF NOT EXISTS (SELECT 1 FROM inserted) RETURN;
                DECLARE @HeadId int;
                SELECT TOP (1) @HeadId = Id FROM dbo.CvVersions ORDER BY VersionNumber DESC;
                IF APPLOCK_MODE('public', 'NoraPpc.CvVersions', 'Transaction') <> 'Exclusive'
                    OR APPLOCK_MODE('dbo', CONCAT('NoraPpc.CvPublication.', @HeadId), 'Transaction') <> 'Exclusive'
                    THROW 51102, 'Deletion requires a new CV version in this transaction.', 1;
                IF EXISTS (
                    SELECT 1
                    FROM inserted i
                    JOIN dbo.CvVersions published ON published.Id = i.VersionId
                    JOIN dbo.CvMappings mapping ON mapping.Id = i.MappingId
                    JOIN dbo.CvVersions opened ON opened.Id = mapping.FromVersionId
                    LEFT JOIN dbo.CvVersions closed ON closed.Id = mapping.ToVersionId
                    WHERE i.VersionId <> @HeadId OR published.SourceType <> 'MANUAL'
                        OR closed.Id IS NULL OR (closed.Id <> @HeadId AND closed.SourceType <> 'DEACTIVATION')
                        OR EXISTS (
                            SELECT 1 FROM dbo.CvMappings newer JOIN dbo.CvVersions started ON started.Id = newer.FromVersionId
                            WHERE newer.ProductNo = mapping.ProductNo AND started.VersionNumber > opened.VersionNumber
                        )
                ) THROW 51103, 'Only the latest closed mapping can be marked deleted.', 1;
            END;
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            IF EXISTS (SELECT 1 FROM dbo.CvMappingDeletions WITH (TABLOCKX, HOLDLOCK))
                THROW 51104, 'Rollback refused because CV mapping deletion history exists.', 1;
            DROP TABLE dbo.CvMappingDeletions;
            SQL);
    }
};
