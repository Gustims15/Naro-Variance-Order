WITH Manifest AS (
    SELECT m.* FROM OPENJSON(?) WITH (
        SnapshotVersionId int, CvVersionId int, VarianceRunId int, PreviousVersionId int,
        SnapshotDate date, ActualUntilDate date, AlgorithmVersion varchar(30), IsOutput bit
    ) m
    JOIN dbo.SnapshotVersions v ON v.Id = m.SnapshotVersionId AND v.CustomerId = ?
    JOIN dbo.VarianceRuns run ON run.Id = m.VarianceRunId
        AND run.LatestVersionId = m.SnapshotVersionId
        AND run.PreviousVersionId IS NOT DISTINCT FROM m.PreviousVersionId
        AND run.AlgorithmVersion = m.AlgorithmVersion AND run.ActualUntilDate = m.ActualUntilDate
), Models AS (SELECT CAST(value AS int) Id FROM OPENJSON(?)),
Products AS (SELECT CAST(value AS varchar(100)) COLLATE Latin1_General_100_BIN2_UTF8 ProductNo FROM OPENJSON(?)),
Options AS (SELECT CAST(? AS varchar(20)) Mode, CAST(? AS nvarchar(max)) CvIds),
CursorPosition AS (
    SELECT * FROM OPENJSON(?) WITH (CarModelId int, ProductNo varchar(100), SnapshotDate date,
        SnapshotVersionId int, ProductId int, EntryKind int, EntryId int)
),
Identities AS (
    -- Keep every original product, including conflicting and identical duplicate source rows.
    SELECT m.*, p.Id ProductId, r.Id ResultId, r.Classification, r.ReviewReason,
        r.PreviousProductId, r.LatestProductId, w.CarModelId
    FROM Manifest m
    JOIN dbo.SnapshotWorksheets w ON w.SnapshotVersionId = m.SnapshotVersionId
    JOIN dbo.SnapshotProducts p ON p.SnapshotWorksheetId = w.Id
    LEFT JOIN dbo.SnapshotProducts canonical ON canonical.SnapshotWorksheetId = w.Id
        AND canonical.ProductNo = p.ProductNo
        AND EXISTS (SELECT 1 FROM dbo.VarianceResults r WHERE r.VarianceRunId = m.VarianceRunId AND r.LatestProductId = canonical.Id)
    LEFT JOIN dbo.VarianceResults r ON r.VarianceRunId = m.VarianceRunId AND r.LatestProductId = canonical.Id
    WHERE m.IsOutput = 1
    UNION ALL
    -- RETAIN and old-only review identities have no latest product, but still belong to this snapshot comparison.
    SELECT m.*, p.Id, r.Id, r.Classification, r.ReviewReason,
        r.PreviousProductId, r.LatestProductId, w.CarModelId
    FROM Manifest m
    JOIN dbo.VarianceResults r ON r.VarianceRunId = m.VarianceRunId AND r.LatestProductId IS NULL
    JOIN dbo.SnapshotProducts p ON p.Id = r.PreviousProductId
    JOIN dbo.SnapshotWorksheets w ON w.Id = p.SnapshotWorksheetId
    WHERE m.IsOutput = 1
), Selected AS (
    SELECT i.*, model.CarModelName, p.ProductNo, p.SourceCarName, p.Family, p.JigType, p.LineNumber,
        p.SourceRowNumber, p.DuplicateOfProductId, cv.CvId, cv.CvCode
    FROM Identities i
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
    CROSS JOIN Options o
    WHERE (NOT EXISTS (SELECT 1 FROM Models) OR i.CarModelId IN (SELECT Id FROM Models))
        AND (o.Mode <> 'products' OR p.ProductNo IN (SELECT ProductNo FROM Products))
        -- Membership, not a join to the selected IDs: selecting multiple CVs cannot multiply rows.
        AND (o.Mode <> 'cv' OR EXISTS (SELECT 1 FROM OPENJSON(o.CvIds) selectedCv WHERE CAST(selectedCv.value AS int) = cv.CvId))
), ExportRows AS (
    SELECT s.*, COALESCE(e.EntryKind, 0) EntryKind, COALESCE(e.EntryId, 0) EntryId,
        e.SrIssueDate, e.SrNumber, e.EtdPort, e.OriginalQty, e.OriginalCum,
        e.PreviousQty, e.PreviousCum, e.VarianceQty AS StoredVarianceQty, e.VarianceCum AS StoredVarianceCum, e.ComparisonStatus,
        e.OrderDetailId, e.PreviousOrderDetailId, e.VarianceDetailId
    FROM Selected s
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
    ) e
)
SELECT TOP (?) r.*, r.SnapshotDate AS SrIssue,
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
        ELSE eventPrevious.OriginalQty END AS ActualForecastQty,
    eventLatest.OriginalQty AS ActualQty,
    eventPeriod.EtdPort AS ActualEtdPort, eventPeriod.SrNumber AS ActualSrNumber,
    CASE WHEN r.ProductId = COALESCE(r.LatestProductId, r.PreviousProductId) THEN eventDetail.VarianceQty END AS VarianceQty,
    CASE WHEN r.ProductId = COALESCE(r.LatestProductId, r.PreviousProductId) THEN eventDetail.VarianceCum END AS VarianceCum
