<?php

namespace App\Support\Exports;

use App\Enums\Permission;
use App\Models\ExportRequest;
use App\Models\User;
use App\Support\Variance\VarianceScheduling;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

final class ExportDataProvider
{
    private int $queryNanoseconds = 0;

    public function queryNanoseconds(): int
    {
        return $this->queryNanoseconds;
    }

    /**
     * @return Generator<int, list<object>>
     */
    public function batches(User $actor, int $requestId, int $batchSize = 500, bool $reportOnly = false): Generator
    {
        $this->queryNanoseconds = 0;
        if ($batchSize < 1 || $batchSize > 2000) {
            throw new LogicException('Export batch size must be between 1 and 2000.');
        }
        $actor = User::query()->findOrFail($actor->Id);
        $request = ExportRequest::query()->findOrFail($requestId);
        Gate::forUser($actor)->allowIf((int) $request->UserId === (int) $actor->Id);
        $filter = ExportFilter::fromArray($request->FilterParameters);
        $filter->authorize($actor);
        $manifest = $request->SourceReferences;
        if (($manifest['BatchCustomerCount'] ?? 0) > 1) {
            Gate::forUser($actor)->authorize(Permission::ExportBulk->value);
        }
        if ($request->ReportType !== ExportManifest::REPORT_TYPE
            || ($manifest['ManifestVersion'] ?? null) !== ExportManifest::VERSION
            || empty($manifest['Snapshots']) || empty($manifest['BatchId'])
            || $manifest['BatchId'] !== ($request->FilterParameters['BatchId'] ?? null)
            || ! in_array($request->Status, ['QUEUED', 'PROCESSING', 'COMPLETED'], true)
            || $request->ExpiredAt?->isPast()) {
            throw new LogicException('Export manifest is not readable.');
        }
        foreach ($manifest['Snapshots'] as $snapshot) {
            if (($snapshot['AlgorithmVersion'] ?? null) !== VarianceScheduling::ALGORITHM) {
                throw new LogicException('Export variance algorithm is obsolete.');
            }
        }

        $bindings = [json_encode($manifest['Snapshots'], JSON_THROW_ON_ERROR), (int) $request->CustomerId,
            json_encode($filter->values['model_ids'], JSON_THROW_ON_ERROR),
            json_encode($filter->values['product_nos'] ?? [], JSON_THROW_ON_ERROR),
            $filter->values['mode'], json_encode($filter->values['cv_ids'] ?? [], JSON_THROW_ON_ERROR),
            json_encode($filter->values['families'] ?? [], JSON_THROW_ON_ERROR)];

        foreach ($this->materializedBatches($bindings, $batchSize, $reportOnly) as $rows) {
            foreach ($rows as $row) {
                $row->CustomerId = (int) $request->CustomerId;
                $row->CustomerName = $manifest['CustomerName'];
                if ($reportOnly) {
                    $row->ReportStartDate = $filter->values['start_date'];
                }
            }
            yield $rows;
        }
    }

