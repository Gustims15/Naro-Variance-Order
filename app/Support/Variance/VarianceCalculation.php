<?php

namespace App\Support\Variance;

use App\Models\VarianceRun;
use App\Support\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use LogicException;

final class VarianceCalculation
{
    public function __construct(private readonly AuditService $audit) {}

    public function calculate(VarianceRun $run): void
    {
        if (DB::transactionLevel() < 1 || $run->Status !== 'PROCESSING') {
            throw new LogicException('Variance calculation requires a locked processing transaction.');
        }
        $context = $this->audit->requireContext();
        try {
            DB::statement(<<<'SQL'
                SET NOCOUNT ON;
                DECLARE @previous int = ?, @latest int = ?, @run int = ?;
                DECLARE @actor varchar(128) = ?, @pc varchar(253) = ?, @at datetime = ?;

                SELECT p.Id, w.SnapshotVersionId, w.CarModelId,
                    p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 AS ProductNo,
                    p.Family, p.JigType, p.SourceCarName, p.OpeningBalance
                INTO #VarianceProducts
                FROM dbo.SnapshotProducts p
                JOIN dbo.SnapshotWorksheets w ON w.Id = p.SnapshotWorksheetId
                WHERE w.SnapshotVersionId IN (@previous, @latest);
                CREATE UNIQUE CLUSTERED INDEX IX_VP_Id ON #VarianceProducts(Id);

                SELECT d.Id, d.SnapshotProductId, t.SrIssueDate, d.OriginalQty, d.OriginalCum,
                    d.CumValidationStatus, t.SrNumber COLLATE Latin1_General_100_BIN2_UTF8 AS SrNumber, t.EtdPort,
                    COUNT(*) OVER (PARTITION BY d.SnapshotProductId, t.EtdPort) AS EtdCount,
                    COUNT(*) OVER (PARTITION BY d.SnapshotProductId, t.SrIssueDate) AS DateCount
                INTO #VarianceSource
                FROM dbo.SnapshotOrderDetails d
                JOIN #VarianceProducts p ON p.Id = d.SnapshotProductId
                JOIN dbo.SnapshotPeriods t ON t.Id = d.SnapshotPeriodId;
                CREATE CLUSTERED INDEX IX_VS_ProductDate ON #VarianceSource(SnapshotProductId, SrIssueDate);
                CREATE UNIQUE INDEX IX_VS_Id ON #VarianceSource(Id);

                SELECT SnapshotVersionId, CarModelId, ProductNo, MIN(Id) AS ProductId,
                    CAST(0 AS bit) AS Conflict
                INTO #VarianceGroups
                FROM #VarianceProducts
                GROUP BY SnapshotVersionId, CarModelId, ProductNo;
                CREATE UNIQUE CLUSTERED INDEX IX_VG_Key ON #VarianceGroups(SnapshotVersionId, CarModelId, ProductNo);

                UPDATE g SET Conflict = 1
                FROM #VarianceGroups g
                WHERE EXISTS (
                    SELECT 1 FROM #VarianceProducts p
                    JOIN #VarianceProducts canonical ON canonical.Id = g.ProductId
                    WHERE p.SnapshotVersionId = g.SnapshotVersionId AND p.CarModelId = g.CarModelId
                        AND p.ProductNo = g.ProductNo AND (
                            EXISTS (SELECT p.Family, p.JigType, p.SourceCarName, p.OpeningBalance
                                EXCEPT SELECT canonical.Family, canonical.JigType, canonical.SourceCarName, canonical.OpeningBalance)
                            OR EXISTS (SELECT SrIssueDate, SrNumber, EtdPort, OriginalQty, OriginalCum FROM #VarianceSource WHERE SnapshotProductId = p.Id
                                EXCEPT SELECT SrIssueDate, SrNumber, EtdPort, OriginalQty, OriginalCum FROM #VarianceSource WHERE SnapshotProductId = g.ProductId)
                            OR EXISTS (SELECT SrIssueDate, SrNumber, EtdPort, OriginalQty, OriginalCum FROM #VarianceSource WHERE SnapshotProductId = g.ProductId
                                EXCEPT SELECT SrIssueDate, SrNumber, EtdPort, OriginalQty, OriginalCum FROM #VarianceSource WHERE SnapshotProductId = p.Id)
                            OR EXISTS (SELECT 1 FROM #VarianceSource WHERE SnapshotProductId = p.Id AND DateCount > 1)
                        )
                );

                SELECT old.ProductId AS PreviousProductId, new.ProductId AS LatestProductId,
                    CASE WHEN old.Conflict = 1 OR new.Conflict = 1 THEN 'DUPLICATE_MATCHING_KEY'
                        WHEN old.ProductId IS NOT NULL AND new.ProductId IS NOT NULL AND EXISTS (
                            SELECT p.Family, p.JigType, p.SourceCarName FROM #VarianceProducts p WHERE p.Id = old.ProductId
                            EXCEPT SELECT p.Family, p.JigType, p.SourceCarName FROM #VarianceProducts p WHERE p.Id = new.ProductId
                        ) THEN 'PRODUCT_ATTRIBUTES_MISMATCH' ELSE NULL END AS ReviewReason
                INTO #VariancePairs
                FROM (SELECT * FROM #VarianceGroups WHERE SnapshotVersionId = @previous) old
                FULL OUTER JOIN (SELECT * FROM #VarianceGroups WHERE SnapshotVersionId = @latest) new
                    ON old.CarModelId = new.CarModelId AND old.ProductNo = new.ProductNo;

                INSERT INTO dbo.VarianceResults
                    (VarianceRunId, PreviousProductId, LatestProductId, Classification, ReviewReason,
                        ComparedPeriods, RegisterDate, RegisterUser, RegisterPc)
                SELECT @run, PreviousProductId, LatestProductId,
                    CASE WHEN ReviewReason IS NOT NULL THEN 'NEEDS_REVIEW'
                        WHEN @previous IS NULL THEN 'BASELINE'
                        WHEN PreviousProductId IS NULL THEN 'NEW_ORDER'
                        WHEN LatestProductId IS NULL THEN 'RETAIN' ELSE 'UNCHANGED' END,
                    ReviewReason, 0, @at, @actor, @pc
                FROM #VariancePairs;

                SELECT r.Id AS ResultId, old.Id AS PreviousId, new.Id AS LatestId
                INTO #VariancePeriodMatches
                FROM dbo.VarianceResults r
                JOIN #VarianceSource old ON old.SnapshotProductId = r.PreviousProductId
                JOIN #VarianceSource new ON new.SnapshotProductId = r.LatestProductId
                    AND new.SrIssueDate = old.SrIssueDate
                WHERE r.VarianceRunId = @run AND r.ReviewReason IS NULL;
                CREATE UNIQUE CLUSTERED INDEX IX_VPM_Previous ON #VariancePeriodMatches(PreviousId);
                CREATE UNIQUE INDEX IX_VPM_Latest ON #VariancePeriodMatches(LatestId);


                INSERT INTO #VariancePeriodMatches (ResultId, PreviousId, LatestId)
                SELECT r.Id, old.Id, new.Id
                FROM dbo.VarianceResults r
                JOIN #VarianceSource old ON old.SnapshotProductId = r.PreviousProductId
                JOIN #VarianceSource new ON new.SnapshotProductId = r.LatestProductId
                    AND new.EtdPort = old.EtdPort
                    AND old.EtdCount = 1 AND new.EtdCount = 1
                WHERE r.VarianceRunId = @run AND r.ReviewReason IS NULL
                    AND old.EtdPort IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM #VariancePeriodMatches m WHERE m.PreviousId = old.Id)
                    AND NOT EXISTS (SELECT 1 FROM #VariancePeriodMatches m WHERE m.LatestId = new.Id);

                INSERT INTO dbo.VarianceDetails
                    (VarianceResultId, SrIssueDate, PreviousOrderDetailId, LatestOrderDetailId,
                        VarianceQty, VarianceCum, ComparisonStatus, RegisterDate, RegisterUser, RegisterPc)
                SELECT r.Id, COALESCE(new.SrIssueDate, old.SrIssueDate), old.Id, new.Id,
                    CASE WHEN r.Classification = 'NEW_ORDER' THEN new.OriginalQty
                        WHEN old.OriginalQty IS NOT NULL AND new.OriginalQty IS NOT NULL
                        THEN new.OriginalQty - old.OriginalQty END,
                    new.OriginalCum - old.OriginalCum,
                    CASE WHEN r.Classification IN ('BASELINE', 'NEW_ORDER', 'RETAIN') THEN r.Classification
                        WHEN old.Id IS NULL OR new.Id IS NULL THEN 'PERIOD_MISSING'
                        WHEN old.OriginalQty IS NULL OR new.OriginalQty IS NULL THEN 'QTY_MISSING'
                        WHEN new.OriginalQty > old.OriginalQty THEN 'INCREASED'
                        WHEN new.OriginalQty < old.OriginalQty THEN 'DECREASED' ELSE 'UNCHANGED' END,
                    @at, @actor, @pc
                FROM dbo.VarianceResults r
                CROSS APPLY (
                    SELECT m.PreviousId, latest.Id AS LatestId
                    FROM #VarianceSource latest
                    LEFT JOIN #VariancePeriodMatches m ON m.LatestId = latest.Id
                    WHERE latest.SnapshotProductId = r.LatestProductId
                    UNION ALL
                    SELECT previous.Id, NULL
                    FROM #VarianceSource previous
                    WHERE previous.SnapshotProductId = r.PreviousProductId
                        AND NOT EXISTS (SELECT 1 FROM #VariancePeriodMatches m WHERE m.PreviousId = previous.Id)
                ) details
                LEFT JOIN #VarianceSource old ON old.Id = details.PreviousId
                LEFT JOIN #VarianceSource new ON new.Id = details.LatestId
                WHERE r.VarianceRunId = @run AND r.ReviewReason IS NULL;

                UPDATE r SET
                    UpdateDate = GETDATE(), UpdateUser = @actor, UpdatePc = @pc,
                    PreviousTotalQty = CASE WHEN r.Classification = 'NEW_ORDER' THEN 0
                        WHEN totals.Periods > 0 AND totals.OldCount = totals.Periods AND totals.OldMissing = 0 THEN totals.OldQty END,
                    LatestTotalQty = CASE WHEN totals.Periods > 0 AND totals.NewCount = totals.Periods AND totals.NewMissing = 0 THEN totals.NewQty END,
                    TotalIncrease = CASE WHEN totals.Compared > 0 AND totals.Missing = 0 THEN totals.IncreaseQty END,
                    TotalDecrease = CASE WHEN totals.Compared > 0 AND totals.Missing = 0 THEN totals.DecreaseQty END,
                    NetVariance = CASE WHEN totals.Compared > 0 AND totals.Missing = 0 THEN totals.NetQty END,
                    ComparedPeriods = COALESCE(totals.Compared, 0),
                    Classification = CASE WHEN r.ReviewReason IS NOT NULL THEN 'NEEDS_REVIEW'
                        WHEN r.Classification IN ('BASELINE', 'NEW_ORDER', 'RETAIN') THEN r.Classification
                        WHEN totals.Missing > 0 OR (totals.Compared = 0 AND totals.Periods = 0) THEN 'NEEDS_REVIEW'
                        WHEN totals.IncreaseQty > 0 AND totals.DecreaseQty > 0 THEN 'MIXED'
                        WHEN totals.IncreaseQty > 0 THEN 'INCREASED'
                        WHEN totals.DecreaseQty > 0 THEN 'DECREASED' ELSE 'UNCHANGED' END,
                    ReviewReason = COALESCE(r.ReviewReason,
                        CASE WHEN r.Classification NOT IN ('BASELINE', 'NEW_ORDER', 'RETAIN')
                            AND (totals.Missing > 0 OR (totals.Compared = 0 AND totals.Periods = 0))
                            THEN 'PERIOD_OR_QTY_MISSING' END)
                FROM dbo.VarianceResults r
                CROSS APPLY (
                    SELECT COUNT(*) AS Periods, COUNT(old.Id) AS OldCount, COUNT(new.Id) AS NewCount,
                        SUM(CASE WHEN old.Id IS NOT NULL AND old.OriginalQty IS NULL THEN 1 ELSE 0 END) AS OldMissing,
                        SUM(CASE WHEN new.Id IS NOT NULL AND new.OriginalQty IS NULL THEN 1 ELSE 0 END) AS NewMissing,
                        SUM(old.OriginalQty) AS OldQty, SUM(new.OriginalQty) AS NewQty,
                        COUNT(d.VarianceQty) AS Compared,
                        COUNT(d.PreviousOrderDetailId) - COUNT(d.VarianceQty) AS Missing,
                        SUM(CASE WHEN d.VarianceQty > 0 THEN d.VarianceQty ELSE 0 END) AS IncreaseQty,
                        SUM(CASE WHEN d.VarianceQty < 0 THEN -d.VarianceQty ELSE 0 END) AS DecreaseQty,
                        SUM(d.VarianceQty) AS NetQty
                    FROM dbo.VarianceDetails d
                    LEFT JOIN #VarianceSource old ON old.Id = d.PreviousOrderDetailId
                    LEFT JOIN #VarianceSource new ON new.Id = d.LatestOrderDetailId
                    WHERE d.VarianceResultId = r.Id
                ) totals
                WHERE r.VarianceRunId = @run;
                SQL, [$run->PreviousVersionId, $run->LatestVersionId, $run->Id,
                $context->verifiedActor, $context->verifiedDevice, $context->writeTimestamp()->format('Y-m-d\TH:i:s.v')]);
        } finally {
            DB::statement('DROP TABLE IF EXISTS #VariancePeriodMatches, #VariancePairs, #VarianceGroups, #VarianceSource, #VarianceProducts');
        }
    }
}
