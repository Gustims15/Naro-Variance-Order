<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            IF EXISTS (SELECT 1 FROM dbo.CvMappings WITH (TABLOCKX, HOLDLOCK))
                THROW 51080, 'Legacy CV mappings require an approved historical conversion.', 1;

            CREATE TABLE dbo.CvVersions (
                Id int IDENTITY(1,1) CONSTRAINT PK_CvVersions PRIMARY KEY,
                VersionNumber int NOT NULL CONSTRAINT UX_CvVersions_VersionNumber UNIQUE,
                PreviousVersionId int NULL CONSTRAINT FK_CvVersions_Previous REFERENCES dbo.CvVersions(Id),
                SourceType varchar(20) COLLATE Latin1_General_100_BIN2_UTF8 NOT NULL,
                OriginalFileName varchar(255) NULL,
                FileHash char(64) COLLATE Latin1_General_100_BIN2_UTF8 NULL,
                TotalInputProducts int NOT NULL,
                TotalNewMappings int NOT NULL,
                TotalChangedMappings int NOT NULL,
                TotalUnchangedMappings int NOT NULL,
                TotalDeactivatedMappings int NOT NULL,
                TotalActiveMappings int NOT NULL,
                ChangeReason varchar(500) NULL,
                RegisterDate datetime NOT NULL CONSTRAINT DF_CvVersions_RegisterDate DEFAULT GETUTCDATE(),
                RegisterUser varchar(128) NOT NULL,
                RegisterPc varchar(253) NULL,
                UpdateDate datetime NULL,
                UpdateUser varchar(128) NULL,
                UpdatePc varchar(253) NULL,
                CONSTRAINT CK_CvVersions_Number CHECK (VersionNumber > 0),
                CONSTRAINT CK_CvVersions_Source CHECK (
                    DATALENGTH(SourceType) = LEN(SourceType)
                    AND SourceType IN ('IMPORT','MANUAL','CORRECTION','DEACTIVATION')
                ),
                CONSTRAINT CK_CvVersions_Hash CHECK (FileHash IS NULL OR (LEN(FileHash) = 64 AND FileHash NOT LIKE '%[^0-9a-fA-F]%')),
                CONSTRAINT CK_CvVersions_Counters CHECK (
                    TotalInputProducts >= 0 AND TotalNewMappings >= 0 AND TotalChangedMappings >= 0
                    AND TotalUnchangedMappings >= 0 AND TotalDeactivatedMappings >= 0 AND TotalActiveMappings >= 0
                )
            );
            CREATE UNIQUE INDEX UX_CvVersions_Previous ON dbo.CvVersions (PreviousVersionId)
                WHERE PreviousVersionId IS NOT NULL;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR ALTER FUNCTION dbo.CvTextHasContent(@Value nvarchar(500))
            RETURNS bit WITH SCHEMABINDING
            AS
            BEGIN
                DECLARE @Position int = 1, @Code int;
                WHILE @Position <= DATALENGTH(@Value) / 2
                BEGIN
                    SET @Code = UNICODE(SUBSTRING(@Value COLLATE Latin1_General_100_BIN2, @Position, 1));
                    IF @Code > 32 AND @Code NOT BETWEEN 127 AND 160 AND @Code NOT BETWEEN 8192 AND 8202
                        AND @Code NOT IN (5760, 8232, 8233, 8239, 8287, 12288)
                        RETURN 1;
                    SET @Position += 1;
                END;
                RETURN 0;
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR ALTER FUNCTION dbo.CvIdentifierIsCanonical(@Value nvarchar(100))
            RETURNS bit WITH SCHEMABINDING
            AS
            BEGIN
                DECLARE @Length int = DATALENGTH(@Value) / 2, @Position int = 1, @Code int;
                IF @Length IS NULL OR @Length = 0 RETURN 0;
                WHILE @Position <= @Length
                BEGIN
                    SET @Code = UNICODE(SUBSTRING(@Value COLLATE Latin1_General_100_BIN2, @Position, 1));
                    IF @Code < 32 OR @Code BETWEEN 127 AND 159 RETURN 0;
                    IF (@Position = 1 OR @Position = @Length)
                        AND (@Code IN (32, 160, 5760, 8232, 8233, 8239, 8287, 12288) OR @Code BETWEEN 8192 AND 8202)
                        RETURN 0;
                    SET @Position += 1;
                END;
                RETURN 1;
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            ALTER TABLE dbo.CvVersions ADD CONSTRAINT CK_CvVersions_Reason CHECK (
                (ChangeReason IS NULL OR dbo.CvTextHasContent(ChangeReason) = 1)
                AND (SourceType NOT IN ('CORRECTION','DEACTIVATION') OR ChangeReason IS NOT NULL)
            );

            DROP INDEX UX_MasterCvs_CvCode ON dbo.MasterCvs;
            ALTER TABLE dbo.MasterCvs DROP CONSTRAINT CK_MasterCvs_CvCode_NotBlank;
            ALTER TABLE dbo.MasterCvs ALTER COLUMN CvCode varchar(50) COLLATE Latin1_General_100_BIN2_UTF8 NOT NULL;
            CREATE UNIQUE INDEX UX_MasterCvs_CvCode ON dbo.MasterCvs (CvCode);
            ALTER TABLE dbo.MasterCvs ADD CONSTRAINT CK_MasterCvs_CvCode_Canonical CHECK (dbo.CvIdentifierIsCanonical(CvCode) = 1);

            DROP INDEX UX_CvMappings_GlobalActiveProduct ON dbo.CvMappings;
            DROP INDEX UX_CvMappings_CustomerActiveProduct ON dbo.CvMappings;
            DECLARE @Default sysname = (
                SELECT d.name FROM sys.default_constraints d
                JOIN sys.columns c ON c.object_id = d.parent_object_id AND c.column_id = d.parent_column_id
                WHERE d.parent_object_id = OBJECT_ID('dbo.CvMappings') AND c.name = 'IsActive'
            );
            DECLARE @DropDefault nvarchar(300) = N'ALTER TABLE dbo.CvMappings DROP CONSTRAINT ' + QUOTENAME(@Default);
            EXEC sys.sp_executesql @DropDefault;
            ALTER TABLE dbo.CvMappings DROP CONSTRAINT FK_CvMappings_Customers, CK_CvMappings_ProductNo_NotBlank;
            ALTER TABLE dbo.CvMappings DROP COLUMN CustomerId, IsActive;
            ALTER TABLE dbo.CvMappings ALTER COLUMN ProductNo varchar(100) COLLATE Latin1_General_100_BIN2_UTF8 NOT NULL;
            ALTER TABLE dbo.CvMappings ADD
                FromVersionId int NOT NULL CONSTRAINT FK_CvMappings_FromVersion REFERENCES dbo.CvVersions(Id),
                ToVersionId int NULL CONSTRAINT FK_CvMappings_ToVersion REFERENCES dbo.CvVersions(Id),
                CONSTRAINT CK_CvMappings_ProductNo_Canonical CHECK (dbo.CvIdentifierIsCanonical(ProductNo) = 1);
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX UX_CvMappings_ActiveProduct ON dbo.CvMappings (ProductNo)
                INCLUDE (ToVersionId, FromVersionId, CvId) WHERE ToVersionId IS NULL;
            CREATE UNIQUE INDEX UX_CvMappings_Product_FromVersion ON dbo.CvMappings (ProductNo, FromVersionId)
                INCLUDE (ToVersionId, CvId);

            DROP INDEX IX_SnapshotProducts_Worksheet_ProductNo ON dbo.SnapshotProducts;
            ALTER TABLE dbo.SnapshotProducts ALTER COLUMN ProductNo varchar(100) COLLATE Latin1_General_100_BIN2_UTF8 NOT NULL;
            ALTER TABLE dbo.SnapshotProducts ADD CONSTRAINT CK_SnapshotProducts_ProductNo_Canonical
                CHECK (dbo.CvIdentifierIsCanonical(ProductNo) = 1);
            CREATE INDEX IX_SnapshotProducts_Worksheet_ProductNo ON dbo.SnapshotProducts (SnapshotWorksheetId, ProductNo);

            ALTER TABLE dbo.SnapshotVersions ADD CvVersionId int NULL
                CONSTRAINT FK_SnapshotVersions_CvVersion REFERENCES dbo.CvVersions(Id);

            CREATE TABLE dbo.SnapshotCvBindingChanges (
                Id int IDENTITY(1,1) CONSTRAINT PK_SnapshotCvBindingChanges PRIMARY KEY,
                SnapshotVersionId int NOT NULL CONSTRAINT FK_SnapshotCvBindingChanges_Snapshot REFERENCES dbo.SnapshotVersions(Id),
                PreviousCvVersionId int NULL CONSTRAINT FK_SnapshotCvBindingChanges_Previous REFERENCES dbo.CvVersions(Id),
                NewCvVersionId int NULL CONSTRAINT FK_SnapshotCvBindingChanges_New REFERENCES dbo.CvVersions(Id),
                ChangeReason varchar(500) NOT NULL CONSTRAINT CK_SnapshotCvBindingChanges_Reason
                    CHECK (dbo.CvTextHasContent(ChangeReason) = 1),
                RegisterDate datetime NOT NULL CONSTRAINT DF_SnapshotCvBindingChanges_RegisterDate DEFAULT GETUTCDATE(),
                RegisterUser varchar(128) NOT NULL,
                RegisterPc varchar(253) NULL,
                UpdateDate datetime NULL,
                UpdateUser varchar(128) NULL,
                UpdatePc varchar(253) NULL,
                CONSTRAINT CK_SnapshotCvBindingChanges_Different CHECK (PreviousCvVersionId IS DISTINCT FROM NewCvVersionId)
            );
            CREATE INDEX IX_SnapshotCvBindingChanges_Snapshot ON dbo.SnapshotCvBindingChanges (SnapshotVersionId, Id DESC)
                INCLUDE (NewCvVersionId, PreviousCvVersionId);
            SQL);

        $this->protectHistory();
    }

    private function protectHistory(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_MasterCvs_Identity ON dbo.MasterCvs AFTER UPDATE, DELETE AS
            BEGIN
                SET NOCOUNT ON;
                IF EXISTS (
                    SELECT 1 FROM deleted d LEFT JOIN inserted i ON i.Id = d.Id
                    WHERE i.Id IS NULL OR i.CvCode <> d.CvCode
                ) THROW 51081, 'CV codes cannot be changed or deleted.', 1;
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_CvVersions_Publication ON dbo.CvVersions
            WITH EXECUTE AS OWNER AFTER INSERT, UPDATE, DELETE AS
            BEGIN
                SET NOCOUNT ON;
                IF EXISTS (SELECT 1 FROM deleted)
                    THROW 51082, 'CV versions are append-only.', 1;
                IF NOT EXISTS (SELECT 1 FROM inserted) RETURN;
                IF APPLOCK_MODE('public', 'NoraPpc.CvVersions', 'Transaction') <> 'Exclusive'
                    THROW 51083, 'Acquire the CV version transaction lock first.', 1;
                IF (SELECT COUNT(*) FROM inserted) <> 1
                    THROW 51084, 'Publish one CV version at a time.', 1;
                DECLARE @VersionNumber int, @PreviousId int, @VersionId int, @LatestId int, @LatestNumber int;
                SELECT @VersionNumber = VersionNumber, @PreviousId = PreviousVersionId, @VersionId = Id FROM inserted;
                SELECT TOP (1) @LatestId = Id, @LatestNumber = VersionNumber
                    FROM dbo.CvVersions WHERE Id <> @VersionId ORDER BY VersionNumber DESC;
                IF @VersionNumber <> COALESCE(CONVERT(bigint, @LatestNumber), 0) + 1
                    OR @PreviousId IS DISTINCT FROM @LatestId
                    THROW 51085, 'Invalid CV version predecessor.', 1;

                -- The dbo-principal marker is transaction-owned and unavailable to ordinary database users.
                DECLARE @Resource nvarchar(255) = CONCAT('NoraPpc.CvPublication.', @VersionId), @Status int;
                EXEC @Status = sys.sp_getapplock @Resource = @Resource, @LockMode = 'Exclusive',
                    @LockOwner = 'Transaction', @DbPrincipal = 'dbo', @LockTimeout = 0;
                IF @Status < 0 THROW 51086, 'Could not protect the CV publication.', 1;
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_CvMappings_Ranges ON dbo.CvMappings
            WITH EXECUTE AS OWNER AFTER INSERT, UPDATE, DELETE AS
            BEGIN
                SET NOCOUNT ON;
                IF NOT EXISTS (SELECT 1 FROM inserted) AND NOT EXISTS (SELECT 1 FROM deleted) RETURN;
                IF APPLOCK_MODE('public', 'NoraPpc.CvVersions', 'Transaction') <> 'Exclusive'
                    THROW 51083, 'Acquire the CV version transaction lock first.', 1;
                DECLARE @CurrentId int, @CurrentNumber int, @Resource nvarchar(255);
                SELECT TOP (1) @CurrentId = Id, @CurrentNumber = VersionNumber FROM dbo.CvVersions ORDER BY VersionNumber DESC;
                SET @Resource = CONCAT('NoraPpc.CvPublication.', @CurrentId);
                IF APPLOCK_MODE('dbo', @Resource, 'Transaction') <> 'Exclusive'
                    THROW 51087, 'Mapping changes require a CV version created in this transaction.', 1;
                IF EXISTS (
                    SELECT 1 FROM deleted d LEFT JOIN inserted i ON i.Id = d.Id
                    JOIN dbo.CvVersions v ON v.Id = d.FromVersionId
                    WHERE i.Id IS NULL OR d.ToVersionId IS NOT NULL
                        OR i.ToVersionId IS DISTINCT FROM @CurrentId OR v.VersionNumber >= @CurrentNumber
                        OR i.CvId <> d.CvId OR i.ProductNo <> d.ProductNo OR i.FromVersionId <> d.FromVersionId
                        OR i.RegisterDate <> d.RegisterDate
                        OR CONVERT(varbinary(128), i.RegisterUser) <> CONVERT(varbinary(128), d.RegisterUser)
                        OR CONVERT(varbinary(253), i.RegisterPc) IS DISTINCT FROM CONVERT(varbinary(253), d.RegisterPc)
                        OR i.UpdateDate IS NULL OR i.UpdateUser IS NULL
                ) THROW 51088, 'Only an audited closure of an open mapping is allowed.', 1;
                IF EXISTS (
                    SELECT 1 FROM inserted i LEFT JOIN deleted d ON d.Id = i.Id
                    WHERE d.Id IS NULL AND (i.FromVersionId <> @CurrentId OR i.ToVersionId IS NOT NULL
                        OR i.UpdateDate IS NOT NULL OR i.UpdateUser IS NOT NULL OR i.UpdatePc IS NOT NULL)
                ) THROW 51089, 'New mappings must start open at the version being published.', 1;
                -- Exclusive serialization plus forward-only boundaries rule out overlapping closed intervals.
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_SnapshotVersions_CvBinding ON dbo.SnapshotVersions AFTER INSERT, UPDATE AS
            BEGIN
                SET NOCOUNT ON;
                IF NOT UPDATE(CvVersionId) RETURN;
                IF EXISTS (
                    SELECT 1 FROM inserted i LEFT JOIN deleted d ON d.Id = i.Id
                    WHERE d.Id IS NULL AND i.CvVersionId IS NOT NULL
                ) AND APPLOCK_MODE('public', 'NoraPpc.CvVersions', 'Transaction') NOT IN ('Shared', 'Exclusive')
                    THROW 51090, 'Acquire the CV version transaction lock before binding a new snapshot.', 1;
                IF EXISTS (
                    SELECT 1 FROM inserted i JOIN deleted d ON d.Id = i.Id
                    OUTER APPLY (
                        SELECT TOP (1) Id, NewCvVersionId FROM dbo.SnapshotCvBindingChanges
                        WHERE SnapshotVersionId = i.Id ORDER BY Id DESC
                    ) h
                    WHERE i.CvVersionId IS DISTINCT FROM d.CvVersionId
                        AND (h.Id IS NULL OR h.NewCvVersionId IS DISTINCT FROM i.CvVersionId)
                ) THROW 51091, 'Snapshot rebinding requires an audited history entry.', 1;
            END;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER dbo.TR_SnapshotCvBindingChanges_Apply ON dbo.SnapshotCvBindingChanges
            AFTER INSERT, UPDATE, DELETE AS
            BEGIN
                SET NOCOUNT ON;
                IF EXISTS (SELECT 1 FROM deleted)
                    THROW 51092, 'Snapshot CV binding history is append-only.', 1;
                IF EXISTS (SELECT 1 FROM inserted GROUP BY SnapshotVersionId HAVING COUNT(*) > 1)
                    THROW 51093, 'Only one correction per snapshot is allowed in a statement.', 1;
                DECLARE @Expected int = (SELECT COUNT(*) FROM inserted);
                IF EXISTS (SELECT 1 FROM inserted WHERE UpdateDate IS NOT NULL OR UpdateUser IS NOT NULL OR UpdatePc IS NOT NULL)
                    THROW 51094, 'New binding history must use registration audit fields.', 1;

                UPDATE s WITH (UPDLOCK)
                    SET CvVersionId = i.NewCvVersionId, UpdateDate = i.RegisterDate,
                        UpdateUser = i.RegisterUser, UpdatePc = i.RegisterPc
                    FROM dbo.SnapshotVersions s JOIN inserted i ON i.SnapshotVersionId = s.Id
                    WHERE s.CvVersionId IS NOT DISTINCT FROM i.PreviousCvVersionId;
                IF @@ROWCOUNT <> @Expected
                    THROW 51095, 'The previous snapshot CV binding is stale.', 1;
            END;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            IF EXISTS (SELECT 1 FROM dbo.CvVersions WITH (TABLOCKX, HOLDLOCK))
                OR EXISTS (SELECT 1 FROM dbo.SnapshotCvBindingChanges WITH (TABLOCKX, HOLDLOCK))
                THROW 51096, 'Rollback refused because CV versioning history exists.', 1;

            DROP TRIGGER dbo.TR_SnapshotVersions_CvBinding, dbo.TR_SnapshotCvBindingChanges_Apply,
                dbo.TR_CvMappings_Ranges, dbo.TR_CvVersions_Publication, dbo.TR_MasterCvs_Identity;
            DROP TABLE dbo.SnapshotCvBindingChanges;
            ALTER TABLE dbo.SnapshotVersions DROP CONSTRAINT FK_SnapshotVersions_CvVersion;
            ALTER TABLE dbo.SnapshotVersions DROP COLUMN CvVersionId;

            DROP INDEX IX_SnapshotProducts_Worksheet_ProductNo ON dbo.SnapshotProducts;
            ALTER TABLE dbo.SnapshotProducts DROP CONSTRAINT CK_SnapshotProducts_ProductNo_Canonical;
            ALTER TABLE dbo.SnapshotProducts ALTER COLUMN ProductNo varchar(100) COLLATE DATABASE_DEFAULT NOT NULL;
            CREATE INDEX IX_SnapshotProducts_Worksheet_ProductNo ON dbo.SnapshotProducts (SnapshotWorksheetId, ProductNo);

            DROP INDEX UX_CvMappings_ActiveProduct ON dbo.CvMappings;
            DROP INDEX UX_CvMappings_Product_FromVersion ON dbo.CvMappings;
            ALTER TABLE dbo.CvMappings DROP CONSTRAINT FK_CvMappings_FromVersion, FK_CvMappings_ToVersion,
                CK_CvMappings_ProductNo_Canonical;
            ALTER TABLE dbo.CvMappings DROP COLUMN FromVersionId, ToVersionId;
            ALTER TABLE dbo.CvMappings ALTER COLUMN ProductNo varchar(100) COLLATE DATABASE_DEFAULT NOT NULL;
            ALTER TABLE dbo.CvMappings ADD CustomerId int NULL
                CONSTRAINT FK_CvMappings_Customers REFERENCES dbo.Customers(Id),
                IsActive bit NOT NULL CONSTRAINT DF_CvMappings_IsActive DEFAULT 1,
                CONSTRAINT CK_CvMappings_ProductNo_NotBlank CHECK (LEN(ProductNo) > 0);
            EXEC(N'CREATE UNIQUE INDEX UX_CvMappings_GlobalActiveProduct ON dbo.CvMappings (ProductNo)
                WHERE IsActive = 1 AND CustomerId IS NULL');
            EXEC(N'CREATE UNIQUE INDEX UX_CvMappings_CustomerActiveProduct ON dbo.CvMappings (CustomerId, ProductNo)
                WHERE IsActive = 1 AND CustomerId IS NOT NULL');

            DROP INDEX UX_MasterCvs_CvCode ON dbo.MasterCvs;
            ALTER TABLE dbo.MasterCvs DROP CONSTRAINT CK_MasterCvs_CvCode_Canonical;
            ALTER TABLE dbo.MasterCvs ALTER COLUMN CvCode varchar(50) COLLATE DATABASE_DEFAULT NOT NULL;
            CREATE UNIQUE INDEX UX_MasterCvs_CvCode ON dbo.MasterCvs (CvCode);
            ALTER TABLE dbo.MasterCvs ADD CONSTRAINT CK_MasterCvs_CvCode_NotBlank CHECK (LEN(CvCode) > 0);

            DROP TABLE dbo.CvVersions;
            DROP FUNCTION dbo.CvIdentifierIsCanonical, dbo.CvTextHasContent;
            SQL);
    }
};