    private function materializedBatches(array $bindings, int $batchSize, bool $reportOnly = false): Generator
    {
        $queryStarted = hrtime(true);

        $pdo = DB::connection()->getPdo();
        $statement = null;
        try {
            $statement = $pdo->prepare($this->sql($reportOnly));
            foreach ($bindings as $index => $value) {
                $statement->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            }
            $statement->execute();
            while ($statement->columnCount() === 0) {
                if (! $statement->nextRowset()) {
                    throw new LogicException('Export materialization returned no result set.');
                }
            }
            $rows = [];
            while (($row = $statement->fetch(\PDO::FETCH_OBJ)) !== false) {
                $rows[] = $row;
                if (count($rows) === $batchSize) {
                    $this->queryNanoseconds += hrtime(true) - $queryStarted;
                    $queryStarted = null;
                    yield $rows;
                    $queryStarted = hrtime(true);
                    $rows = [];
                }
            }

            while ($statement->nextRowset()) {
            }
            if ($rows !== []) {
                $this->queryNanoseconds += hrtime(true) - $queryStarted;
                $queryStarted = null;
                yield $rows;
                $queryStarted = hrtime(true);
            }
        } finally {
            if ($queryStarted !== null) {
                $this->queryNanoseconds += hrtime(true) - $queryStarted;
            }
            $cleanupStarted = hrtime(true);
            try {
                $statement?->closeCursor();
            } finally {
                try {
                    $pdo->exec('DROP TABLE IF EXISTS #ExportEntries, #ExportEntryKeys, #ExportResult, #ExportEventDetails, #ExportEventResults, #ExportProductKeys, #ExportActual, #ExportRows,
                    #ExportSelected, #ExportIdentities, #ExportFamilies, #ExportCvs, #ExportProducts, #ExportModels, #ExportManifest');
                } finally {
                    $this->queryNanoseconds += hrtime(true) - $cleanupStarted;
                }
            }
        }
    }

    private function sql(bool $reportOnly = false): string
    {
        $sql = <<<'SQL'
            SET NOCOUNT ON;
            SELECT m.* INTO #ExportManifest FROM OPENJSON(?) WITH (
                    SnapshotVersionId int, CvVersionId int, VarianceRunId int, PreviousVersionId int,
                    SnapshotDate date, ActualUntilDate date, AlgorithmVersion varchar(30), IsOutput bit
                ) m
                JOIN dbo.SnapshotVersions v ON v.Id = m.SnapshotVersionId AND v.CustomerId = ?
                JOIN dbo.VarianceRuns run ON run.Id = m.VarianceRunId
                    AND run.LatestVersionId = m.SnapshotVersionId
                    AND run.PreviousVersionId IS NOT DISTINCT FROM m.PreviousVersionId
                    AND run.AlgorithmVersion = m.AlgorithmVersion AND run.ActualUntilDate = m.ActualUntilDate;
            CREATE UNIQUE CLUSTERED INDEX IX_ExportManifest ON #ExportManifest(SnapshotVersionId);
            IF EXISTS (
                SELECT 1 FROM #ExportManifest m
                JOIN dbo.VarianceRuns r ON r.Id = m.VarianceRunId
                WHERE r.Status <> 'COMPLETED' OR r.IsCurrent = 0
            )
                THROW 50001, 'Export variance is not ready.', 1;
            SELECT CAST(value AS int) Id INTO #ExportModels FROM OPENJSON(?);
            SELECT CAST(value AS varchar(100)) COLLATE Latin1_General_100_BIN2_UTF8 ProductNo INTO #ExportProducts FROM OPENJSON(?);
            DECLARE @mode varchar(20) = ?, @cvs nvarchar(max) = ?;
            SELECT CAST(value AS int) Id, CAST([key] AS int) SortOrder INTO #ExportCvs FROM OPENJSON(@cvs);
            CREATE UNIQUE CLUSTERED INDEX IX_ExportCvs ON #ExportCvs(Id);
            SELECT CAST(value AS varchar(100)) COLLATE DATABASE_DEFAULT Family INTO #ExportFamilies FROM OPENJSON(?);

            SELECT * INTO #ExportIdentities FROM (

                SELECT m.*, p.Id ProductId, r.Id ResultId, r.Classification, r.ReviewReason,
                    r.PreviousProductId, r.LatestProductId, w.CarModelId, w.WorksheetName
                FROM #ExportManifest m
                JOIN dbo.SnapshotWorksheets w ON w.SnapshotVersionId = m.SnapshotVersionId
                JOIN dbo.SnapshotProducts p ON p.SnapshotWorksheetId = w.Id
                LEFT JOIN dbo.SnapshotProducts canonical ON canonical.SnapshotWorksheetId = w.Id
                    AND canonical.ProductNo = p.ProductNo
                    AND EXISTS (SELECT 1 FROM dbo.VarianceResults r WHERE r.VarianceRunId = m.VarianceRunId AND r.LatestProductId = canonical.Id)
                LEFT JOIN dbo.VarianceResults r ON r.VarianceRunId = m.VarianceRunId AND r.LatestProductId = canonical.Id
                WHERE m.IsOutput = 1
                UNION ALL

                SELECT m.*, p.Id, r.Id, r.Classification, r.ReviewReason,
                    r.PreviousProductId, r.LatestProductId, w.CarModelId, w.WorksheetName
                FROM #ExportManifest m
                JOIN dbo.VarianceResults r ON r.VarianceRunId = m.VarianceRunId AND r.LatestProductId IS NULL
                JOIN dbo.SnapshotProducts p ON p.Id = r.PreviousProductId
                JOIN dbo.SnapshotWorksheets w ON w.Id = p.SnapshotWorksheetId
                WHERE m.IsOutput = 1
            ) identities;
            CREATE CLUSTERED INDEX IX_ExportIdentities ON #ExportIdentities(ProductId, VarianceRunId);

