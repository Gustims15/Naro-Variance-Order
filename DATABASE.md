# NORA-PPC database

## Current schema and clean baseline

The current database is `Nora_ppc` on SQL Server 2022 `SQL2022`, TCP port 14333, with trusted TLS. V1.2 remains the physical layout. Apply the [V1.2 data dictionary delta](#database-standard-v12) and [BF-04 role standard](#bf-04-three-role-storage) to the historical dictionaries below.

| Current clean-baseline inventory | Verified count |
| --- | ---: |
| Active table-creation migration files | 20 |
| Native Laravel migration history entries | 20 |
| Physical tables | 21 |
| Business tables | 18 |
| Laravel internal tables | 3 |
| Columns | 279 |
| Primary keys | 21 |
| Foreign keys | 28 |
| CHECK constraints | 30 |
| Indexes, including primary keys | 61 |
| Filtered unique indexes | 8 |

The 20 migrations create 18 business tables and the two queue tables. Laravel creates its own `migrations` table. Phase 05E integrated V1.2 into the four creation migrations for `Users`, `ActivityLogs`, `MasterCvs`, and `CvMappings`. It retired the two corrective migration files and removed only those two rows from the main migration repository. Retained batches contain 3, 8, 7, and 2 rows. The physical schema was retained. The isolated clean baseline passed full rollback, reapply, schema comparison, and `DBCC CHECKDB`.

The checkout lacked a root `DATABASE.md` at the start of BF-03. Git history contained no tracked copy, so recovery used the archived pre-consolidation documentation plus the active migration files and live catalogue to confirm the final baseline. The archive and prior backups are retained.

- [Original V1.2 source checkpoint and checksums](database/archive/v1.2-before-05e/SHA256SUMS)
- [Original 22 migration-history rows](database/archive/v1.2-before-05e/migration-history.csv)
- Phase 05E verified backup at `C:\SQL2022\Backup\Nora_ppc_Baseline_6cb3b87f06674b369dc7364ce10c4d6b.bak`, restored to `Nora_ppc_Baseline_Restore`. For recovery, validate its checksum, restore to an unused database and paths, and pair its 22 history rows with the archived migration files before cutover.

The sections below retain the historical verification evidence and dictionaries. Their inventories describe the named phases.

## BF-04 three-role storage

`dbo.Users.Role` is `VARCHAR(20) NOT NULL`; `dbo.ActivityLogs.Role` is `VARCHAR(20) NULL`. The trusted `CK_Users_Role` and `CK_ActivityLogs_Role` constraints accept the exact values `SuperAdmin`, `Admin`, and `Staff`. Comparisons use `Latin1_General_100_BIN2_UTF8` and check `DATALENGTH` so case variations and trailing spaces are rejected. `ActivityLogs.Role` also accepts SQL `NULL`. `Super Admin` is the display label only.

The two table-creation migrations include the three-role definitions. The main upgrade targets only their role CHECK constraints through `ALTER TABLE ... WITH CHECK` in one transaction. No migration history entry is added for this controlled baseline adjustment. The prior two-role migration files and SHA-256 manifest are retained in [the BF-04 archive](database/archive/bf04-before-three-roles/SHA256SUMS).

The BF-04 `COPY_ONLY` backup with checksum is `C:\SQL2022\Backup\Nora_ppc_BF04_8297a727fbcb41da85f045194781ef62.bak`. `RESTORE VERIFYONLY` and the restore into `Nora_ppc_BF04_Restore` passed, followed by `DBCC CHECKDB`. New database recovery uses the same distinct destination database and file-path procedure documented for Phase 05E. The restored backup contains the two-role CHECK definitions and should be paired with the corresponding source checkpoint when recovering the pre-BF-04 system.

`Nora_ppc_BF04_Test` ran all 20 active migrations from empty. Tests verified all three values in both tables, rejection of invalid, case-variant, and padded values, and preservation of nullable log roles. Isolated catalogue comparison verified the final role definitions, physical column order, and the other clean-baseline schema objects. The `ALTER TABLE` statements were also rehearsed inside a transaction on the restore copy and rolled back.

The main transaction then replaced the two CHECK constraints. Postflight compared `Nora_ppc` to the backup and to the tested role definitions. The role CHECK definitions and their internal constraint IDs were the only catalog differences. Both CHECKs are enabled and trusted, the business and queue tables remain empty, and `DBCC CHECKDB` passed. The main inventory remains 20 migration records, 21 tables, 279 columns, 21 PKs, 28 FKs, 30 CHECKs, and 61 indexes including 8 filtered unique indexes.

## Verified baseline (V1.0)

The Step 05 catalog was read from `dbo` in `Nora_ppc` on SQL Server 2022 Developer Edition CU28, build `16.0.4325.4`, instance `SQL2022`. The verified development endpoint is `tcp:[::1],14333` with Windows Authentication, encryption enabled, and certificate validation enabled. Compatibility level is `160` and database collation is `Latin1_General_100_CI_AS_SC_UTF8`.

There are 19 tables, 16 business tables, 259 columns, 19 clustered primary keys, 26 foreign keys, 28 CHECK constraints, and 56 indexes including 6 filtered unique indexes. All business and queue tables are empty. The migration repository contains 18 successful entries. Catalog metadata for the tables present before batch 3 matched the post-migration metadata.

## Physical table inventory

| Table | Purpose | Columns | Rows at verification |
|---|---|---:|---:|
| `dbo.ActivityLogs` | Business | 17 | 0 |
| `dbo.CarModels` | Business | 9 | 0 |
| `dbo.Customers` | Business | 9 | 0 |
| `dbo.ExportRequests` | Business | 21 | 0 |
| `dbo.failed_jobs` | Laravel queue infrastructure | 7 | 0 |
| `dbo.ImportBatches` | Business | 29 | 0 |
| `dbo.ImportValidations` | Business | 17 | 0 |
| `dbo.jobs` | Laravel queue infrastructure | 7 | 0 |
| `dbo.migrations` | Migration repository | 3 | 18 |
| `dbo.SnapshotOrderDetails` | Business | 14 | 0 |
| `dbo.SnapshotPeriods` | Business | 13 | 0 |
| `dbo.SnapshotProducts` | Business | 16 | 0 |
| `dbo.Snapshots` | Business | 9 | 0 |
| `dbo.SnapshotVersions` | Business | 16 | 0 |
| `dbo.SnapshotWorksheets` | Business | 11 | 0 |
| `dbo.Users` | Business | 13 | 0 |
| `dbo.VarianceDetails` | Business | 13 | 0 |
| `dbo.VarianceResults` | Business | 18 | 0 |
| `dbo.VarianceRuns` | Business | 17 | 0 |

## Physical ERD

Arrows point from referencing table to referenced table. Labels correspond to the foreign key inventory below.

```mermaid
flowchart LR
    ActivityLogs["ActivityLogs"]
    CarModels["CarModels"]
    Customers["Customers"]
    ExportRequests["ExportRequests"]
    ImportBatches["ImportBatches"]
    ImportValidations["ImportValidations"]
    SnapshotOrderDetails["SnapshotOrderDetails"]
    SnapshotPeriods["SnapshotPeriods"]
    SnapshotProducts["SnapshotProducts"]
    Snapshots["Snapshots"]
    SnapshotVersions["SnapshotVersions"]
    SnapshotWorksheets["SnapshotWorksheets"]
    Users["Users"]
    VarianceDetails["VarianceDetails"]
    VarianceResults["VarianceResults"]
    VarianceRuns["VarianceRuns"]
    jobs["jobs"]
    failed_jobs["failed_jobs"]
    migrations["migrations"]
    ActivityLogs -->|"UserId"| Users
    CarModels -->|"CustomerId"| Customers
    ExportRequests -->|"CustomerId"| Customers
    ExportRequests -->|"UserId"| Users
    ImportBatches -->|"CustomerId"| Customers
    ImportBatches -->|"CustomerId, TargetSnapshotId"| Snapshots
    ImportBatches -->|"UserId"| Users
    ImportValidations -->|"ImportBatchId"| ImportBatches
    SnapshotOrderDetails -->|"SnapshotPeriodId, SnapshotWorksheetId"| SnapshotPeriods
    SnapshotOrderDetails -->|"SnapshotProductId, SnapshotWorksheetId"| SnapshotProducts
    SnapshotPeriods -->|"SnapshotWorksheetId"| SnapshotWorksheets
    SnapshotProducts -->|"DuplicateOfProductId, SnapshotWorksheetId"| SnapshotProducts
    SnapshotProducts -->|"SnapshotWorksheetId"| SnapshotWorksheets
    Snapshots -->|"CustomerId"| Customers
    SnapshotVersions -->|"CustomerId, ImportBatchId"| ImportBatches
    SnapshotVersions -->|"CustomerId, SnapshotId"| Snapshots
    SnapshotWorksheets -->|"CarModelId"| CarModels
    SnapshotWorksheets -->|"SnapshotVersionId"| SnapshotVersions
    VarianceDetails -->|"LatestOrderDetailId"| SnapshotOrderDetails
    VarianceDetails -->|"PreviousOrderDetailId"| SnapshotOrderDetails
    VarianceDetails -->|"VarianceResultId"| VarianceResults
    VarianceResults -->|"LatestProductId"| SnapshotProducts
    VarianceResults -->|"PreviousProductId"| SnapshotProducts
    VarianceResults -->|"VarianceRunId"| VarianceRuns
    VarianceRuns -->|"LatestVersionId"| SnapshotVersions
    VarianceRuns -->|"PreviousVersionId"| SnapshotVersions
```

## Data dictionary

The following definitions were read from SQL Server system catalogs. `VARCHAR` and `CHAR` use the database UTF-8 collation. Character widths for these types are byte limits. Identity seed and increment appear in the Identity column. The primary and foreign keys are listed separately.

### ActivityLogs

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `UserId` | `INT` | Yes | — | — |
| `User` | `VARCHAR(50)` | No | — | — |
| `Role` | `VARCHAR(20)` | Yes | — | — |
| `Module` | `VARCHAR(50)` | No | — | — |
| `Action` | `VARCHAR(50)` | No | — | — |
| `ReferenceId` | `INT` | Yes | — | — |
| `Description` | `VARCHAR(500)` | No | — | — |
| `OldValues` | `VARCHAR(MAX)` | Yes | — | — |
| `NewValues` | `VARCHAR(MAX)` | Yes | — | — |
| `IpAddress` | `VARCHAR(45)` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### CarModels

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `CustomerId` | `INT` | No | — | — |
| `CarModelName` | `VARCHAR(100)` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### Customers

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `CustomerName` | `VARCHAR(150)` | No | — | — |
| `IsActive` | `BIT` | No | `('1')` | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### ExportRequests

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `UserId` | `INT` | No | — | — |
| `CustomerId` | `INT` | No | — | — |
| `ReportType` | `VARCHAR(30)` | No | — | — |
| `FilterParameters` | `VARCHAR(MAX)` | Yes | — | — |
| `SourceReferences` | `VARCHAR(MAX)` | Yes | — | — |
| `FileName` | `VARCHAR(255)` | Yes | — | — |
| `FilePath` | `VARCHAR(500)` | Yes | — | — |
| `FileSize` | `BIGINT` | Yes | — | — |
| `Status` | `VARCHAR(20)` | No | — | — |
| `StartedAt` | `DATETIME` | Yes | — | — |
| `CompletedAt` | `DATETIME` | Yes | — | — |
| `ProcessingTimeMs` | `BIGINT` | Yes | — | — |
| `ExpiredAt` | `DATETIME` | Yes | — | — |
| `ErrorMessage` | `VARCHAR(1000)` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### failed_jobs

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `id` | `BIGINT` | No | — | `1, 1` |
| `uuid` | `NVARCHAR(255)` | No | — | — |
| `connection` | `NVARCHAR(255)` | No | — | — |
| `queue` | `NVARCHAR(255)` | No | — | — |
| `payload` | `NVARCHAR(MAX)` | No | — | — |
| `exception` | `NVARCHAR(MAX)` | No | — | — |
| `failed_at` | `DATETIME` | No | `(getdate())` | — |

### ImportBatches

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `CustomerId` | `INT` | Yes | — | — |
| `UserId` | `INT` | No | — | — |
| `StagingId` | `UNIQUEIDENTIFIER` | No | — | — |
| `OriginalFileName` | `VARCHAR(255)` | No | — | — |
| `FilePath` | `VARCHAR(500)` | No | — | — |
| `FileHash` | `CHAR(64)` | No | — | — |
| `FileSize` | `BIGINT` | No | — | — |
| `ImportType` | `VARCHAR(20)` | Yes | — | — |
| `TargetSnapshotId` | `INT` | Yes | — | — |
| `SnapshotDate` | `DATE` | Yes | — | — |
| `ActualUntilDate` | `DATE` | Yes | — | — |
| `RevisionReason` | `VARCHAR(500)` | Yes | — | — |
| `TotalWorksheets` | `INT` | Yes | — | — |
| `TotalCarModels` | `INT` | Yes | — | — |
| `TotalProducts` | `INT` | Yes | — | — |
| `TotalErrors` | `INT` | No | `('0')` | — |
| `TotalWarnings` | `INT` | No | `('0')` | — |
| `WarningsConfirmedAt` | `DATETIME` | Yes | — | — |
| `Status` | `VARCHAR(20)` | No | — | — |
| `StartedAt` | `DATETIME` | Yes | — | — |
| `CompletedAt` | `DATETIME` | Yes | — | — |
| `ExpiredAt` | `DATETIME` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### ImportValidations

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `ImportBatchId` | `INT` | No | — | — |
| `Severity` | `VARCHAR(10)` | No | — | — |
| `ValidationCode` | `VARCHAR(50)` | No | — | — |
| `WorksheetName` | `VARCHAR(128)` | Yes | — | — |
| `ProductNo` | `VARCHAR(100)` | Yes | — | — |
| `RowNumber` | `INT` | Yes | — | — |
| `ColumnNumber` | `INT` | Yes | — | — |
| `OriginalValue` | `VARCHAR(500)` | Yes | — | — |
| `ExpectedValue` | `VARCHAR(500)` | Yes | — | — |
| `Message` | `VARCHAR(1000)` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### jobs

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `id` | `BIGINT` | No | — | `1, 1` |
| `queue` | `NVARCHAR(255)` | No | — | — |
| `payload` | `NVARCHAR(MAX)` | No | — | — |
| `attempts` | `SMALLINT` | No | — | — |
| `reserved_at` | `INT` | Yes | — | — |
| `available_at` | `INT` | No | — | — |
| `created_at` | `INT` | No | — | — |

### migrations

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `id` | `INT` | No | — | `1, 1` |
| `migration` | `NVARCHAR(255)` | No | — | — |
| `batch` | `INT` | No | — | — |

### SnapshotOrderDetails

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `SnapshotProductId` | `INT` | No | — | — |
| `SnapshotPeriodId` | `INT` | No | — | — |
| `SnapshotWorksheetId` | `INT` | No | — | — |
| `OriginalQty` | `DECIMAL(18,3)` | Yes | — | — |
| `OriginalCum` | `DECIMAL(18,3)` | Yes | — | — |
| `CalculatedCum` | `DECIMAL(18,3)` | Yes | — | — |
| `CumValidationStatus` | `VARCHAR(25)` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### SnapshotPeriods

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `SnapshotWorksheetId` | `INT` | No | — | — |
| `SrNumber` | `VARCHAR(100)` | Yes | — | — |
| `SrIssueDate` | `DATE` | No | — | — |
| `EtdPort` | `DATE` | Yes | — | — |
| `SourceColumnNumber` | `INT` | No | — | — |
| `PeriodOrder` | `INT` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### SnapshotProducts

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `SnapshotWorksheetId` | `INT` | No | — | — |
| `ProductNo` | `VARCHAR(100)` | No | — | — |
| `Family` | `VARCHAR(100)` | Yes | — | — |
| `JigType` | `VARCHAR(100)` | Yes | — | — |
| `LineNumber` | `VARCHAR(50)` | Yes | — | — |
| `SourceRowNumber` | `INT` | No | — | — |
| `OpeningBalance` | `DECIMAL(18,3)` | Yes | — | — |
| `OpeningBalanceSource` | `VARCHAR(20)` | Yes | — | — |
| `DuplicateOfProductId` | `INT` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### Snapshots

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `CustomerId` | `INT` | No | — | — |
| `SnapshotDate` | `DATE` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### SnapshotVersions

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `SnapshotId` | `INT` | No | — | — |
| `ImportBatchId` | `INT` | No | — | — |
| `CustomerId` | `INT` | No | — | — |
| `VersionNumber` | `INT` | No | — | — |
| `ReceivedDate` | `DATE` | No | — | — |
| `ActualUntilDate` | `DATE` | No | — | — |
| `RevisionReason` | `VARCHAR(500)` | Yes | — | — |
| `NormalizedDataHash` | `CHAR(64)` | No | — | — |
| `IsActive` | `BIT` | No | `('0')` | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### SnapshotWorksheets

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `SnapshotVersionId` | `INT` | No | — | — |
| `CarModelId` | `INT` | No | — | — |
| `WorksheetName` | `VARCHAR(128)` | No | — | — |
| `WorksheetOrder` | `INT` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### Users

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `User` | `VARCHAR(50)` | No | — | — |
| `Password` | `VARCHAR(255)` | No | — | — |
| `Nik` | `VARCHAR(50)` | No | — | — |
| `FullName` | `VARCHAR(150)` | No | — | — |
| `Role` | `VARCHAR(20)` | No | — | — |
| `IsActive` | `BIT` | No | `('1')` | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### VarianceDetails

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `VarianceResultId` | `INT` | No | — | — |
| `SrIssueDate` | `DATE` | No | — | — |
| `PreviousOrderDetailId` | `INT` | Yes | — | — |
| `LatestOrderDetailId` | `INT` | Yes | — | — |
| `VarianceQty` | `DECIMAL(18,3)` | Yes | — | — |
| `ComparisonStatus` | `VARCHAR(25)` | No | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### VarianceResults

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `VarianceRunId` | `INT` | No | — | — |
| `PreviousProductId` | `INT` | Yes | — | — |
| `LatestProductId` | `INT` | Yes | — | — |
| `Classification` | `VARCHAR(20)` | No | — | — |
| `PreviousTotalQty` | `DECIMAL(18,3)` | Yes | — | — |
| `LatestTotalQty` | `DECIMAL(18,3)` | Yes | — | — |
| `TotalIncrease` | `DECIMAL(18,3)` | Yes | — | — |
| `TotalDecrease` | `DECIMAL(18,3)` | Yes | — | — |
| `NetVariance` | `DECIMAL(18,3)` | Yes | — | — |
| `ComparedPeriods` | `INT` | No | `('0')` | — |
| `ReviewReason` | `VARCHAR(500)` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

### VarianceRuns

| Column | SQL type | Nullable | Default | Identity |
|---|---|---|---|---|
| `Id` | `INT` | No | — | `1, 1` |
| `PreviousVersionId` | `INT` | Yes | — | — |
| `LatestVersionId` | `INT` | No | — | — |
| `ActualUntilDate` | `DATE` | No | — | — |
| `AlgorithmVersion` | `VARCHAR(20)` | No | — | — |
| `Status` | `VARCHAR(20)` | No | — | — |
| `IsCurrent` | `BIT` | No | `('0')` | — |
| `StartedAt` | `DATETIME` | Yes | — | — |
| `CompletedAt` | `DATETIME` | Yes | — | — |
| `ProcessingTimeMs` | `BIGINT` | Yes | — | — |
| `ErrorMessage` | `VARCHAR(1000)` | Yes | — | — |
| `RegisterDate` | `DATETIME` | No | `(getutcdate())` | — |
| `RegisterUser` | `VARCHAR(128)` | No | — | — |
| `RegisterPc` | `VARCHAR(253)` | Yes | — | — |
| `UpdateDate` | `DATETIME` | Yes | — | — |
| `UpdateUser` | `VARCHAR(128)` | Yes | — | — |
| `UpdatePc` | `VARCHAR(253)` | Yes | — | — |

## Primary keys and indexes

All PKs are clustered. Regular supporting indexes are nonclustered. The Key column lists physical index key order. Filters are copied from the catalog.

| Table | Index | Key | Kind | Filter |
|---|---|---|---|---|
| `ActivityLogs` | `IX_ActivityLogs_UserId_RegisterDate` | `UserId`, `RegisterDate` | Supporting | — |
| `ActivityLogs` | `PK_ActivityLogs` | `Id` | Clustered PK | — |
| `CarModels` | `PK_CarModels` | `Id` | Clustered PK | — |
| `CarModels` | `UX_CarModels_CustomerId_CarModelName` | `CustomerId`, `CarModelName` | Unique | — |
| `Customers` | `PK_Customers` | `Id` | Clustered PK | — |
| `Customers` | `UX_Customers_CustomerName` | `CustomerName` | Unique | — |
| `ExportRequests` | `IX_ExportRequests_UserId_RegisterDate` | `UserId`, `RegisterDate` | Supporting | — |
| `ExportRequests` | `PK_ExportRequests` | `Id` | Clustered PK | — |
| `failed_jobs` | `IX_failed_jobs_connection_queue_failed_at` | `connection`, `queue`, `failed_at` | Supporting | — |
| `failed_jobs` | `PK_failed_jobs` | `id` | Clustered PK | — |
| `failed_jobs` | `UX_failed_jobs_uuid` | `uuid` | Unique | — |
| `ImportBatches` | `IX_ImportBatches_CustomerId_FileHash` | `CustomerId`, `FileHash` | Supporting | — |
| `ImportBatches` | `IX_ImportBatches_CustomerId_RegisterDate` | `CustomerId`, `RegisterDate` | Supporting | — |
| `ImportBatches` | `PK_ImportBatches` | `Id` | Clustered PK | — |
| `ImportBatches` | `UX_ImportBatches_CustomerId_Id` | `CustomerId`, `Id` | Unique | — |
| `ImportBatches` | `UX_ImportBatches_StagingId` | `StagingId` | Unique | — |
| `ImportValidations` | `IX_ImportValidations_ImportBatchId_Severity` | `ImportBatchId`, `Severity` | Supporting | — |
| `ImportValidations` | `PK_ImportValidations` | `Id` | Clustered PK | — |
| `jobs` | `IX_jobs_queue` | `queue` | Supporting | — |
| `jobs` | `PK_jobs` | `id` | Clustered PK | — |
| `migrations` | `PK__migratio__3213E83F4D401F9C` | `id` | Clustered PK | — |
| `SnapshotOrderDetails` | `PK_SnapshotOrderDetails` | `Id` | Clustered PK | — |
| `SnapshotOrderDetails` | `UX_SnapshotOrderDetails_Product_Period` | `SnapshotProductId`, `SnapshotPeriodId` | Unique | — |
| `SnapshotPeriods` | `IX_SnapshotPeriods_Worksheet_SrIssueDate` | `SnapshotWorksheetId`, `SrIssueDate` | Supporting | — |
| `SnapshotPeriods` | `PK_SnapshotPeriods` | `Id` | Clustered PK | — |
| `SnapshotPeriods` | `UX_SnapshotPeriods_Id_Worksheet` | `Id`, `SnapshotWorksheetId` | Unique | — |
| `SnapshotPeriods` | `UX_SnapshotPeriods_Worksheet_PeriodOrder` | `SnapshotWorksheetId`, `PeriodOrder` | Unique | — |
| `SnapshotPeriods` | `UX_SnapshotPeriods_Worksheet_SourceColumn` | `SnapshotWorksheetId`, `SourceColumnNumber` | Unique | — |
| `SnapshotProducts` | `IX_SnapshotProducts_Worksheet_ProductNo` | `SnapshotWorksheetId`, `ProductNo` | Supporting | — |
| `SnapshotProducts` | `PK_SnapshotProducts` | `Id` | Clustered PK | — |
| `SnapshotProducts` | `UX_SnapshotProducts_Id_Worksheet` | `Id`, `SnapshotWorksheetId` | Unique | — |
| `SnapshotProducts` | `UX_SnapshotProducts_Worksheet_SourceRow` | `SnapshotWorksheetId`, `SourceRowNumber` | Unique | — |
| `Snapshots` | `PK_Snapshots` | `Id` | Clustered PK | — |
| `Snapshots` | `UX_Snapshots_CustomerId_Id` | `CustomerId`, `Id` | Unique | — |
| `Snapshots` | `UX_Snapshots_CustomerId_SnapshotDate` | `CustomerId`, `SnapshotDate` | Unique | — |
| `SnapshotVersions` | `PK_SnapshotVersions` | `Id` | Clustered PK | — |
| `SnapshotVersions` | `UX_SnapshotVersions_ActiveSnapshot` | `SnapshotId` | Unique | `([IsActive]=(1))` |
| `SnapshotVersions` | `UX_SnapshotVersions_ImportBatchId` | `ImportBatchId` | Unique | — |
| `SnapshotVersions` | `UX_SnapshotVersions_SnapshotId_VersionNumber` | `SnapshotId`, `VersionNumber` | Unique | — |
| `SnapshotWorksheets` | `PK_SnapshotWorksheets` | `Id` | Clustered PK | — |
| `SnapshotWorksheets` | `UX_SnapshotWorksheets_Version_CarModel` | `SnapshotVersionId`, `CarModelId` | Unique | — |
| `SnapshotWorksheets` | `UX_SnapshotWorksheets_Version_Order` | `SnapshotVersionId`, `WorksheetOrder` | Unique | — |
| `Users` | `PK_Users` | `Id` | Clustered PK | — |
| `Users` | `UX_Users_Nik` | `Nik` | Unique | — |
| `Users` | `UX_Users_User` | `User` | Unique | — |
| `VarianceDetails` | `IX_VarianceDetails_Result_SrIssueDate` | `VarianceResultId`, `SrIssueDate` | Supporting | — |
| `VarianceDetails` | `PK_VarianceDetails` | `Id` | Clustered PK | — |
| `VarianceDetails` | `UX_VarianceDetails_Result_LatestOrderDetail` | `VarianceResultId`, `LatestOrderDetailId` | Unique | `([LatestOrderDetailId] IS NOT NULL)` |
| `VarianceDetails` | `UX_VarianceDetails_Result_PreviousOrderDetail` | `VarianceResultId`, `PreviousOrderDetailId` | Unique | `([PreviousOrderDetailId] IS NOT NULL)` |
| `VarianceResults` | `IX_VarianceResults_Run_Classification` | `VarianceRunId`, `Classification` | Supporting | — |
| `VarianceResults` | `PK_VarianceResults` | `Id` | Clustered PK | — |
| `VarianceResults` | `UX_VarianceResults_Run_LatestProduct` | `VarianceRunId`, `LatestProductId` | Unique | `([LatestProductId] IS NOT NULL)` |
| `VarianceResults` | `UX_VarianceResults_Run_PreviousProduct` | `VarianceRunId`, `PreviousProductId` | Unique | `([PreviousProductId] IS NOT NULL)` |
| `VarianceRuns` | `IX_VarianceRuns_LatestVersionId_IsCurrent` | `LatestVersionId`, `IsCurrent` | Supporting | — |
| `VarianceRuns` | `PK_VarianceRuns` | `Id` | Clustered PK | — |
| `VarianceRuns` | `UX_VarianceRuns_CurrentLatestVersion` | `LatestVersionId` | Unique | `([IsCurrent]=(1))` |

No two indexes on the same table have identical ordered key columns. Composite keys that include an existing ID on `Snapshots`, `ImportBatches`, `SnapshotProducts`, and `SnapshotPeriods` are required as FK targets. A PreviousVersionId-only index and an ExportRequests CustomerId-only index are deferred until query plans show a need. The unfiltered run index supports current and historical lookups. The filtered run index enforces uniqueness only for current rows.

## Foreign keys

All foreign keys use `NO ACTION` on delete and update and were enabled and trusted at verification. Each source and target column has type `INT`.

| Constraint | Referencing key | Referenced key |
|---|---|---|
| `FK_ActivityLogs_Users` | `ActivityLogs(UserId)` | `Users(Id)` |
| `FK_CarModels_Customers` | `CarModels(CustomerId)` | `Customers(Id)` |
| `FK_ExportRequests_Customers` | `ExportRequests(CustomerId)` | `Customers(Id)` |
| `FK_ExportRequests_Users` | `ExportRequests(UserId)` | `Users(Id)` |
| `FK_ImportBatches_Customers` | `ImportBatches(CustomerId)` | `Customers(Id)` |
| `FK_ImportBatches_TargetSnapshot` | `ImportBatches(CustomerId, TargetSnapshotId)` | `Snapshots(CustomerId, Id)` |
| `FK_ImportBatches_Users` | `ImportBatches(UserId)` | `Users(Id)` |
| `FK_ImportValidations_ImportBatches` | `ImportValidations(ImportBatchId)` | `ImportBatches(Id)` |
| `FK_SnapshotOrderDetails_SnapshotPeriods` | `SnapshotOrderDetails(SnapshotPeriodId, SnapshotWorksheetId)` | `SnapshotPeriods(Id, SnapshotWorksheetId)` |
| `FK_SnapshotOrderDetails_SnapshotProducts` | `SnapshotOrderDetails(SnapshotProductId, SnapshotWorksheetId)` | `SnapshotProducts(Id, SnapshotWorksheetId)` |
| `FK_SnapshotPeriods_SnapshotWorksheets` | `SnapshotPeriods(SnapshotWorksheetId)` | `SnapshotWorksheets(Id)` |
| `FK_SnapshotProducts_DuplicateOf` | `SnapshotProducts(DuplicateOfProductId, SnapshotWorksheetId)` | `SnapshotProducts(Id, SnapshotWorksheetId)` |
| `FK_SnapshotProducts_SnapshotWorksheets` | `SnapshotProducts(SnapshotWorksheetId)` | `SnapshotWorksheets(Id)` |
| `FK_Snapshots_Customers` | `Snapshots(CustomerId)` | `Customers(Id)` |
| `FK_SnapshotVersions_ImportBatches` | `SnapshotVersions(CustomerId, ImportBatchId)` | `ImportBatches(CustomerId, Id)` |
| `FK_SnapshotVersions_Snapshots` | `SnapshotVersions(CustomerId, SnapshotId)` | `Snapshots(CustomerId, Id)` |
| `FK_SnapshotWorksheets_CarModels` | `SnapshotWorksheets(CarModelId)` | `CarModels(Id)` |
| `FK_SnapshotWorksheets_SnapshotVersions` | `SnapshotWorksheets(SnapshotVersionId)` | `SnapshotVersions(Id)` |
| `FK_VarianceDetails_LatestOrderDetail` | `VarianceDetails(LatestOrderDetailId)` | `SnapshotOrderDetails(Id)` |
| `FK_VarianceDetails_PreviousOrderDetail` | `VarianceDetails(PreviousOrderDetailId)` | `SnapshotOrderDetails(Id)` |
| `FK_VarianceDetails_VarianceResults` | `VarianceDetails(VarianceResultId)` | `VarianceResults(Id)` |
| `FK_VarianceResults_LatestProduct` | `VarianceResults(LatestProductId)` | `SnapshotProducts(Id)` |
| `FK_VarianceResults_PreviousProduct` | `VarianceResults(PreviousProductId)` | `SnapshotProducts(Id)` |
| `FK_VarianceResults_VarianceRuns` | `VarianceResults(VarianceRunId)` | `VarianceRuns(Id)` |
| `FK_VarianceRuns_LatestVersion` | `VarianceRuns(LatestVersionId)` | `SnapshotVersions(Id)` |
| `FK_VarianceRuns_PreviousVersion` | `VarianceRuns(PreviousVersionId)` | `SnapshotVersions(Id)` |

## CHECK constraints

All listed CHECK constraints were enabled and trusted. SQL Server considers an UNKNOWN CHECK result acceptable, which preserves NULL for optional measurements.

| Table | Constraint | Definition |
|---|---|---|
| `ActivityLogs` | `CK_ActivityLogs_NewValuesJson` | `([NewValues] IS NULL OR isjson([NewValues])=(1))` |
| `ActivityLogs` | `CK_ActivityLogs_OldValuesJson` | `([OldValues] IS NULL OR isjson([OldValues])=(1))` |
| `ActivityLogs` | `CK_ActivityLogs_Role` | `([Role] IS NULL OR (([Role]) collate Latin1_General_100_BIN2_UTF8='Staff' OR ([Role]) collate Latin1_General_100_BIN2_UTF8='Admin') AND datalength([Role])=(5))` |
| `ExportRequests` | `CK_ExportRequests_FilterParametersJson` | `([FilterParameters] IS NULL OR isjson([FilterParameters])=(1))` |
| `ExportRequests` | `CK_ExportRequests_NonnegativeMetrics` | `([FileSize]>=(0) AND [ProcessingTimeMs]>=(0))` |
| `ExportRequests` | `CK_ExportRequests_RelativeFilePath` | `([FilePath] IS NULL OR len([FilePath])>(0) AND NOT (left(ltrim([FilePath]),(1))=char((92)) OR left(ltrim([FilePath]),(1))='/') AND charindex(':',[FilePath])=(0))` |
| `ExportRequests` | `CK_ExportRequests_SourceReferencesJson` | `([SourceReferences] IS NULL OR isjson([SourceReferences])=(1))` |
| `ExportRequests` | `CK_ExportRequests_Status` | `((([Status]) collate Latin1_General_100_BIN2_UTF8='EXPIRED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='CANCELLED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='FAILED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='COMPLETED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='PROCESSING' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='QUEUED') AND datalength([Status])=len([Status]))` |
| `ImportBatches` | `CK_ImportBatches_ImportType` | `((([ImportType]) collate Latin1_General_100_BIN2_UTF8='REVISION' OR ([ImportType]) collate Latin1_General_100_BIN2_UTF8='NEW') AND datalength([ImportType])=len([ImportType]))` |
| `ImportBatches` | `CK_ImportBatches_NonnegativeTotals` | `([FileSize]>=(0) AND [TotalWorksheets]>=(0) AND [TotalCarModels]>=(0) AND [TotalProducts]>=(0) AND [TotalErrors]>=(0) AND [TotalWarnings]>=(0))` |
| `ImportBatches` | `CK_ImportBatches_RelativeFilePath` | `(len([FilePath])>(0) AND NOT (left(ltrim([FilePath]),(1))=char((92)) OR left(ltrim([FilePath]),(1))='/') AND charindex(':',[FilePath])=(0))` |
| `ImportBatches` | `CK_ImportBatches_Status` | `((([Status]) collate Latin1_General_100_BIN2_UTF8='EXPIRED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='CANCELLED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='FAILED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='COMPLETED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='COMMITTING' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='READY' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='PROCESSING' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='QUEUED') AND datalength([Status])=len([Status]))` |
| `ImportBatches` | `CK_ImportBatches_TargetSnapshotCustomer` | `([TargetSnapshotId] IS NULL OR [CustomerId] IS NOT NULL)` |
| `ImportValidations` | `CK_ImportValidations_Severity` | `((([Severity]) collate Latin1_General_100_BIN2_UTF8='WARNING' OR ([Severity]) collate Latin1_General_100_BIN2_UTF8='ERROR') AND datalength([Severity])=len([Severity]))` |
| `SnapshotProducts` | `CK_SnapshotProducts_DuplicateNotSelf` | `([DuplicateOfProductId]<>[Id])` |
| `SnapshotVersions` | `CK_SnapshotVersions_VersionNumber` | `([VersionNumber]>(0))` |
| `Users` | `CK_Users_Role` | `((([Role]) collate Latin1_General_100_BIN2_UTF8='Staff' OR ([Role]) collate Latin1_General_100_BIN2_UTF8='Admin') AND datalength([Role])=(5))` |
| `VarianceDetails` | `CK_VarianceDetails_OrderDetailReference` | `([PreviousOrderDetailId] IS NOT NULL OR [LatestOrderDetailId] IS NOT NULL)` |
| `VarianceDetails` | `CK_VarianceDetails_VarianceQtyReferences` | `([VarianceQty] IS NULL OR [PreviousOrderDetailId] IS NOT NULL AND [LatestOrderDetailId] IS NOT NULL)` |
| `VarianceResults` | `CK_VarianceResults_Classification` | `((([Classification]) collate Latin1_General_100_BIN2_UTF8='NEEDS_REVIEW' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='RETAIN' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='NEW_ORDER' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='UNCHANGED' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='MIXED' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='DECREASED' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='INCREASED' OR ([Classification]) collate Latin1_General_100_BIN2_UTF8='BASELINE') AND datalength([Classification])=len([Classification]))` |
| `VarianceResults` | `CK_VarianceResults_NewOrderProduct` | `([Classification]<>'NEW_ORDER' OR [PreviousProductId] IS NULL AND [LatestProductId] IS NOT NULL)` |
| `VarianceResults` | `CK_VarianceResults_NonnegativeTotals` | `([TotalIncrease]>=(0) AND [TotalDecrease]>=(0) AND [ComparedPeriods]>=(0))` |
| `VarianceResults` | `CK_VarianceResults_ProductReference` | `([PreviousProductId] IS NOT NULL OR [LatestProductId] IS NOT NULL)` |
| `VarianceResults` | `CK_VarianceResults_RetainProduct` | `([Classification]<>'RETAIN' OR [PreviousProductId] IS NOT NULL AND [LatestProductId] IS NULL)` |
| `VarianceRuns` | `CK_VarianceRuns_CurrentStatus` | `([IsCurrent]=(0) OR NOT ([Status]='FAILED' OR [Status]='STALE'))` |
| `VarianceRuns` | `CK_VarianceRuns_DistinctVersions` | `([PreviousVersionId]<>[LatestVersionId])` |
| `VarianceRuns` | `CK_VarianceRuns_ProcessingTime` | `([ProcessingTimeMs]>=(0))` |
| `VarianceRuns` | `CK_VarianceRuns_Status` | `((([Status]) collate Latin1_General_100_BIN2_UTF8='FAILED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='STALE' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='COMPLETED' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='PROCESSING' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='PENDING' OR ([Status]) collate Latin1_General_100_BIN2_UTF8='BASELINE') AND datalength([Status])=len([Status]))` |

## Laravel native storage

`migrations`, `jobs`, and `failed_jobs` retain the native names and types required by Laravel 13.44.1. The native queue tables use BIGINT identity keys, Unicode payload storage, and no business audit columns. `jobs.queue` supports queue lookup. `failed_jobs.uuid` is unique for lookup and retry, while the connection, queue, and failure-date index supports the native compound access pattern. Failed jobs store payload and exception text. Restrict access and agree on retention before enabling a worker.

SQL Server compiles the native queue attempt counter to signed SMALLINT and epoch fields to signed INT. Configure job attempt limits within the type's capacity and plan for the signed Unix timestamp boundary in 2038. Queue persistence, worker retry, failed-job replay, and pruning remain part of Backend Foundation and testing. The active queue driver remains `sync`. Session and cache remain file-backed. This schema leaves `job_batches`, `sessions`, `cache`, and `cache_locks` out of the physical inventory.

## Business audit standard

Every business table uses `RegisterDate DATETIME NOT NULL DEFAULT GETUTCDATE()`, `RegisterUser VARCHAR(128) NOT NULL`, `RegisterPc VARCHAR(253) NULL`, `UpdateDate DATETIME NULL`, `UpdateUser VARCHAR(128) NULL`, and `UpdatePc VARCHAR(253) NULL`. `RegisterUser` must come from an authenticated actor or an approved system principal. Record device identifiers only when verified. Backend writes must supply update actor and UTC time under the approved audit rules.

## Migration order

The native repository is initialized by Laravel. These are the actual migration names in execution order.

| Batch | Migration |
|---:|---|
| 1 | `0001_01_01_000000_create_users_table` |
| 1 | `2026_12_06_162751_create_customers_table` |
| 1 | `2026_12_06_162752_create_car_models_table` |
| 2 | `2026_12_06_163415_create_snapshots_table` |
| 2 | `2026_12_06_163416_create_import_batches_table` |
| 2 | `2026_12_06_163417_create_import_validations_table` |
| 2 | `2026_12_06_163418_create_snapshot_versions_table` |
| 2 | `2026_12_06_163420_create_snapshot_worksheets_table` |
| 2 | `2026_12_06_163421_create_snapshot_products_table` |
| 2 | `2026_12_06_163422_create_snapshot_periods_table` |
| 2 | `2026_12_06_163423_create_snapshot_order_details_table` |
| 3 | `2026_12_06_164216_create_variance_runs_table` |
| 3 | `2026_12_06_164218_create_variance_results_table` |
| 3 | `2026_12_06_164219_create_variance_details_table` |
| 3 | `2026_12_06_164220_create_export_requests_table` |
| 3 | `2026_12_06_164221_create_activity_logs_table` |
| 3 | `2026_12_06_164223_create_jobs_table` |
| 3 | `2026_12_06_164224_create_failed_jobs_table` |

## Integrity enforced by SQL Server

- Snapshot versions match the customer of both their snapshot and import batch. A batch with a target snapshot must have the same customer as its target.
- Snapshot duplicates stay in their worksheet and cannot point to themselves. Order detail product and period references share a worksheet.
- A snapshot has at most one active version. A latest version has at most one current variance run. STALE and FAILED variance runs are excluded by the current-status CHECK.
- A variance run cannot pair a version ID with itself. A result requires at least one product reference. NEW_ORDER requires the latest product only and RETAIN requires the previous product only. Increase and decrease values are nonnegative magnitudes when present. NetVariance may have either sign.
- Variance result identity is scoped to the run and each non-null side-specific product ID. Detail identity is scoped to the result and each non-null side-specific order-detail ID. These are independent filtered unique keys. Dates may repeat within a result.
- A variance detail requires at least one order-detail reference. A populated VarianceQty requires both order-detail references.
- Populated export metadata and activity changes must be valid JSON objects or arrays. Path CHECK constraints reject empty and common absolute paths. Numeric metrics covered by CHECK constraints cannot be negative when present.

## Backend validation still required

- Verify Car Model ownership for each worksheet. Resolve the customer, snapshot identity, version lineage, and chronology for variance runs. Validate that the cutoff matches the latest version and that the baseline applies only to the first snapshot. Reject NEW_ORDER for the first snapshot.
- Verify each product's version and canonical duplicate group. Validate that detail references belong to the corresponding products and versions. Establish a stable matching key when periods share an SR date and reject ambiguous matches instead of arbitrarily pairing them.
- Compare actual periods only through ActualUntilDate. Compute LatestQty minus PreviousQty only when both values exist and the periods are comparable. Preserve forecasts in the source tables and preserve the distinction between NULL and zero.
- Change active and current markers in transactions, retiring the old marker before setting the new one. Preserve revision history and enforce the immutability of SnapshotDate in application operations.
- Validate export JSON reference existence, ownership, and output storage containment. Enforce append-only activity logging, source actor identity from a verified user or approved system principal, and remove passwords, hashes, tokens and credentials from activity data before persistence.

## Excel assumptions and capacity

Operational Excel examples were not available in the workspace during the earlier inventory. Validate SR date and period boundaries, the relationship between SR number and ETD, product duplicate grouping, leading zeros, and the magnitude and scale of signed Qty and Cum before hardening the schema. DECIMAL(18,3) remains the working baseline. Validate both input scale and aggregate range.

INT business identities allow up to 2,147,483,647 positive values for each table. Assess `SnapshotOrderDetails` using retained worksheet product rows multiplied by source periods, and `VarianceDetails` using retained runs multiplied by comparable product-period pairs. Monitor identity consumption across imports, revisions, and retained history. Forecasts require measured volumes before setting capacity thresholds. A change to business primary-key types needs approval. Evaluate reverse-FK indexes and covering indexes with production query plans, including selective recalculation by PreviousVersionId.

## Database testing plan

- Use an approved isolated SQL Server 2022 test database for constraint DML. Verify duplicate rejection for current and active markers and each side-specific business key. Verify repeat dates remain allowed and orphan or wrong-worksheet foreign keys are rejected.
- Test NULL and zero separately, signed variance and optional magnitudes, typed JSON and path validation, role values, and no-action deletion. Include an atomic concurrent activation test and verify reopening a failed job or retry only when a worker test is authorized.
- Verify native queue push, reserve, retry, failed-job lookup, and pruning before enabling database queue. Use representative Excel files to validate date mapping, canonical product grouping, and numeric scale.
- After schema changes, repeat catalog verification and migration status checks. Keep Nora_ppc business and queue tables empty during database-only implementation.

## Step 06 — Integrity and performance results

**DATABASE FOUNDATION PASSED** for the isolated schema and database behavior tested. Performance acceptance and workbook compatibility remain unverified.

### Isolated database and reproducibility

**PASS.** `Nora_ppc_Test` was created on `SQL2022` using trusted TLS, compatibility level 160, and `Latin1_General_100_CI_AS_SC_UTF8`. The clean build reproduced all 18 migration names, 19 tables, 259 columns, 19 primary keys, 26 foreign keys, 28 CHECK constraints, and 56 indexes. Compared catalog definitions include ordered index keys and filters, identity values, and column defaults. Laravel grouped the clean build into one batch, while the main database retains its original three batches.

The initial run hit an already-existing table error because the Schema facade retained the main connection after an in-process connection switch. SQL Server rejected that statement. A fresh PHP process with a process-scoped `DB_DATABASE=Nora_ppc_Test` verified both the connection and the Schema facade before the successful run. The main schema, row counts, and migration history matched their baseline after testing. Synthetic fixtures are retained only in the test database.

### Constraint, transaction, and queue results

The cases below passed. Negative cases checked SQL Server error numbers and the expected constraint or index where applicable. The two current-status CHECK cases were retested without an existing current index entry so their rejection was attributed to the CHECK.

| Suite | Passed | Cases verified |
|---|---:|---|
| Master data | 12/12 | duplicate username, duplicate NIK, invalid role, alphanumeric NIK, NIK leading zero, duplicate customer, duplicate model same customer, same model another customer, invalid customer FK, delete referenced customer, missing RegisterUser, nullable RegisterPc and UpdatePc |
| Import and snapshot | 19/19 | duplicate staging, invalid import status, invalid severity, negative counter, duplicate snapshot customer-date, cross-customer revision target, duplicate snapshot version, second active snapshot version, cross-customer batch and version, duplicate model in version, duplicate worksheet order, product leading zero, product duplicate references itself, product duplicate crosses worksheets, same date in distinct source columns, order detail wrong worksheet, duplicate order detail, qty NULL and zero stored distinctly, original qty cum calculated cum separated |
| Variance | 18/18 | identical versions, invalid variance status, STALE current run, FAILED current run, second current run, no product references, wrong NEW_ORDER sides, wrong RETAIN sides, negative TotalIncrease, negative TotalDecrease, negative NetVariance, duplicate previous product, duplicate latest product, no order detail references, variance qty with only one reference, duplicate previous detail, duplicate latest detail, variance detail repeat date with distinct reference |
| Report and audit | 11/11 | invalid export status, invalid filter JSON, invalid references JSON, negative export file size, negative export processing time, invalid activity role, invalid old JSON, invalid new JSON, activity RegisterUser mandatory, nullable audit fields, UTC register default |
| Transactions | 6/6 | transaction commit, explicit rollback, detail failure rolls back whole transaction, no partial product or detail, snapshot active switch atomically, current run switch atomically |
| Native queue | 8/8 | native job insertion, native reservation, native release, native re-reservation attempts, native completion deletion, failed persistence and UUID lookup, native failed retry command, retried job completion |

Native retry used a disposable no-effect job, the native database queue, the failed-job provider, and the Laravel retry command. The provider returns the failed UUID as the lookup object's `id`. No worker ran, and the main queue remained configured as `sync`.

### Concurrency and lock observations

**PASS.** Two trusted local SQL sessions ran each race. The first session deliberately held a lock while the second attempted the competing operation. Durations are database-side elapsed times including the deliberate hold.

| Scenario | Session A | Session B |
|---|---|---|
| snapshot | Commit, 1518 ms | Error 2601, 1348 ms |
| variance | Commit, 1514 ms | Error 2601, 1505 ms |
| duplicate | Commit, 1507 ms | Error 2601, 1270 ms |
| deadlock | Commit, 5917 ms | Error 1205, 5453 ms |

Final counts were one active snapshot version, one current variance run, and one row for the competing customer key. The low-priority deadlock victim received error `1205`. Application transactions should acquire locks in a stable order, keep transactions short, and retry deadlock victims with a bounded policy for idempotent operations. SQL clients writing to filtered indexes must use the required SET options. The concurrency harness explicitly set `QUOTED_IDENTIFIER ON` and `ARITHABORT ON`.

### Synthetic benchmark

**WARNING — measured without acceptance criteria.** Runs used local SQL Server 2022 CU28 on the development laptop, with one worksheet and ten periods per scale. Both fixture sets were present during query profiling. Inserts ran in separate transactions with up to 150 rows per statement. The largest batched statement used 1,200 parameters.

| Product rows | Snapshot detail rows | Variance result rows | Variance detail rows | Product insert ms | Snapshot detail insert ms | Variance result insert ms | Variance detail insert ms | Total transaction ms |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 200 | 2000 | 200 | 2000 | 23.57 | 156.81 | 31.63 | 90.04 | 360.16 |
| 2000 | 20000 | 2000 | 20000 | 57.95 | 923.69 | 90.29 | 966.63 | 2151.58 |

Laravel/PDO accepted a statement with 2,000 bound parameters. The 2,098 and 2,100 probes failed with SQL Server error `8003`, and the 2,101 probe failed at the driver. Use a conservative statement budget of 2,000 parameters including all bindings, and calculate batch size from the actual column count. This is a tested budget for the current driver and query shape.

| Scale | Data file allocation before → after | Tables and indexes used before → after | Log allocation before → after | Log used before commit |
|---:|---|---|---|---:|
| 200 products | 8.00 → 72.00 MiB | 0.88 → 1.39 MiB | 7.99 → 7.99 MiB | 3.56 MiB |
| 2000 products | 72.00 → 72.00 MiB | 1.39 → 6.36 MiB | 7.99 → 71.99 MiB | 27.95 MiB |

The table reports the median of three STATISTICS IO/TIME executions per scale, plus the separately captured actual STATISTICS PROFILE operators. An elapsed time of 0 ms is below measurement resolution. The aggregate exercised the join and aggregation path with synthetic baseline variance details.

| Product scale | Query | Median logical reads | Median SQL elapsed ms | Observed plan |
|---:|---|---:|---:|---|
| 200 | Snapshot | 2 | 0 | Index Seek |
| 200 | Product | 2 | 0 | Index Seek |
| 200 | DateRange | 2 | 0 | Index Seek |
| 200 | ForeignKeyJoin | 32 | 0 | Stream Aggregate, Nested Loops, Index Scan, Index Seek, Clustered Index Seek |
| 200 | VarianceAggregate | 218 | 5 | Compute Scalar, Stream Aggregate, Hash Match, Index Seek, Clustered Index Scan |
| 2000 | Snapshot | 2 | 0 | Index Seek |
| 2000 | Product | 2 | 0 | Index Seek |
| 2000 | DateRange | 2 | 0 | Index Seek |
| 2000 | ForeignKeyJoin | 32 | 0 | Stream Aggregate, Nested Loops, Index Scan, Index Seek, Clustered Index Seek |
| 2000 | VarianceAggregate | 226 | 7 | Compute Scalar, Stream Aggregate, Hash Match, Index Seek, Clustered Index Scan |

Snapshot lookup, product matching, and period range used index seeks. The FK join used nested loops with the product-period key. The variance aggregate used a run-index seek and a hash join with a clustered detail scan. Measure representative workload selectivity and retention before proposing another index. No index was added in this step.

### Capacity, protection, and remaining work

- **PASS — main database protection.** Post-test table, column, FK, CHECK, index, migration, row-count, and connection metadata matched the Step 05 baseline. All 16 business tables and both queue tables in `Nora_ppc` remain empty. SQL Server 2025 remains running.
- **WARNING — capacity.** The positive `INT IDENTITY` ceiling remains 2,147,483,647 per high-volume business table. Estimate consumption using retained product-period rows and retained run details. Rollbacks and failed inserts can consume identity values. Measure real ingest, retention, and log growth before changing sizing or identifiers.
- **WARNING — backend rules.** Enforce customer, chronology, version and product lineage, and canonical duplicate grouping before writes. Validate actual period comparability, cutoff, and NULL semantics. Enforce append-only logging and secret filtering, export JSON reference ownership, and resolved private storage containment. The path CHECK is one validation layer.
- **NOT TESTED — operational workbook and performance acceptance.** Actual SR layout, ETD relationships, product duplicates, Qty/Cum scale, and target production latency and throughput remain open. Synthetic success establishes schema and constraint behavior only.
- **NOT TESTED — business backend and persistent worker operation.** The test completed the native queue database lifecycle with a disposable job. Application integrations and continuous workers remain for a separately authorized phase.


## Database Enhancement V1.1

The V1.1 migrations append the company actor standard and Master CV structures to the Step 05 foundation. The specified columns total 311: 259 baseline columns, 28 new actor columns, 11 columns in `MasterCvs`, and 13 in `CvMappings`. This explains the difference from the initial estimate of 312. The physical layout consists of 18 business tables and the three Laravel tables `jobs`, `failed_jobs`, and `migrations`.

### Actor standard

All business tables have `Id`, `User`, `Role`, `RegisterDate`, `RegisterUser`, `RegisterPc`, `UpdateDate`, `UpdateUser`, and `UpdatePc`. The 14 existing business tables other than `Users` and `ActivityLogs` gain `User VARCHAR(50) NOT NULL` and `Role VARCHAR(20) NULL` without defaults. `Users` and `ActivityLogs` keep their existing definitions, including the required role on `Users`. The new role checks accept the exact literals `Admin` and `Staff` or `NULL`. Outside `Users`, `User` identifies the actual initiating actor and `Role` records the role at initiation. A system operation may omit the role and must supply a real, approved actor identity. The upgrade checks and locks all 14 target tables before adding required columns. Populated tables require a verified actor backfill before the upgrade can proceed.

### Master CV data dictionary

| Column | `MasterCvs` | `CvMappings` |
| --- | --- | --- |
| `Id` | `INT IDENTITY(1,1) NOT NULL`, clustered PK | `INT IDENTITY(1,1) NOT NULL`, clustered PK |
| `CvCode` | `VARCHAR(50) NOT NULL`, unique, nonblank | — |
| `CvId` | — | `INT NOT NULL`, FK to `MasterCvs.Id` |
| `CustomerId` | — | `INT NULL`, FK to `Customers.Id` |
| `ProductNo` | — | `VARCHAR(100) NOT NULL`, nonblank |
| `IsActive` | `BIT NOT NULL DEFAULT 1` | `BIT NOT NULL DEFAULT 1` |
| `User` | `VARCHAR(50) NOT NULL` | `VARCHAR(50) NOT NULL` |
| `Role` | `VARCHAR(20) NULL`, role CHECK | `VARCHAR(20) NULL`, role CHECK |
| `RegisterDate` | `DATETIME NOT NULL DEFAULT GETUTCDATE()` | `DATETIME NOT NULL DEFAULT GETUTCDATE()` |
| `RegisterUser` | `VARCHAR(128) NOT NULL` | `VARCHAR(128) NOT NULL` |
| `RegisterPc` | `VARCHAR(253) NULL` | `VARCHAR(253) NULL` |
| `UpdateDate` | `DATETIME NULL` | `DATETIME NULL` |
| `UpdateUser` | `VARCHAR(128) NULL` | `VARCHAR(128) NULL` |
| `UpdatePc` | `VARCHAR(253) NULL` | `VARCHAR(253) NULL` |

```mermaid
erDiagram
    MasterCvs ||--o{ CvMappings : CvId
    Customers o|--o{ CvMappings : CustomerId
```

Both foreign keys use `NO ACTION` on update and delete. The global unique index keys `ProductNo` for active mappings where `CustomerId IS NULL`. The customer unique index keys `(CustomerId, ProductNo)` for active mappings where `CustomerId IS NOT NULL`. A global mapping requires explicit assignment. Product codes stay textual and retain leading zeros and punctuation. SQL equality and unique indexes inherit `Latin1_General_100_CI_AS_SC_UTF8`, so case variants compare equal, accents remain significant, and character comparisons can ignore trailing spaces. Exact matching means equality under this collation without fuzzy matching. There is no FK from `ProductNo` to snapshot data.

Replace a mapping in one transaction by deactivating the old row and inserting the replacement. Keep historical mappings and preserve CV codes already used by a report. The backend must flag missing or ambiguous matches. Actual Customer scope, global versus customer precedence, and CV change frequency remain unverified. Admin manages Master CV and Staff has read-only access. Future workbook imports use PhpSpreadsheet. CV is a reference for export and is independent of Qty/Cum rows and the variance calculation.

### Selective export

`ExportRequests.FilterParameters` records Customer, Model Type, period, export mode, selected product IDs, bulk Product No values, and selected CV as applicable. `SourceReferences` records the snapshot version, variance run, CV mapping, and CV value used for historical reproduction. Account for all bound values within the conservative limit of 2,000 SQL parameters per statement. The existing table is sufficient for these references.

### Isolated verification

`Nora_ppc_V11_Test` was created on `SQL2022` and reproduced all 21 migrations from an empty database. The Laravel default connection, explicit `sqlsrv` connection, and Schema facade were checked against the test database through trusted TLS before migration. SQL tests confirmed the required actor, nullable role, rejection of invalid or padded roles, defaults, code uniqueness under the database collation, both filtered uniqueness rules, independent customer scopes, leading-zero retention, both foreign keys, and prevention of deleting a referenced CV. The mapping replacement test preserved inactive history and restored the old active mapping after a failed replacement. In a two-session insert test, the second writer waited for the first and received duplicate-key error 2601. Exactly one active mapping remained. Test data was rolled back or removed from the isolated database.

SQL Server clients that write to tables with filtered indexes must use the required session settings. The isolated `sqlcmd` tests used `-I` for `QUOTED_IDENTIFIER ON`. [Microsoft Learn: CREATE INDEX](https://learn.microsoft.com/en-us/sql/t-sql/statements/create-index-transact-sql?view=sql-server-ver16)

### Applied inventory and baseline protection

All three V1.1 migrations were applied as batch 4 on `Nora_ppc` after reviewing the DDL preview, verifying that all 14 target tables were empty, and confirming SQL Server 2022 major version 16 on `SQL2022`, port 14333, with trusted TLS. Laravel ran the DDL in its SQL Server migration transactions. The before-and-after catalog fingerprint matched for existing column definitions, existing CHECK constraints, indexes, foreign keys, and the 18 migration records from batches 1–3.

| Verified catalog metric | `Nora_ppc` | `Nora_ppc_V11_Test` |
| --- | ---: | ---: |
| Physical tables | 21 | 21 |
| Business tables | 18 | 18 |
| Laravel internal tables | 3 | 3 |
| Columns | 311 | 311 |
| Clustered primary keys | 21 | 21 |
| Enabled and trusted foreign keys | 28 | 28 |
| Enabled and trusted CHECK constraints | 46 | 46 |
| Indexes, including clustered primary keys | 61 | 61 |
| Filtered unique indexes | 8 | 8 |
| Migration records | 21 | 21 |

The main migration batches contain 3, 8, 7, and 3 records respectively. The clean replay contains all 21 records in one batch. Catalog checks confirmed the nine mandatory columns on all business tables, expected data types and nullability, both CV identity keys, FK actions, role checks, index keys and filters, and the UTC and active defaults. Exact row counts were zero in every business and queue table in both databases. The isolated database was retained.

## Phase 05D column order evaluation (superseded)

The required physical order is `Id`, `User`, `Role`, existing business columns in their current relative order, then `RegisterDate`, `RegisterUser`, `RegisterPc`, `UpdateDate`, `UpdateUser`, `UpdatePc`. `UserId` and other foreign keys belong to the business column group. SQL Server requires table reconstruction to change physical column order. [Microsoft Learn: Change column order](https://learn.microsoft.com/en-us/sql/relational-databases/tables/change-column-order-in-a-table?view=sql-server-ver16)

| Tables | Observed placement before Phase 05D | Proposed change |
| --- | --- | --- |
| `Customers`, `CarModels`, `ImportBatches`, `ImportValidations`, `Snapshots`, `SnapshotVersions`, `SnapshotWorksheets`, `SnapshotProducts`, `SnapshotPeriods`, `SnapshotOrderDetails`, `VarianceRuns`, `VarianceResults`, `VarianceDetails`, `ExportRequests` | `User` and `Role` follow the six audit columns. | Move `User` and `Role` immediately after `Id`. |
| `Users` | `Id`, `User`, `Password`, `Nik`, `FullName`, `Role`, `IsActive`, audit columns. | Move `Role` immediately after `User`. |
| `ActivityLogs` | `Id`, `UserId`, `User`, `Role`, other business columns, audit columns. | Move `UserId` into the business column group. |
| `MasterCvs`, `CvMappings` | Business columns follow `Id` and precede `User` and `Role`. The audit columns are last. | Move `User` and `Role` immediately after `Id`. |

All 18 business tables require reconstruction to meet the proposed order. The preflight confirmed SQL Server 2022 build `16.0.4325.4`, instance `SQL2022`, port `14333`, encryption with certificate validation, 21 migration records through Batch 4, and zero records in the business and queue tables. The catalog showed no explicit table or column permissions, user triggers, or external expression dependencies on the target tables. The database inventory remains 21 tables, 311 columns, 21 PKs, 28 FKs, 46 CHECK constraints, and 61 indexes including 8 filtered unique indexes.

### Verified backup and recovery

- Full `COPY_ONLY` backup with checksum: `C:\SQL2022\Backup\Nora_ppc_05D_20261207_690a3ebdfe0a4b608794d56749aa298e.bak`.
- `RESTORE VERIFYONLY WITH CHECKSUM` passed. The backup was restored as `Nora_ppc_05D_Restore` with distinct data and log files. `DBCC CHECKDB` reported no integrity errors and the restored database contained all 21 migration records. Ten catalog fingerprints matched the source for column ordinals and definitions, identities, defaults, CHECK constraints, keys, FKs, indexes, permissions, dependencies, and migration records.
- For another recovery test, verify the backup with `RESTORE VERIFYONLY WITH CHECKSUM`, obtain logical file names with `RESTORE FILELISTONLY`, and restore to an unused database name with `MOVE` targeting unused data and log paths. Use `WITH CHECKSUM, RECOVERY` and run `DBCC CHECKDB` against the restored copy. The verified backup contains logical files `Nora_ppc` and `Nora_ppc_log`. The restore test used `C:\SQL2022\Data\Nora_ppc_05D_Restore.mdf` and `C:\SQL2022\Log\Nora_ppc_05D_Restore.ldf`.

### Schema-equivalence blocker

The business tables contain 27 default constraints with `sys.default_constraints.is_system_named = 1`. In the restored database, recreating a probe default with its exact original name and expression changed this flag to `0`. Generating a default and renaming it also changed the flag to `0`. The probe transactions rolled back, and the catalog confirmed that the probe table was absent afterward. The flag records whether SQL Server generated the constraint name. [Microsoft Learn: sys.default_constraints](https://learn.microsoft.com/en-us/sql/relational-databases/system-catalog-views/sys-default-constraints-transact-sql)

Under the requirement that column ordinal be the only schema difference, the reconstruction did not pass the isolation gate. No Phase 05D migration was applied to `Nora_ppc`; the physical order and 21 migration records are unchanged. Forward reconstruction, full migration rollback, and the integrity tests that depend on a reconstructed schema remain pending a decision on how to treat the system-naming flag.

## Database Standard V1.2

V1.2 supersedes the V1.1 requirement to store `User` and `Role` on every business table. Only `Users` and `ActivityLogs` retain the two columns with their V1.1 types and nullability. `Users.Role` is required; `ActivityLogs.Role` is nullable. Existing `UserId` columns and relationships are retained. The six audit columns and their definitions remain on all 18 business tables. Apply this section as the V1.2 delta to the earlier data dictionaries.

| Tables | Final order and data dictionary delta |
| --- | --- |
| `Users` | `Id`, `User`, `Role`, `Password`, `Nik`, `FullName`, `IsActive`, then the six audit columns. |
| `ActivityLogs` | `Id`, `User`, `Role`, `UserId`, `Module`, `Action`, `ReferenceId`, `Description`, `OldValues`, `NewValues`, `IpAddress`, then the six audit columns. |
| `Customers`, `CarModels`, `MasterCvs`, `CvMappings`, `ImportBatches`, `ImportValidations`, `Snapshots`, `SnapshotVersions`, `SnapshotWorksheets`, `SnapshotProducts`, `SnapshotPeriods`, `SnapshotOrderDetails`, `VarianceRuns`, `VarianceResults`, `VarianceDetails`, `ExportRequests` | `Id`, original business columns in the same relative order, then the six audit columns. Each table loses `User`, `Role`, and its `CK_<Table>_Role`. |

The final audit sequence is `RegisterDate`, `RegisterUser`, `RegisterPc`, `UpdateDate`, `UpdateUser`, `UpdatePc`. SQL Server can leave gaps in `sys.columns.column_id` after `DROP COLUMN`; sorting by `column_id` gives the required physical order. `MasterCvs` now has nine columns, in order `Id`, `CvCode`, `IsActive`, and the six audit columns. `CvMappings` now has eleven, in order `Id`, `CvId`, `CustomerId`, `ProductNo`, `IsActive`, and the six audit columns. CV indexes and business rules remain as documented above.

```mermaid
erDiagram
    Users o|--o{ ActivityLogs : UserId
    Users ||--o{ ImportBatches : UserId
    Users ||--o{ ExportRequests : UserId
    MasterCvs ||--o{ CvMappings : CvId
    Customers o|--o{ CvMappings : CustomerId
```

The forward migration uses `ALTER TABLE` on the sixteen tables and reconstructs only `Users` and `ActivityLogs` within a transaction. It reinstates the three existing `UserId` foreign keys. The only approved default metadata changes are on `Users.IsActive`, `Users.RegisterDate`, and `ActivityLogs.RegisterDate`, where `is_system_named` becomes `0`. Name, expression, table and owning column remain identical. SQL Server allocates new internal object IDs for the two reconstructed tables and recreated dependent objects, and remaps column references to the new ordinals. The catalog comparison matches logical relationships by their table, column, and constraint names. The Laravel migration identity advances for the one additional history record.

### Backup and recovery

The verified full `COPY_ONLY` backup with checksum is `C:\SQL2022\Backup\Nora_ppc_V12_f66639b76698471ba5989929ae2c4772.bak`. `RESTORE VERIFYONLY WITH CHECKSUM` passed and the backup restored to `Nora_ppc_V12_Restore` using `MOVE` to distinct data and log files. `DBCC CHECKDB` reported no integrity errors. Keep this backup for recovery to V1.1. To recover, first verify the backup, restore its `Nora_ppc` and `Nora_ppc_log` logical files to an unused database name and distinct paths with `MOVE`, `CHECKSUM`, and `RECOVERY`, then run `DBCC CHECKDB` and validate the 21-entry migration history before any application cutover. The migration deliberately blocks `down()` because a rollback must preserve dropped actor values and the original default metadata.

### Isolated verification

`Nora_ppc_V12_Restore` passed the forward migration from the restored V1.1 baseline. Injecting a SQL failure after executing the complete reconstruction inside a transaction restored the former columns, ordinals, migration count and system-naming flags. `Nora_ppc_V12_Clean` ran the 22 migrations starting from an empty database. Laravel default, explicit `sqlsrv`, and Schema connections were checked before writes in both environments. Both databases passed `DBCC CHECKDB`.

Catalog comparisons verified 32 removed columns and 16 removed `Role` checks, and equivalent types, nullability, identities, defaults, PKs, FKs, CHECK definitions, index keys and filters, permissions and dependencies outside the approved differences. Rollback-scoped integrity tests exercised Users and ActivityLogs identity and defaults, user uniqueness, role and JSON checks, referential integrity, Master CV uniqueness, both active mapping indexes, independent customer scopes, inactive history and leading-zero preservation.

### Applied inventory

The preflight confirmed SQL Server 2022 on `SQL2022`, TCP 14333, trusted TLS, the 21-entry V1.1 history, empty business and queue tables, and no active application or queue sessions. The V1.2 migration ran as Batch 5 on `Nora_ppc`. Batches 1–4 retain their 3, 8, 7, and 3 original entries. The final catalog contains 21 physical tables, 18 business tables, 3 Laravel internal tables, 279 columns, 21 PKs, 28 FKs, 30 CHECK constraints, 61 indexes including 8 filtered unique indexes, and 22 migration records. All business and queue tables remain empty, and `DBCC CHECKDB` passed on the main database.

## BF-08.20 — Kesiapan migration CvMappingDeletions

Migration `2026_12_08_133253_add_cv_mapping_deletions` menambah `dbo.CvMappingDeletions` dengan delapan kolom. `MappingId` adalah PK clustered dan FK ke `dbo.CvMappings.Id`. `VersionId` adalah unique index nonclustered yang juga menjadi FK ke `dbo.CvVersions.Id`. Kedua FK aktif dan trusted dengan aksi referensial NO ACTION. Audit event memakai RegisterDate UTC dari layanan audit, RegisterUser aktor terverifikasi, dan RegisterPc jika tersedia. CHECK registration mewajibkan ketiga field Update bernilai NULL.

Trigger append-only menolak update dan delete serta mensyaratkan versi MANUAL baru dengan lock publikasi yang dipegang transaksi. Event hanya dapat merujuk mapping terakhir yang sudah ditutup. Penghapusan mapping aktif menutup rentang pada versi yang sama. Penghapusan nonaktif menambahkan event tanpa mengubah batas rentang historis. Tidak ada backfill, rewrite mapping, atau perubahan binding snapshot.

Izin tambahan minimal adalah `SELECT, INSERT` pada `dbo.CvMappingDeletions` untuk role database `NoraPpcRuntime`. Pertahankan izin CV granular yang sudah ada. Runtime tidak memerlukan UPDATE, DELETE, ALTER, CREATE TABLE, db_owner, atau akses tabel migrations. Auto-review menolak percobaan grant persisten pada clone. Katalog read-only mengonfirmasi belum ada grant baru pada role tersebut. Smoke SQL aktual sebagai identitas runtime masih merupakan gate produksi.

### Rehearsal dan recovery

- Backup COPY_ONLY dengan CHECKSUM dari baseline terisolasi lolos RESTORE VERIFYONLY dan dipulihkan dengan CHECKSUM ke `Nora_ppc_BF0820_Rehearsal`. Forward, rollback sebelum ada event, dan forward ulang mengubah jumlah migration dari 21 ke 22, kembali ke 21, lalu 22. Mapping dan versi baseline tetap sama.
- Katalog final terisolasi berisi 24 tabel, 318 kolom, 36 FK, 68 indeks, 39 CHECK, 6 trigger, dan 22 migration. DBCC CHECKDB dan DBCC CHECKCONSTRAINTS tidak melaporkan masalah. Pada clone lain dengan event, rollback ditolak dengan 51104 dan perubahan audit ditolak dengan 51101. Isi event sebelum dan sesudah cocok.
- Sebelum perubahan produksi yang disetujui, ambil backup COPY_ONLY dengan CHECKSUM, verifikasi dan restore ke nama database serta file baru, lalu jalankan pemeriksaan integritas. Gunakan backup cutover terverifikasi yang terpisah dari backup pra-migration.
- Rollback skema hanya tersedia selama tabel event kosong. Setelah penghapusan dipublikasikan, gunakan perbaikan maju. Release lama dapat menampilkan mapping yang sudah ditutup sebagai nonaktif karena belum mengenali event penghapusan. Jika perlu rollback kode, hentikan akses Master CV sampai release kompatibel kembali. Jangan memulihkan backup di atas database utama sebagai langkah otomatis.
- Pemeriksaan read-only pada `Nora_ppc` menunjukkan 21 migration, tanpa tabel baru, serta jumlah Users, Customers, CvMappings, CvVersions, dan MasterCvs yang sama dengan baseline. Migration, grant, dan cutover produksi menunggu persetujuan eksplisit.

### Final deployment gate

Restricted smoke lulus pada clone Nora_ppc_BF0820_Rehearsal dari proses Windows NoraPpcRuntime. SQL impersonation pada clone mengembalikan SELECT dan INSERT efektif pada dbo.CvMappingDeletions serta UPDATE, DELETE, ALTER schema, dan CREATE TABLE sebesar 0.

Setelah gate lulus, backup pra-migration Nora_ppc menggunakan COPY_ONLY dan CHECKSUM serta lulus RESTORE VERIFYONLY WITH CHECKSUM. File tersedia di C:\SQL2022\Backup\Nora_ppc_BF0820_pre_migration_25f408991e6c4942955ca20536034554.bak. Migration 2026_12_08_133253_add_cv_mapping_deletions tercatat satu kali dan total migration menjadi 22.

Grant tambahan produksi dibatasi ke SELECT dan INSERT pada dbo.CvMappingDeletions untuk NoraPpcRuntime. Izin efektif keduanya bernilai 1, dengan UPDATE, DELETE, dan ALTER pada tabel bernilai 0. Kedua FK aktif dan trusted, DBCC CHECKCONSTRAINTS lulus, dan tabel event memiliki 0 baris. Fingerprint dan jumlah baris sembilan tabel existing, termasuk mapping, versi, dan snapshot, cocok dengan baseline sebelum migration.

Backup cutover C:\SQL2022\Backup\Nora_ppc_0d1e66250d3741d4817fa8c973cf440a.bak dibuat dengan COPY_ONLY dan CHECKSUM dan kembali lulus RESTORE VERIFYONLY WITH CHECKSUM setelah cutover. Backup pra-migration juga diverifikasi ulang. Pemeriksaan pascacutover mengonfirmasi fingerprint sembilan tabel existing masih cocok dan jumlah event penghapusan tetap 0. Pemeriksaan efektif principal runtime memastikan sysadmin, db_owner, CREATE TABLE, ALTER schema, UPDATE, dan DELETE bernilai 0.

**BF-08 COMPLETED.** BF0813 dan BF0820 lulus koneksi database setelah cutover menggunakan Windows Authentication dan TLS dengan validasi sertifikat, dari proses NoraPpcRuntime pada port smoke yang sudah ada. Listener BF0820 pada port 8000 tetap aktif. Tidak ada migration, grant, atau data uji tambahan saat penyelesaian gate rollback.

## Konsolidasi database pengujian

Nora_ppc_Test menjadi satu-satunya target SQL Server automated testing. Restore baseline BF-08 kosong dengan 22 migration lulus DBCC CHECKDB. Setelah regresi, Users, Customers, CvMappings, dan CvMappingDeletions tetap kosong. Guard memeriksa database, instance SQL2022, transport dan TLS serta menolak target yang tidak cocok. Provisioning dalam APP_ENV=testing hanya menerima Nora_ppc_Test. Pengujian tanpa SQL Server tetap memakai SQLite in-memory.

Backup versi lama Nora_ppc_Test: C:\SQL2022\Backup\Nora_ppc_Test_before_cleanup_83875f13b9924048ba0416adbc8a34e2.bak. Backup sumber baseline BF-08: C:\SQL2022\Backup\Nora_ppc_BF08_Test_baseline_83875f13b9924048ba0416adbc8a34e2.bak. Keduanya COPY_ONLY dengan CHECKSUM dan lulus RESTORE VERIFYONLY WITH CHECKSUM.

### Database lama yang dihapus setelah persetujuan kolektif

- Nora_ppc_05D_Restore, Nora_ppc_Baseline_Restore, Nora_ppc_Baseline_Test
- Nora_ppc_BF01_Test, Nora_ppc_BF02_Test, Nora_ppc_BF03_Test, Nora_ppc_BF04_Test, Nora_ppc_BF05_Test, Nora_ppc_BF06_Test, Nora_ppc_BF07_Test, Nora_ppc_BF08_Test
- Nora_ppc_BF04_Restore, Nora_ppc_BF08_Rehearsal_18933de21f2721d3, Nora_ppc_BF0817_Preview, Nora_ppc_BF0820_Http, Nora_ppc_BF0820_Rehearsal
- Nora_ppc_V11_Test, Nora_ppc_V12_Clean, Nora_ppc_V12_Restore

Seluruh 19 database pada daftar eksplisit di atas dihapus di SQL2022 setelah identitas instance, TLS, sesi, lock, snapshot, SQL Agent, synonym, serta dependency lintas database diverifikasi. Semua backup COPY_ONLY WITH CHECKSUM lulus RESTORE VERIFYONLY WITH CHECKSUM sebelum DROP. Backup tersedia di C:\SQL2022\Backup dengan pola <nama_database>_final_cleanup_D8BFC9C9F1E0469690737AB4323E33F7.bak. Katalog akhir memuat Nora_ppc, Nora_ppc_Test, dan variance_order. Ketiganya tetap online dengan identitas katalog yang sama. Fingerprint sembilan tabel existing Nora_ppc cocok dengan baseline. Instance SQL2022 tetap berjalan.

Backup pra-cutover cleanup C:\SQL2022\Backup\Nora_ppc_0616972b2a0948d89140ac43b0f2a637.bak menggunakan COPY_ONLY dan CHECKSUM dan lulus RESTORE VERIFYONLY WITH CHECKSUM. Cutover cleanup tidak menerapkan migration atau grant. Pemeriksaan pascacutover mengonfirmasi 22 migration dan nol event penghapusan pada Nora_ppc.
