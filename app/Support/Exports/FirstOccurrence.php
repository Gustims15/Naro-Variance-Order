<?php

namespace App\Support\Exports;

use Illuminate\Support\Facades\DB;
use LogicException;

final class FirstOccurrence
{
    public const TYPES = ['NEW_PRODUCT', 'NEW_ORDER'];

    // Freeze the global history once for the batch, before UI filters narrow the candidates.
    public static function history(string $end): array
    {
        return DB::table('dbo.SnapshotVersions as v')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->where('v.IsActive', true)->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)->where('b.Status', 'COMPLETED')
            ->where('s.SnapshotDate', '<=', $end)->orderBy('v.Id')
            ->pluck('v.Id')->map(static fn ($id) => (int) $id)->all();
    }

    public static function restrict(string $sql, string $type): string
    {
        $anchor = 'CREATE CLUSTERED INDEX IX_ExportSelected ON #ExportSelected(ProductId, ResultId);';
        if (substr_count($sql, $anchor) !== 1 || ! in_array($type, self::TYPES, true)) {
            throw new LogicException('Unexpected first occurrence report scope.');
        }

        $history = <<<'SQL'

        SELECT DISTINCT ProductNo INTO #FirstCandidates FROM #ExportSelected;
        CREATE UNIQUE CLUSTERED INDEX IX_FirstCandidates ON #FirstCandidates(ProductNo);
        SELECT c.ProductNo, p.Id ProductId, s.SnapshotDate
        INTO #FirstHistory
        FROM OPENJSON(?) j
        JOIN dbo.SnapshotVersions v ON v.Id = CAST(j.value AS int)
        JOIN dbo.Snapshots s ON s.Id = v.SnapshotId
        JOIN dbo.SnapshotWorksheets w ON w.SnapshotVersionId = v.Id
        JOIN dbo.SnapshotProducts p ON p.SnapshotWorksheetId = w.Id
        JOIN #FirstCandidates c ON c.ProductNo = p.ProductNo COLLATE Latin1_General_100_BIN2_UTF8;
        CREATE UNIQUE CLUSTERED INDEX IX_FirstHistory ON #FirstHistory(ProductId);
        SELECT ProductNo, MIN(SnapshotDate) FirstSeen INTO #FirstSeen
        FROM #FirstHistory GROUP BY ProductNo;
        CREATE UNIQUE CLUSTERED INDEX IX_FirstSeen ON #FirstSeen(ProductNo);

SQL;
        $orders = <<<'SQL'
        SELECT h.ProductNo, MIN(h.SnapshotDate) FirstActivity INTO #FirstActivity
        FROM #FirstHistory h
        JOIN dbo.SnapshotOrderDetails d ON d.SnapshotProductId = h.ProductId
        WHERE d.OriginalQty > 0 OR d.OriginalCum > 0
        GROUP BY h.ProductNo;
        CREATE UNIQUE CLUSTERED INDEX IX_FirstActivity ON #FirstActivity(ProductNo);

SQL;
        $events = <<<'SQL'
        SELECT DISTINCT x.CarModelId, x.ProductNo INTO #FirstEvents
        FROM #ExportSelected x
        JOIN #FirstSeen f ON f.ProductNo = x.ProductNo
        JOIN #FirstHistory h ON h.ProductId = x.ProductId AND h.SnapshotDate = x.SnapshotDate
        WHERE x.SnapshotDate > (SELECT MIN(SnapshotDate) FROM #ExportManifest)
SQL;
        $predicate = $type === 'NEW_PRODUCT' ? ' AND x.SnapshotDate = f.FirstSeen' : <<<'SQL'

          AND x.SnapshotDate > f.FirstSeen
          AND EXISTS (SELECT 1 FROM #FirstActivity a WHERE a.ProductNo = x.ProductNo AND a.FirstActivity = x.SnapshotDate)
          AND EXISTS (SELECT 1 FROM dbo.SnapshotOrderDetails d WHERE d.SnapshotProductId = x.ProductId
                      AND d.OriginalQty > 0 AND d.OriginalCum > 0)
SQL;
        $keep = <<<'SQL'
;
        CREATE UNIQUE CLUSTERED INDEX IX_FirstEvents ON #FirstEvents(CarModelId, ProductNo);
        DELETE x FROM #ExportSelected x WHERE NOT EXISTS (
            SELECT 1 FROM #FirstEvents e WHERE e.CarModelId = x.CarModelId AND e.ProductNo = x.ProductNo
        );

SQL;
        return str_replace($anchor, $anchor.$history.($type === 'NEW_ORDER' ? $orders : '').$events.$predicate.$keep, $sql);
    }
}