FROM ExportRows r
OUTER APPLY (

    SELECT TOP (1) m.* FROM Manifest m
    WHERE m.ActualUntilDate >= r.SrIssueDate AND m.SnapshotDate <= r.SnapshotDate
    ORDER BY m.SnapshotDate, m.SnapshotVersionId
) actual
OUTER APPLY (
    SELECT result.Id, result.Classification, result.ReviewReason
    FROM dbo.VarianceResults result
    JOIN dbo.SnapshotProducts product ON product.Id = COALESCE(result.LatestProductId, result.PreviousProductId)
    JOIN dbo.SnapshotWorksheets worksheet ON worksheet.Id = product.SnapshotWorksheetId
    WHERE result.VarianceRunId = actual.VarianceRunId
        AND worksheet.CarModelId = r.CarModelId AND product.ProductNo = r.ProductNo
) eventResult
LEFT JOIN dbo.VarianceDetails eventDetail ON eventDetail.VarianceResultId = eventResult.Id
    AND eventDetail.SrIssueDate = r.SrIssueDate
LEFT JOIN dbo.SnapshotOrderDetails eventPrevious ON eventPrevious.Id = eventDetail.PreviousOrderDetailId
LEFT JOIN dbo.SnapshotOrderDetails eventLatest ON eventLatest.Id = eventDetail.LatestOrderDetailId
LEFT JOIN dbo.SnapshotPeriods eventPeriod ON eventPeriod.Id = COALESCE(eventLatest.SnapshotPeriodId, eventPrevious.SnapshotPeriodId)
WHERE NOT EXISTS (SELECT 1 FROM CursorPosition)
    OR EXISTS (SELECT 1 FROM CursorPosition c
        WHERE r.CarModelId > c.CarModelId
            OR (r.CarModelId = c.CarModelId AND r.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 > c.ProductNo COLLATE Latin1_General_100_BIN2_UTF8)
            OR (r.CarModelId = c.CarModelId AND r.ProductNo = c.ProductNo COLLATE Latin1_General_100_BIN2_UTF8 AND (
                r.SnapshotDate > c.SnapshotDate OR (r.SnapshotDate = c.SnapshotDate AND (
                    r.SnapshotVersionId > c.SnapshotVersionId OR (r.SnapshotVersionId = c.SnapshotVersionId AND (
                        r.ProductId > c.ProductId OR (r.ProductId = c.ProductId AND (
                            r.EntryKind > c.EntryKind
                            OR (r.EntryKind = c.EntryKind AND r.EntryId > c.EntryId)
                        ))
                    ))
                ))
            ))
    )
ORDER BY r.CarModelId, r.ProductNo COLLATE Latin1_General_100_BIN2_UTF8, r.SnapshotDate,
    r.SnapshotVersionId, r.ProductId, COALESCE(r.EntryKind, 0), r.EntryId