            SELECT i.*, model.CarModelName, p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 AS ProductNo, p.SourceCarName, p.Family, p.JigType, p.LineNumber,
                    p.SourceRowNumber, p.DuplicateOfProductId, cv.CvId, cv.CvCode
                INTO #ExportSelected
            FROM #ExportIdentities i
                JOIN dbo.SnapshotProducts p ON p.Id = i.ProductId
                JOIN dbo.CarModels model ON model.Id = i.CarModelId
                OUTER APPLY (
                    SELECT mapping.CvId, master.CvCode
                    FROM dbo.CvVersions bound
                    JOIN dbo.CvMappings mapping ON mapping.ProductNo = p.ProductNo
                    JOIN dbo.CvVersions opened ON opened.Id = mapping.FromVersionId
                    LEFT JOIN dbo.CvVersions closed ON closed.Id = mapping.ToVersionId
                    JOIN dbo.MasterCvs master ON master.Id = mapping.CvId
                    WHERE bound.Id = i.CvVersionId AND opened.VersionNumber <= bound.VersionNumber
                        AND (closed.Id IS NULL OR closed.VersionNumber > bound.VersionNumber)
                ) cv

                WHERE (NOT EXISTS (SELECT 1 FROM #ExportModels) OR i.CarModelId IN (SELECT Id FROM #ExportModels))
                    AND (@mode <> 'products' OR p.ProductNo IN (SELECT ProductNo FROM #ExportProducts))
                    AND (NOT EXISTS (SELECT 1 FROM #ExportFamilies) OR p.Family IN (SELECT Family FROM #ExportFamilies))

                    AND (@mode <> 'cv' OR EXISTS (SELECT 1 FROM #ExportCvs selectedCv WHERE selectedCv.Id = cv.CvId));
            CREATE CLUSTERED INDEX IX_ExportSelected ON #ExportSelected(ProductId, ResultId);

            -- Rank only product identities, before expanding their order/variance details.
            -- Use the actual source snapshot: a removed product belongs to its history,
            -- not to the newer comparison snapshot that reports its removal.
            ;WITH sources AS (
                SELECT DISTINCT s.CarModelId, s.ProductNo, s.ProductId, s.SourceRowNumber,
                    snapshot.SnapshotDate AS SourceSnapshotDate, worksheet.SnapshotVersionId AS SourceVersionId,
                    selectedCv.SortOrder AS CvSortOrder,
                    CASE WHEN @mode = 'cv' THEN s.SnapshotDate END AS CvSnapshotDate,
                    CASE WHEN @mode = 'cv' THEN s.SnapshotVersionId END AS CvSnapshotVersionId
                FROM #ExportSelected s
                JOIN dbo.SnapshotProducts product ON product.Id = s.ProductId
                JOIN dbo.SnapshotWorksheets worksheet ON worksheet.Id = product.SnapshotWorksheetId
                JOIN dbo.SnapshotVersions version ON version.Id = worksheet.SnapshotVersionId
                JOIN dbo.Snapshots snapshot ON snapshot.Id = version.SnapshotId
                LEFT JOIN #ExportCvs selectedCv ON @mode = 'cv' AND selectedCv.Id = s.CvId
            ), anchors AS (
                SELECT *, ROW_NUMBER() OVER (
                    PARTITION BY CarModelId, ProductNo
                    ORDER BY SourceSnapshotDate DESC, SourceVersionId DESC, SourceRowNumber, ProductId,
                        CvSnapshotDate DESC, CvSnapshotVersionId DESC
                ) AS SourceRank
                FROM sources
            )
            SELECT CarModelId, ProductNo, ROW_NUMBER() OVER (
                PARTITION BY CarModelId
                ORDER BY CvSortOrder, SourceSnapshotDate DESC, SourceVersionId DESC, SourceRowNumber, ProductId
            ) AS ProductSortOrder
            INTO #ExportProductKeys FROM anchors WHERE SourceRank = 1;
            CREATE UNIQUE CLUSTERED INDEX IX_ExportProductKeys ON #ExportProductKeys(CarModelId, ProductNo);

            SELECT s.*, productKey.ProductSortOrder, COALESCE(e.EntryKind, 0) EntryKind, COALESCE(e.EntryId, 0) EntryId,
                    e.SrIssueDate, e.SrNumber, e.EtdPort, e.OriginalQty, e.OriginalCum,
                    e.PreviousQty, e.PreviousCum, e.VarianceQty AS StoredVarianceQty, e.VarianceCum AS StoredVarianceCum, e.ComparisonStatus,
                    e.OrderDetailId, e.PreviousOrderDetailId, e.VarianceDetailId
                INTO #ExportRows
            FROM #ExportSelected s
                JOIN #ExportProductKeys productKey ON productKey.CarModelId = s.CarModelId AND productKey.ProductNo = s.ProductNo
                OUTER APPLY (
                    SELECT 0 EntryKind, d.Id EntryId, period.SrIssueDate, period.SrNumber, period.EtdPort,
                        d.OriginalQty, d.OriginalCum, old.OriginalQty PreviousQty, old.OriginalCum PreviousCum,
                        vd.VarianceQty, vd.VarianceCum, vd.ComparisonStatus,
                        d.Id OrderDetailId, vd.PreviousOrderDetailId, vd.Id VarianceDetailId
                    FROM dbo.SnapshotOrderDetails d
                    JOIN dbo.SnapshotPeriods period ON period.Id = d.SnapshotPeriodId
                    LEFT JOIN dbo.VarianceDetails vd ON vd.VarianceResultId = s.ResultId AND vd.LatestOrderDetailId = d.Id
                    LEFT JOIN dbo.SnapshotOrderDetails old ON old.Id = vd.PreviousOrderDetailId
                    WHERE d.SnapshotProductId = s.ProductId AND s.LatestProductId IS NOT NULL
                    UNION ALL
                    SELECT 1, vd.Id, vd.SrIssueDate, period.SrNumber, period.EtdPort,
                        NULL, NULL, old.OriginalQty, old.OriginalCum, vd.VarianceQty, vd.VarianceCum,
                        vd.ComparisonStatus, NULL, vd.PreviousOrderDetailId, vd.Id
                    FROM dbo.VarianceDetails vd
                    LEFT JOIN dbo.SnapshotOrderDetails old ON old.Id = vd.PreviousOrderDetailId
                    LEFT JOIN dbo.SnapshotPeriods period ON period.Id = old.SnapshotPeriodId
                    WHERE vd.VarianceResultId = s.ResultId AND vd.LatestOrderDetailId IS NULL
                        AND s.ProductId = COALESCE(s.LatestProductId, s.PreviousProductId)
                    UNION ALL
                    SELECT 2, old.Id, period.SrIssueDate, period.SrNumber, period.EtdPort,
                        NULL, NULL, old.OriginalQty, old.OriginalCum, NULL, NULL, NULL, NULL, old.Id, NULL
                    FROM dbo.SnapshotOrderDetails old
                    JOIN dbo.SnapshotPeriods period ON period.Id = old.SnapshotPeriodId
                    WHERE s.LatestProductId IS NULL AND old.SnapshotProductId = s.ProductId
                        AND NOT EXISTS (SELECT 1 FROM dbo.VarianceDetails vd WHERE vd.VarianceResultId = s.ResultId)
                ) e;
            CREATE NONCLUSTERED INDEX IX_ExportRows_Dates ON #ExportRows(SnapshotDate, SrIssueDate);

            SELECT dates.SnapshotDate AS SnapshotDateForRow, dates.SrIssueDate AS SrIssueDateForRow, actual.*
            INTO #ExportActual
            FROM (SELECT DISTINCT SnapshotDate, SrIssueDate FROM #ExportRows WHERE SrIssueDate IS NOT NULL) dates
            OUTER APPLY (
                SELECT TOP (1) m.* FROM #ExportManifest m
                WHERE m.ActualUntilDate >= dates.SrIssueDate AND m.SnapshotDate <= dates.SnapshotDate
                ORDER BY m.SnapshotDate, m.SnapshotVersionId
            ) actual;
            CREATE UNIQUE CLUSTERED INDEX IX_ExportActual ON #ExportActual(SnapshotDateForRow, SrIssueDateForRow);

            SELECT result.Id, result.Classification, result.ReviewReason, result.VarianceRunId,
                worksheet.CarModelId, product.ProductNo
            INTO #ExportEventResults
            FROM dbo.VarianceResults result
            JOIN #ExportManifest m ON m.VarianceRunId = result.VarianceRunId
            JOIN dbo.SnapshotProducts product ON product.Id = COALESCE(result.LatestProductId, result.PreviousProductId)
            JOIN dbo.SnapshotWorksheets worksheet ON worksheet.Id = product.SnapshotWorksheetId
            WHERE EXISTS (SELECT 1 FROM #ExportProductKeys selected
                WHERE selected.CarModelId = worksheet.CarModelId
                    AND selected.ProductNo = product.ProductNo COLLATE Latin1_General_100_BIN2_UTF8)
                AND EXISTS (SELECT 1 FROM #ExportActual actual WHERE actual.VarianceRunId = result.VarianceRunId);
            CREATE CLUSTERED INDEX IX_ExportEventResults ON #ExportEventResults(VarianceRunId, CarModelId, ProductNo);

            -- Resolve each required ACTUAL detail once, before it is reused across output snapshots.
            -- EXISTS limits work without multiplying or collapsing details sharing an SR issue date.
            SELECT detail.Id, detail.VarianceResultId, detail.SrIssueDate, detail.ComparisonStatus,
                detail.PreviousOrderDetailId, detail.LatestOrderDetailId, detail.VarianceQty, detail.VarianceCum,
                previous.OriginalQty AS ForecastQty, latest.OriginalQty AS ActualQty,
                period.EtdPort, period.SrNumber
            INTO #ExportEventDetails
            FROM dbo.VarianceDetails detail
            LEFT JOIN dbo.SnapshotOrderDetails previous ON previous.Id = detail.PreviousOrderDetailId
            LEFT JOIN dbo.SnapshotOrderDetails latest ON latest.Id = detail.LatestOrderDetailId
            LEFT JOIN dbo.SnapshotPeriods period ON period.Id = COALESCE(latest.SnapshotPeriodId, previous.SnapshotPeriodId)
            WHERE EXISTS (
                SELECT 1 FROM #ExportEventResults result
                JOIN #ExportActual actual ON actual.VarianceRunId = result.VarianceRunId
                    AND actual.SrIssueDateForRow = detail.SrIssueDate
                WHERE result.Id = detail.VarianceResultId
            );
            CREATE CLUSTERED INDEX IX_ExportEventDetails ON #ExportEventDetails(VarianceResultId, SrIssueDate);

            SELECT r.*, r.SnapshotDate AS SrIssue,
                CASE WHEN r.SrIssueDate IS NULL THEN NULL WHEN actual.SnapshotVersionId IS NOT NULL THEN 'ACTUAL' ELSE 'FORECAST' END AS Segment,
                actual.SnapshotVersionId AS ActualSnapshotVersionId, actual.SnapshotDate AS ActualSnapshotDate,
                actual.VarianceRunId AS ActualVarianceRunId, actual.PreviousVersionId AS ActualPreviousVersionId,
                actual.ActualUntilDate AS ActualEventBoundary,
                eventResult.Id AS ActualResultId, eventResult.Classification AS ActualClassification,
                eventResult.ReviewReason AS ActualReviewReason, eventDetail.Id AS ActualVarianceDetailId,
                eventDetail.ComparisonStatus AS ActualComparisonStatus,
                eventDetail.PreviousOrderDetailId AS ActualPreviousOrderDetailId,
                eventDetail.LatestOrderDetailId AS ActualLatestOrderDetailId,
                CASE WHEN eventResult.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3))
                    ELSE eventDetail.ForecastQty END AS ActualForecastQty,
                eventDetail.ActualQty AS ActualQty,
                eventDetail.EtdPort AS ActualEtdPort, eventDetail.SrNumber AS ActualSrNumber,
                CASE WHEN r.ProductId = COALESCE(r.LatestProductId, r.PreviousProductId) THEN eventDetail.VarianceQty END AS VarianceQty,
                CASE WHEN r.ProductId = COALESCE(r.LatestProductId, r.PreviousProductId) THEN eventDetail.VarianceCum END AS VarianceCum
            INTO #ExportResult
            FROM #ExportRows r
            LEFT JOIN #ExportActual actual ON actual.SnapshotDateForRow = r.SnapshotDate
                AND actual.SrIssueDateForRow = r.SrIssueDate
            LEFT JOIN #ExportEventResults eventResult ON eventResult.VarianceRunId = actual.VarianceRunId
                AND eventResult.CarModelId = r.CarModelId AND eventResult.ProductNo = r.ProductNo
            LEFT JOIN #ExportEventDetails eventDetail ON eventDetail.VarianceResultId = eventResult.Id
                AND eventDetail.SrIssueDate = r.SrIssueDate
            OPTION (MAXDOP 1);
            CREATE CLUSTERED INDEX IX_ExportResult ON #ExportResult(CarModelId, ProductSortOrder, SnapshotDate, SnapshotVersionId, SourceRowNumber, ProductId, EntryKind, EntryId) WITH (MAXDOP = 1);
            SELECT * FROM #ExportResult
            ORDER BY CarModelId, ProductSortOrder, SnapshotDate,
                SnapshotVersionId, SourceRowNumber, ProductId, EntryKind, EntryId;
            SQL;

        if (! $reportOnly) {
            return $sql;
        }

        $sql = str_replace([
            'SELECT i.*, model.CarModelName, p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 AS ProductNo, p.SourceCarName, p.Family, p.JigType, p.LineNumber,',
            'e.PreviousQty, e.PreviousCum, e.VarianceQty AS StoredVarianceQty, e.VarianceCum AS StoredVarianceCum, e.ComparisonStatus,',
            'e.OrderDetailId, e.PreviousOrderDetailId, e.VarianceDetailId',
        ], [
            'SELECT i.SnapshotVersionId, i.SnapshotDate, i.ActualUntilDate, i.ProductId, i.ResultId,
                    i.Classification, i.ReviewReason, i.PreviousProductId, i.LatestProductId, i.CarModelId, i.WorksheetName,
                    model.CarModelName, p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 AS ProductNo,
                    p.SourceCarName, p.Family,',
            'e.PreviousQty,',
            'e.OrderDetailId',
        ], $sql);

        $start = strpos($sql, 'SELECT r.*, r.SnapshotDate AS SrIssue,');
        if ($start === false) {
            throw new LogicException('Export result projection was not found.');
        }
        $end = strpos($sql, 'INTO #ExportResult', $start);
        if ($end === false) {
            throw new LogicException('Export result materialization was not found.');
        }
        $sql = substr_replace($sql, <<<'SQL'
            SELECT r.CarModelId, r.CarModelName, r.ProductNo, r.SnapshotVersionId, r.ProductId,
                r.ProductSortOrder, r.SourceRowNumber, r.WorksheetName,
                r.DuplicateOfProductId, r.EntryKind, r.EntryId, r.OrderDetailId,
                r.SourceCarName, r.CvCode, r.Family, r.SnapshotDate, r.Classification, r.ReviewReason,
                r.SrNumber, r.EtdPort, r.OriginalQty, r.OriginalCum, r.SrIssueDate, r.ActualUntilDate,
                actual.SnapshotVersionId AS ActualSnapshotVersionId,
                eventDetail.Id AS ActualVarianceDetailId, eventDetail.EtdPort AS ActualEtdPort,
                eventResult.Classification AS ActualClassification,
                CASE WHEN r.ProductId = COALESCE(r.LatestProductId, r.PreviousProductId) THEN eventDetail.VarianceQty END AS VarianceQty,
                CASE WHEN eventResult.Classification = 'NEW_ORDER' THEN CAST(0 AS decimal(18,3))
                    ELSE eventDetail.ForecastQty END AS ActualForecastQty,
                eventDetail.ActualQty AS ActualQty, r.PreviousQty

            SQL, $start, $end - $start);

        $sql = str_replace('SELECT * FROM #ExportResult',
            'SELECT CarModelId, CarModelName, WorksheetName, ProductNo, SnapshotVersionId, ProductId, DuplicateOfProductId, EntryKind, OrderDetailId,
                SourceCarName, CvCode, Family, SnapshotDate, Classification, ReviewReason,
                SrNumber, EtdPort, OriginalQty, OriginalCum, SrIssueDate, ActualUntilDate,
                ActualSnapshotVersionId, ActualVarianceDetailId, ActualEtdPort, ActualClassification,
                VarianceQty, ActualForecastQty, ActualQty, PreviousQty FROM #ExportResult', $sql);

        return $this->optimizeReportSql($sql);
    }

    /**
     * Optimize the report-only projection without changing the general export query.
     */
    private function optimizeReportSql(string $sql): string
    {
        // Report-only query: preserve the original projection, correlation keys,
        // row multiplicity, and final sort order.
        $start=strpos($sql,'SELECT s.*, productKey.ProductSortOrder, COALESCE(e.EntryKind, 0) EntryKind, COALESCE(e.EntryId, 0) EntryId,');
        $end=strpos($sql,'CREATE NONCLUSTERED INDEX IX_ExportRows_Dates ON #ExportRows(SnapshotDate, SrIssueDate);');
        if ($start===false || $end===false || $start>=$end || substr_count($sql,'?')!==7) {
            throw new LogicException('Unexpected report SQL shape.');
        }
        $oldGroup=substr($sql,$start,$end-$start);
        if (!str_contains($oldGroup,'OUTER APPLY (') || substr_count($oldGroup,'UNION ALL')!==2
            || !str_contains($oldGroup,'e.PreviousQty,') || !str_contains($oldGroup,'e.OrderDetailId')) {
            throw new LogicException('Unexpected Order/Variance projection.');
        }
        // Deduplicate only the four correlation keys, NOT the report rows.
        // Materialize the three event branches in set-based joins, then LEFT JOIN
        // back to every original selected row (preserving OUTER APPLY empty cases).
        $newGroup=<<<'SQL'
        SELECT DISTINCT ProductId, ResultId, LatestProductId, PreviousProductId
        INTO #ExportEntryKeys
        FROM #ExportSelected;
        CREATE UNIQUE CLUSTERED INDEX IX_ExportEntryKeys ON #ExportEntryKeys(ProductId, ResultId, LatestProductId, PreviousProductId);

        SELECT entries.* INTO #ExportEntries FROM (
            SELECT k.ProductId, k.ResultId, k.LatestProductId, k.PreviousProductId,
                0 AS EntryKind, d.Id AS EntryId, period.SrIssueDate, period.SrNumber, period.EtdPort,
                d.OriginalQty, d.OriginalCum, old.OriginalQty AS PreviousQty,
                d.Id AS OrderDetailId
            FROM #ExportEntryKeys k
            JOIN dbo.SnapshotOrderDetails d ON d.SnapshotProductId=k.ProductId
            JOIN dbo.SnapshotPeriods period ON period.Id=d.SnapshotPeriodId
            LEFT JOIN dbo.VarianceDetails vd ON vd.VarianceResultId=k.ResultId AND vd.LatestOrderDetailId=d.Id
            LEFT JOIN dbo.SnapshotOrderDetails old ON old.Id=vd.PreviousOrderDetailId
            WHERE k.LatestProductId IS NOT NULL

            UNION ALL

            SELECT k.ProductId,k.ResultId,k.LatestProductId,k.PreviousProductId,
                1,vd.Id,vd.SrIssueDate,period.SrNumber,period.EtdPort,
                NULL,NULL,old.OriginalQty,NULL
            FROM #ExportEntryKeys k
            JOIN dbo.VarianceDetails vd ON vd.VarianceResultId=k.ResultId AND vd.LatestOrderDetailId IS NULL
            LEFT JOIN dbo.SnapshotOrderDetails old ON old.Id=vd.PreviousOrderDetailId
            LEFT JOIN dbo.SnapshotPeriods period ON period.Id=old.SnapshotPeriodId
            WHERE k.ProductId=COALESCE(k.LatestProductId,k.PreviousProductId)

            UNION ALL

            SELECT k.ProductId,k.ResultId,k.LatestProductId,k.PreviousProductId,
                2,old.Id,period.SrIssueDate,period.SrNumber,period.EtdPort,
                NULL,NULL,old.OriginalQty,NULL
            FROM #ExportEntryKeys k
            JOIN dbo.SnapshotOrderDetails old ON old.SnapshotProductId=k.ProductId
            JOIN dbo.SnapshotPeriods period ON period.Id=old.SnapshotPeriodId
            WHERE k.LatestProductId IS NULL
                AND NOT EXISTS (SELECT 1 FROM dbo.VarianceDetails vd WHERE vd.VarianceResultId=k.ResultId)
        ) entries;
        CREATE CLUSTERED INDEX IX_ExportEntries ON #ExportEntries(ProductId, ResultId, LatestProductId, PreviousProductId);

        SELECT s.*, productKey.ProductSortOrder, COALESCE(e.EntryKind, 0) EntryKind, COALESCE(e.EntryId, 0) EntryId,
            e.SrIssueDate,e.SrNumber,e.EtdPort,e.OriginalQty,e.OriginalCum,e.PreviousQty,e.OrderDetailId
        INTO #ExportRows
        FROM #ExportSelected s
        JOIN #ExportProductKeys productKey ON productKey.CarModelId=s.CarModelId AND productKey.ProductNo=s.ProductNo
        LEFT JOIN #ExportEntries e ON e.ProductId=s.ProductId
            AND e.ResultId IS NOT DISTINCT FROM s.ResultId
            AND e.LatestProductId IS NOT DISTINCT FROM s.LatestProductId
            AND e.PreviousProductId IS NOT DISTINCT FROM s.PreviousProductId;
        DROP TABLE #ExportEntries, #ExportEntryKeys;

        SQL;
        $candidate=substr_replace($sql,$newGroup,$start,$end-$start);
        if (substr_count($candidate,'?')!==7) {
            throw new LogicException('Candidate changed the parameter count.');
        }

        // Stream the final ordered projection without a second temp-table materialization.
        $start=strpos($candidate,'SELECT r.CarModelId, r.CarModelName, r.ProductNo, r.SnapshotVersionId, r.ProductId,');
        $into=strpos($candidate,'INTO #ExportResult');
        $option=strpos($candidate,'OPTION (MAXDOP 1);',$into===false?0:$into);
        $final=strpos($candidate,'SELECT CarModelId, CarModelName, WorksheetName, ProductNo, SnapshotVersionId, ProductId, DuplicateOfProductId, EntryKind, OrderDetailId,');
        if ($start===false||$into===false||$option===false||$final===false
            || !($start<$into&&$into<$option&&$option<$final)
            || !str_contains(substr($candidate,$option,$final-$option),'CREATE CLUSTERED INDEX IX_ExportResult')) {
            throw new LogicException('Unexpected final materialization SQL shape.');
        }
        $tail=trim(substr($candidate,$final));
        if (substr_count($tail,'FROM #ExportResult')!==1||!str_ends_with($tail,';')) {
            throw new LogicException('Unexpected final projection.');
        }
        $tail=str_replace('FROM #ExportResult','FROM ExportResultRows',$tail);
        $candidate=substr($candidate,0,$start)
            .";WITH ExportResultRows AS (\n"
            .substr($candidate,$start,$into-$start)
            .substr($candidate,$into+strlen('INTO #ExportResult'),$option-($into+strlen('INTO #ExportResult')))
            ."\n)\n".substr($tail,0,-1)." OPTION (MAXDOP 1);";
        if(substr_count($candidate,'?')!==7||str_contains($candidate,'INTO #ExportResult')) {
            throw new LogicException('Combined SQL validation failed.');
        }

        return $candidate;
    }
}
