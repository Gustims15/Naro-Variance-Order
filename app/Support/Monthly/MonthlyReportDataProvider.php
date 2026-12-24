<?php

namespace App\Support\Monthly;

use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class MonthlyReportDataProvider
{
    public static function monthlyOrderRows(array $filters, array $carmakerScope = [], array $snapshotVersionIds = [], bool $optionsOnly = false): Builder
    {
        $summary = MonthlyReportFilter::isSummary($filters);
        $detailJoin = $summary ? 'leftJoin' : 'join';
        $query = DB::table('dbo.SnapshotProducts as p')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'p.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as v', 'v.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as s', 's.Id', '=', 'v.SnapshotId')
            ->join('dbo.ImportBatches as b', 'b.Id', '=', 'v.ImportBatchId')
            ->join('dbo.SnapshotPeriods as period', 'period.SnapshotWorksheetId', '=', 'worksheet.Id')
            ->where('v.IsDeleted', false)
            ->where('b.IsDeleted', false)
            ->where('b.Status', 'COMPLETED')
            ->whereNotNull('period.TimeChartYear')
            ->whereNotNull('period.TimeChartMonth');

        if (! $optionsOnly) {
            $query->$detailJoin('dbo.SnapshotOrderDetails as detail', function ($join): void {
                $join->on('detail.SnapshotPeriodId', '=', 'period.Id')
                    ->on('detail.SnapshotProductId', '=', 'p.Id')
                    ->on('detail.SnapshotWorksheetId', '=', 'worksheet.Id');
            });
        } elseif (! $summary) {
            // Lookups need only existence, not detail values or duplicate rows.
            $query->whereExists(function (Builder $detail): void {
                $detail->selectRaw('1')->from('dbo.SnapshotOrderDetails as detail')
                    ->whereColumn('detail.SnapshotPeriodId', 'period.Id')
                    ->whereColumn('detail.SnapshotProductId', 'p.Id')
                    ->whereColumn('detail.SnapshotWorksheetId', 'worksheet.Id');
            });
        }

        if ($snapshotVersionIds === []) {
            $query->where('v.IsActive', true);
        } else {
            $query->whereIntegerInRaw('v.Id', $snapshotVersionIds);
        }

        $carmakerIds = $filters['customer_ids'] ?? [];
        if ($carmakerIds === []) {
            $carmakerIds = $carmakerScope;
        }
        if ($carmakerIds !== []) {
            $query->whereIntegerInRaw('v.CarMakerId', $carmakerIds);
        }

        if (! empty($filters['model_ids'])) {
            $query->whereIntegerInRaw('worksheet.CarModelId', $filters['model_ids']);
        }
        if (! empty($filters['families'])) {
            $query->whereIn('p.Family', $filters['families']);
        }

        if ($summary) {
            self::applySummaryCycle($query);
            if (isset($filters['start_period'], $filters['end_period'])) {
                $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [
                    (int) str_replace('-', '', $filters['start_period']),
                    (int) str_replace('-', '', $filters['end_period']),
                ]);
            }

            return $query;
        }

        self::applyReportCycle($query);

        $year = $filters['time_chart_year'] ?? (
            isset($filters['start_period']) ? (int) substr($filters['start_period'], 0, 4) : null
        );
        $month = $filters['time_chart_month'] ?? (
            isset($filters['start_period']) ? (int) substr($filters['start_period'], 5, 2) : null
        );
        if ($year !== null) {
            $query->where('period.TimeChartYear', (int) $year);
        }
        if ($month !== null) {
            $query->where('period.TimeChartMonth', (int) $month);
        }

        return $query;
    }

    /**
     * Monthly Report only: the snapshot must belong to the same TIME CHART
     * month as its order periods. The anchor is the worksheet period whose
     * SR Issue Date equals SnapshotDate, not the snapshot's calendar month.
     * Group unique anchors so ambiguous dates cannot multiply detail rows.
     */
    public static function applyReportCycle(
        Builder $query, string $snapshot = 's', bool $includeUnassigned = false,
    ): Builder {
        $anchors = DB::table('dbo.SnapshotPeriods')
            ->groupBy('SnapshotWorksheetId', 'SrIssueDate')
            ->select(['SnapshotWorksheetId', 'SrIssueDate'])
            ->selectRaw('MAX(TimeChartYear) AS CycleYear, MAX(TimeChartMonth) AS CycleMonth, MAX(TimeChartWeek) AS CycleWeek')
            ->havingRaw('COUNT_BIG(*) = 1');

        return $query->joinSub($anchors, 'report_anchor', function ($join) use ($snapshot): void {
            $join->on('report_anchor.SnapshotWorksheetId', '=', 'worksheet.Id')
                ->on('report_anchor.SrIssueDate', '=', $snapshot.'.SnapshotDate');
        })
            ->where('report_anchor.CycleYear', '>=', 1)
            ->whereBetween('report_anchor.CycleMonth', [1, 12])
            ->whereBetween('report_anchor.CycleWeek', [1, 6])
            ->where(function (Builder $query) use ($includeUnassigned): void {
                $query->where(function (Builder $query): void {
                    $query->whereColumn('period.TimeChartYear', 'report_anchor.CycleYear')
                        ->whereColumn('period.TimeChartMonth', 'report_anchor.CycleMonth');
                });
                if ($includeUnassigned) {
                    // Keep unassigned records separately for validation only,
                    // and only within a worksheet anchored to the chosen month.
                    $query->orWhere(function (Builder $query): void {
                        $query->whereNull('period.TimeChartYear')->orWhereNull('period.TimeChartMonth');
                    });
                }
            });
    }

    /**
     * Monthly Summary only: resolve the cycle from the worksheet period whose
     * SR Issue Date matches the snapshot date. One anchor per worksheet/date;
     * exclude ambiguous anchors rather than multiplying original quantities.
     * Shared by filter options, manifest pinning, timeline and totals.
     */
    public static function applySummaryCycle(Builder $query, string $worksheet = 'worksheet'): Builder
    {
        $anchors = DB::table('dbo.SnapshotPeriods')
            ->groupBy('SnapshotWorksheetId', 'SrIssueDate')
            ->select(['SnapshotWorksheetId', 'SrIssueDate'])
            ->selectRaw('MAX(TimeChartYear) AS CycleYear, MAX(TimeChartMonth) AS CycleMonth, MAX(TimeChartWeek) AS CycleWeek')
            ->havingRaw('COUNT_BIG(*) = 1');

        return $query->joinSub($anchors, 'summary_anchor', function ($join) use ($worksheet): void {
            $join->on('summary_anchor.SnapshotWorksheetId', '=', $worksheet.'.Id')
                ->on('summary_anchor.SrIssueDate', '=', 's.SnapshotDate');
        })
            ->where('summary_anchor.CycleYear', '>=', 1)
            ->whereBetween('summary_anchor.CycleMonth', [1, 12])
            ->whereBetween('summary_anchor.CycleWeek', [1, 6])
            ->whereBetween('period.TimeChartMonth', [1, 12])->where('period.TimeChartYear', '>=', 1)
            ->whereRaw('((period.TimeChartYear - summary_anchor.CycleYear) * 12 + period.TimeChartMonth - summary_anchor.CycleMonth) BETWEEN 0 AND ?', [
                MonthlySummaryRows::MAX_CYCLE_MONTHS - 1,
            ]);
    }

    /**
     * Builds the shared data contract consumed by all six Monthly Report worksheets.
     *
     * @return array<string, mixed>
     */
    public function aggregate(User $actor, array $input): array
    {
        $filter = MonthlyReportFilter::fromArray($input);
        $filter->authorize($actor);

        return $this->aggregateValidated($filter, includeExportMetadata: true);
    }

    // Read-only dashboard entry point. Never accept export-specific filters or snapshot pins.
    public function aggregateDashboard(User $actor, array $carmakerIds, ?int $model, string $month): array
    {
        Gate::forUser($actor)->authorize(Permission::ViewDashboard->value);
        $allowed = CarMaker::query()->availableForReporting()
            ->whereIntegerInRaw('Id', $carmakerIds)->pluck('Id')->map(static fn ($id): int => (int) $id)->all();

        return $this->aggregateValidated(MonthlyReportFilter::fromArray([
            'customer_ids' => $allowed, 'model_ids' => $model === null ? [] : [$model],
            'start_period' => $month, 'end_period' => $month,
        ]));
    }

    private function aggregateValidated(MonthlyReportFilter $filter, bool $includeExportMetadata = false): array
    {
        [$firstDate, $lastDate] = $this->snapshotDateBounds($filter->values);
        $firstMonth = (int) str_replace('-', '', $filter->values['start_period']);
        $lastMonth = (int) str_replace('-', '', $filter->values['end_period']);
        $families = $filter->values['families'] ?? [];
        $cvIds = $filter->values['cv_ids'] ?? [];

        $snapshots = $snapshotMonths = $products = $details = $detailIndexes = [];
        $unassignedDetails = $unassignedPeriods = $cvValidation = [];
        $detailStrings = [];
        $productImportOrder = [];
        // Dashboard retains historical period metadata,
        // but fetch order detail/CV mappings for the two endpoint snapshots.
        $dashboardScope = ! $includeExportMetadata
            ? $this->dashboardDetailScope($filter->values, $firstMonth, $lastMonth, $firstDate, $lastDate)
            : null;
        $verifiedDuplicates = $dashboardScope === null
            ? []
            : $this->dashboardVerifiedDuplicates($dashboardScope['worksheets']);
        $source = $this->sourceRows($filter->values, $firstMonth, $lastMonth, $firstDate, $lastDate, $includeExportMetadata, $dashboardScope);
        if ($includeExportMetadata) {
            $source->addSelect('product.SourceRowNumber');
        }

        foreach ($source->cursor() as $row) {
            // Identical marked copies have the same periods as their canonical
            // row. Exclude before any detail, product or quantity aggregation.
            if (isset($verifiedDuplicates[(int) $row->ProductId])) {
                continue;
            }
            $carmakerId = (int) $row->CarMakerId;
            $modelId = (int) $row->CarModelId;
            $versionId = (int) $row->SnapshotVersionId;
            $snapshotKey = $this->snapshotKey($carmakerId, $modelId, $versionId);
            $scopeKey = $this->scopeKey($carmakerId, $modelId);
            $snapshots[$snapshotKey] ??= [
                'customer_id' => $carmakerId,
                'customer_name' => $row->CarMakerName,
                'model_type_id' => $modelId,
                'model_type' => $row->CarModelName,
                'snapshot_version_id' => $versionId,
                'snapshot_date' => $this->dateString($row->SnapshotDate),
                'actual_until_date' => $this->dateString($row->ActualUntilDate),
                'periods' => [],
            ];

            $year = $row->TimeChartYear === null ? null : (int) $row->TimeChartYear;
            $month = $row->TimeChartMonth === null ? null : (int) $row->TimeChartMonth;
            if ($year === null || $month === null || $year < 1 || $month < 1 || $month > 12) {
                if ($row->SnapshotPeriodId !== null) {
                    $unassignedPeriods[$scopeKey][$snapshotKey][(int) $row->SnapshotPeriodId] = true;
                }

                if ($row->OrderDetailId !== null) {
                    $unassignedPeriods[$scopeKey][$snapshotKey]['details'] = ($unassignedPeriods[$scopeKey][$snapshotKey]['details'] ?? 0) + 1;
                    $cvCount = $row->CvMappingCount === null ? 0 : (int) $row->CvMappingCount;
                    $unassignedDetails[] = [
                        'customer_id' => $carmakerId,
                        'model_type_id' => $modelId,
                        'snapshot_version_id' => $versionId,
                        'snapshot_date' => $snapshots[$snapshotKey]['snapshot_date'],
                        'product_no' => $row->ProductNo,
                        'source_car_name' => $row->SourceCarName,
                        'family' => $row->Family,
                        'cv_id' => $cvCount === 1 ? (int) $row->CvId : null,
                        'cv' => $cvCount === 1 ? $row->CvCode : null,
                        'cv_status' => $cvCount === 0 ? 'NO_MAPPING' : ($cvCount > 1 ? 'AMBIGUOUS_MAPPING' : 'STRICT'),
                        'time_chart_year' => $row->TimeChartYear,
                        'time_chart_month' => $row->TimeChartMonth,
                        'time_chart_week' => $row->TimeChartWeek,
                        'sr_issue_date' => $this->dateString($row->SrIssueDate),
                        'etd' => $this->dateString($row->EtdPort),
                        'qty' => $row->OriginalQty === null ? null : (string) $row->OriginalQty,
                        'cum' => $row->OriginalCum === null ? null : (string) $row->OriginalCum,
                        'validation_status' => 'TIME_CHART_MONTH_UNASSIGNED',
                    ];
                }

                continue;
            }

            $monthKey = $this->monthKey($carmakerId, $modelId, $year, $month);
            $snapshotMonths[$monthKey][$snapshotKey] ??= [
                'periods' => [],
                'period_ids' => [],
                'invalid' => false,
                'duplicate' => false,
            ];
            $periodId = (int) $row->SnapshotPeriodId;
            if (! isset($snapshotMonths[$monthKey][$snapshotKey]['period_ids'][$periodId])) {
                $periodKey = $this->coveragePeriodKey(
                    $row->TimeChartWeek === null ? null : (int) $row->TimeChartWeek,
                    $this->dateString($row->SrIssueDate),
                    $this->dateString($row->EtdPort),
                );
                if (isset($snapshotMonths[$monthKey][$snapshotKey]['periods'][$periodKey])
                    && $snapshotMonths[$monthKey][$snapshotKey]['periods'][$periodKey] !== $periodId) {
                    $snapshotMonths[$monthKey][$snapshotKey]['duplicate'] = true;
                }
                $snapshotMonths[$monthKey][$snapshotKey]['periods'][$periodKey] = $periodId;
                $snapshotMonths[$monthKey][$snapshotKey]['period_ids'][$periodId] = true;
                $snapshotMonths[$monthKey][$snapshotKey]['invalid'] = $snapshotMonths[$monthKey][$snapshotKey]['invalid']
                    || $row->TimeChartWeek === null
                    || (int) $row->TimeChartWeek < 1
                    || $row->SrIssueDate === null;
                $snapshots[$snapshotKey]['periods'][$monthKey] = true;
            }

            if ($row->OrderDetailId === null) {
                continue;
            }

            $cvCount = $row->CvMappingCount === null ? 0 : (int) $row->CvMappingCount;
            $cvStatus = match (true) {
                $cvCount === 0 => 'NO_MAPPING',
                $cvCount > 1 => 'AMBIGUOUS_MAPPING',
                default => 'STRICT',
            };
            if ($cvStatus !== 'STRICT') {
                $cvValidation[$monthKey][$cvStatus] = ($cvValidation[$monthKey][$cvStatus] ?? 0) + 1;
            }

            if ($families !== [] && ! in_array($row->Family, $families, true)) {
                continue;
            }
            if ($cvIds !== [] && ($cvStatus !== 'STRICT' || ! in_array((int) $row->CvId, $cvIds, true))) {
                continue;
            }

            $productNo = (string) $row->ProductNo;
            if ($includeExportMetadata) {
                $productImportOrder[$monthKey] ??= [];
                MonthlyProductOrder::record(
                    $productImportOrder[$monthKey],
                    'p:'.$productNo,
                    $snapshots[$snapshotKey]['snapshot_date'],
                    $versionId,
                    $row->SourceRowNumber === null ? null : (int) $row->SourceRowNumber,
                    (int) $row->ProductId,
                );
            }
            $productKey = json_encode([$modelId, $productNo], JSON_THROW_ON_ERROR);
            $periodKey = $this->matchingPeriodKey(
                $this->dateString($row->SrIssueDate),
                $this->dateString($row->EtdPort),
            );
            $detailIndex = count($details);
            // Packed, positional contract; indexes must match MonthlyExcelReportGenerator.
            $details[] = [
                $carmakerId, // 0: customer_id
                $this->sharedDetailString($row->CarMakerName, $detailStrings), // 1: customer_name
                $modelId, // 2: model_type_id
                $this->sharedDetailString($row->CarModelName, $detailStrings), // 3: model_type
                $versionId, // 4: snapshot_version_id
                $this->sharedDetailString($snapshots[$snapshotKey]['snapshot_date'], $detailStrings), // 5: snapshot_date
                $year, // 6: year
                $month, // 7: month
                $row->TimeChartWeek === null ? null : (int) $row->TimeChartWeek, // 8: week
                $this->sharedDetailString($productNo, $detailStrings), // 9: product_no
                $this->sharedDetailString($row->Family, $detailStrings), // 10: family
                $cvStatus === 'STRICT' ? (int) $row->CvId : null, // 11: cv_id
                $this->sharedDetailString($cvStatus === 'STRICT' ? $row->CvCode : null, $detailStrings), // 12: cv
                $cvStatus, // 13: cv_status
                $this->sharedDetailString($this->dateString($row->SrIssueDate), $detailStrings), // 14: sr_issue_date
                $this->sharedDetailString($this->dateString($row->EtdPort), $detailStrings), // 15: etd
                $row->OriginalQty === null ? null : (string) $row->OriginalQty, // 16: qty
                $row->OriginalCum === null ? null : (string) $row->OriginalCum, // 17: cum
                null, // 18: variance_qty
                'NO_COMPARATOR', // 19: comparison_status
                $this->sharedDetailString($row->SourceCarName, $detailStrings), // 20: source_car_name
                ...($includeExportMetadata ? [(int) $row->ProductId] : []), // 21: physical product identity (export only)
            ];

            $productGroup = &$products[$snapshotKey][$monthKey][$productKey];
            $productGroup ??= [
                'product_no' => $productNo,
                'family' => $row->Family,
                'cv_id' => $cvStatus === 'STRICT' ? (int) $row->CvId : null,
                'cv' => $cvStatus === 'STRICT' ? $row->CvCode : null,
                'product_ids' => [],
                'qty' => null,
                'qty_seen' => false,
                'qty_missing' => false,
                'weeks' => [],
            ];
            $productGroup['product_ids'][(int) $row->ProductId] = true;
            if ($productGroup['family'] !== $row->Family
                || $productGroup['cv_id'] !== ($cvStatus === 'STRICT' ? (int) $row->CvId : null)) {
                $productGroup['identity_conflict'] = true;
            }
            if ($row->OriginalQty === null) {
                $productGroup['qty_missing'] = true;
            } else {
                $quantity = (string) $row->OriginalQty;
                $productGroup['qty'] = $productGroup['qty_seen']
                    ? MonthlyDecimal::add($productGroup['qty'], $quantity)
                    : $quantity;
                $productGroup['qty_seen'] = true;
            }

            $weekKey = $row->TimeChartWeek === null ? 'null' : (string) (int) $row->TimeChartWeek;
            $productGroup['weeks'][$weekKey] ??= [
                'week' => $row->TimeChartWeek === null ? null : (int) $row->TimeChartWeek,
                'qty' => null,
                'qty_seen' => false,
                'qty_missing' => false,
            ];
            if ($row->OriginalQty === null) {
                $productGroup['weeks'][$weekKey]['qty_missing'] = true;
            } else {
                $quantity = (string) $row->OriginalQty;
                $productGroup['weeks'][$weekKey]['qty'] = $productGroup['weeks'][$weekKey]['qty_seen']
                    ? MonthlyDecimal::add($productGroup['weeks'][$weekKey]['qty'], $quantity)
                    : $quantity;
                $productGroup['weeks'][$weekKey]['qty_seen'] = true;
            }
            unset($productGroup);

            $detailIndexes[$snapshotKey][$monthKey][$productKey][$periodKey][] = $detailIndex;
        }

        $coverage = $this->coverage($snapshotMonths, $snapshots, $unassignedPeriods);
        $variance = $this->varianceRows($coverage, $products, $detailIndexes, $details, $snapshots, $cvValidation, dashboardOnly: ! $includeExportMetadata);
        $snapshots = $this->snapshotContract($snapshots, $coverage);
        $periodComparisonStatuses = $includeExportMetadata ? [] : $this->detailStatusCounts($details);
        // Aggregation-only structures need not survive into workbook generation.
        unset($snapshotMonths, $products, $detailIndexes, $detailStrings);
        gc_collect_cycles();
        gc_mem_caches();

        return [
            'filters' => $filter->values,
            'snapshots' => array_values($snapshots),
            'monthly_summary' => $variance['summary'],
            'monthly_order_details' => $details,
            ...($dashboardScope !== null ? ['dashboard_period_dates' => $dashboardScope['dates']] : []),
            'monthly_variance_analysis' => $variance['products'],
            ...(! $includeExportMetadata ? [
                'top_order_changes' => $variance['top'],
                'monthly_breakdown' => $variance['breakdown'],
            ] : []),
            ...($includeExportMetadata ? ['product_import_order' => $productImportOrder] : []),
            'data_validation' => [
                ...(! $includeExportMetadata ? [
                    'coverage' => $coverage,
                    'unassigned_metadata' => $this->unassignedContract($unassignedPeriods, $snapshots),
                ] : []),
                'unassigned_order_details' => $unassignedDetails,
                ...(! $includeExportMetadata ? [
                    'strict_cv' => $cvValidation,
                    'products_without_comparator' => $variance['without_comparator'],
                    'period_comparison_statuses' => $periodComparisonStatuses,
                ] : []),
            ],
        ];
    }

    private function sourcePeriods(array $filters, int $firstMonth, int $lastMonth, string $firstDate, string $lastDate, bool $monthlyExport = false, bool $includeDetails = false, ?array $dashboardScope = null): Builder
    {
        $snapshotVersionIds = $filters['snapshot_version_ids'] ?? [];
        $query = DB::table('dbo.SnapshotPeriods as period')
            ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.Id', '=', 'period.SnapshotWorksheetId')
            ->join('dbo.SnapshotVersions as version', 'version.Id', '=', 'worksheet.SnapshotVersionId')
            ->join('dbo.Snapshots as snapshot', 'snapshot.Id', '=', 'version.SnapshotId')
            ->join('dbo.ImportBatches as batch', 'batch.Id', '=', 'version.ImportBatchId')
            ->join('dbo.CarMakers as carmaker', 'carmaker.Id', '=', 'version.CarMakerId')
            ->join('dbo.CarModels as model', 'model.Id', '=', 'worksheet.CarModelId');

        if ($includeDetails) {
            $query->leftJoin('dbo.SnapshotOrderDetails as detail', function ($join) use ($dashboardScope): void {
                $join->on('detail.SnapshotPeriodId', '=', 'period.Id')
                    ->on('detail.SnapshotWorksheetId', '=', 'worksheet.Id');
                if ($dashboardScope !== null) {
                    // Keep LEFT JOIN historical metadata for coverage and Actual vs Forecast.
                    $join->whereIntegerInRaw('worksheet.Id', $dashboardScope['worksheets']);
                }
            })->leftJoin('dbo.SnapshotProducts as product', function ($join): void {
                $join->on('product.Id', '=', 'detail.SnapshotProductId')
                    ->on('product.SnapshotWorksheetId', '=', 'worksheet.Id');
            });
        }

        $query->where('version.IsDeleted', false)
            ->where('batch.IsDeleted', false)
            ->where('batch.Status', 'COMPLETED');

        if ($monthlyExport) {
            self::applyReportCycle($query, 'snapshot', includeUnassigned: true);
            $query->whereRaw('(report_anchor.CycleYear * 100 + report_anchor.CycleMonth) BETWEEN ? AND ?', [$firstMonth, $lastMonth]);
        } else {
            // Preserve the historic dashboard scope, which is not a report cycle.
            $query->where(function (Builder $query) use ($firstMonth, $lastMonth, $firstDate, $lastDate): void {
                $query->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [$firstMonth, $lastMonth])
                    ->orWhere(function (Builder $query) use ($firstDate, $lastDate): void {
                        $query->where(function (Builder $query): void {
                            $query->whereNull('period.TimeChartYear')->orWhereNull('period.TimeChartMonth');
                        })->whereBetween('snapshot.SnapshotDate', [$firstDate, $lastDate]);
                    });
            });
        }

        if ($snapshotVersionIds !== []) {
            $query->whereIn('version.Id', $snapshotVersionIds);
        } elseif ($filters['customer_ids'] !== []) {
            $query->whereIn('version.CarMakerId', $filters['customer_ids'])
                ->where('version.IsActive', true);
        } else {
            $query->whereRaw('1 = 0');
        }

        if ($filters['model_ids'] !== []) {
            $query->whereIn('worksheet.CarModelId', $filters['model_ids']);
        }

        return $query;
    }

    /**
     * Read the small period catalogue for all active snapshots. Pick endpoints
     * with the same date/version rule as coverage(); also preserve historical
     * chart dates which had at least one order row.
     */
    private function dashboardDetailScope(array $filters, int $firstMonth, int $lastMonth, string $firstDate, string $lastDate): array
    {
        $periods = $this->sourcePeriods($filters, $firstMonth, $lastMonth, $firstDate, $lastDate)
            ->whereRaw('(period.TimeChartYear * 100 + period.TimeChartMonth) BETWEEN ? AND ?', [$firstMonth, $lastMonth])
            ->where('period.TimeChartYear', '>=', 1)
            ->whereBetween('period.TimeChartMonth', [1, 12])
            ->select([
                'version.CarMakerId', 'worksheet.CarModelId', 'worksheet.Id as WorksheetId',
                'version.Id as SnapshotVersionId', 'snapshot.SnapshotDate',
                'period.TimeChartYear', 'period.TimeChartMonth', 'period.TimeChartWeek', 'period.SrIssueDate',
            ])->selectRaw('CASE WHEN EXISTS (
                SELECT 1 FROM dbo.SnapshotOrderDetails AS d
                WHERE d.SnapshotPeriodId = period.Id AND d.SnapshotWorksheetId = worksheet.Id
            ) THEN 1 ELSE 0 END AS HasOrderDetail');

        $timeline = $worksheetIds = $dates = [];
        foreach ($periods->cursor() as $row) {
            $carmaker = (int) $row->CarMakerId;
            $model = (int) $row->CarModelId;
            $version = (int) $row->SnapshotVersionId;
            $key = $this->snapshotKey($carmaker, $model, $version);
            $month = $this->monthKey($carmaker, $model, (int) $row->TimeChartYear, (int) $row->TimeChartMonth);
            $timeline[$month][$key] = [
                'snapshot_version_id' => $version,
                'snapshot_date' => $this->dateString($row->SnapshotDate),
            ];
            $worksheetIds[$key][(int) $row->WorksheetId] = true;
            if ((int) $row->HasOrderDetail === 1 && $row->TimeChartWeek !== null && $row->SrIssueDate !== null) {
                $dates[(int) $row->TimeChartWeek][$this->dateString($row->SrIssueDate)] = true;
            }
        }

        $selectedWorksheets = $selectedVersions = [];
        foreach ($timeline as $snapshots) {
            foreach (MonthlyReportComparison::latestPair($snapshots) as $key) {
                if ($key === null) {
                    continue;
                }
                $selectedWorksheets += $worksheetIds[$key];
                $selectedVersions[$snapshots[$key]['snapshot_version_id']] = true;
            }
        }

        return [
            'worksheets' => array_keys($selectedWorksheets),
            'versions' => array_keys($selectedVersions),
            'dates' => $dates,
        ];
    }

    /**
     * Only suppress explicitly linked copies whose complete identity and
     * detail sets agree with the original. SQL EXCEPT compares NULLs safely;
     * a missing row or a different Qty/Cum must keep the copy for review.
     * Scope the extra query to the compact dashboard endpoint worksheets.
     *
     * @return array<int, true>
     */
    private function dashboardVerifiedDuplicates(array $worksheetIds): array
    {
        if ($worksheetIds === []) {
            return [];
        }

        // Materialize only explicitly linked, identity-matching candidate pairs.
        // Keeping this independent from order detail prevents the optimizer from
        // planning the two EXCEPTs against the whole worksheet's product join.
        $pairs = DB::table('dbo.SnapshotProducts as duplicate')
            ->join('dbo.SnapshotProducts as canonical', function ($join): void {
                $join->on('canonical.Id', '=', 'duplicate.DuplicateOfProductId')
                    ->on('canonical.SnapshotWorksheetId', '=', 'duplicate.SnapshotWorksheetId');
            })
            ->whereIntegerInRaw('duplicate.SnapshotWorksheetId', $worksheetIds)
            ->whereNotNull('duplicate.DuplicateOfProductId')
            ->whereNull('canonical.DuplicateOfProductId')
            ->whereRaw(<<<'SQL'
                NOT EXISTS (
                    SELECT CONVERT(varbinary(8000), duplicate.ProductNo),
                        CONVERT(varbinary(8000), duplicate.Family),
                        CONVERT(varbinary(8000), duplicate.JigType),
                        CONVERT(varbinary(8000), duplicate.SourceCarName),
                        CONVERT(varbinary(8000), duplicate.LineNumber),
                        duplicate.OpeningBalance,
                        CONVERT(varbinary(8000), duplicate.OpeningBalanceSource)
                    EXCEPT
                    SELECT CONVERT(varbinary(8000), canonical.ProductNo),
                        CONVERT(varbinary(8000), canonical.Family),
                        CONVERT(varbinary(8000), canonical.JigType),
                        CONVERT(varbinary(8000), canonical.SourceCarName),
                        CONVERT(varbinary(8000), canonical.LineNumber),
                        canonical.OpeningBalance,
                        CONVERT(varbinary(8000), canonical.OpeningBalanceSource)
                )
                SQL)
            ->get(['duplicate.Id as DuplicateId', 'canonical.Id as CanonicalId']);

        $verified = [];
        // Each branch has two fixed, bound product IDs. The existing unique
        // (SnapshotProductId, SnapshotPeriodId) index can be used directly.
        // Preserve the exact SQL set equality (both directions, including NULL)
        // rather than substituting checksums or PHP string/decimal comparisons.
        $branch = <<<'SQL'
            SELECT CAST(? AS int) AS Id
            WHERE NOT EXISTS (
                SELECT SnapshotPeriodId, OriginalQty, OriginalCum, CalculatedCum, CumValidationStatus
                FROM dbo.SnapshotOrderDetails WHERE SnapshotProductId = ?
                EXCEPT
                SELECT SnapshotPeriodId, OriginalQty, OriginalCum, CalculatedCum, CumValidationStatus
                FROM dbo.SnapshotOrderDetails WHERE SnapshotProductId = ?
            )
            AND NOT EXISTS (
                SELECT SnapshotPeriodId, OriginalQty, OriginalCum, CalculatedCum, CumValidationStatus
                FROM dbo.SnapshotOrderDetails WHERE SnapshotProductId = ?
                EXCEPT
                SELECT SnapshotPeriodId, OriginalQty, OriginalCum, CalculatedCum, CumValidationStatus
                FROM dbo.SnapshotOrderDetails WHERE SnapshotProductId = ?
            )
            SQL;

        // Bound both statement complexity and SQL Server parameter count
        // (20 branches, 100 parameters per batch). No detail rows leave SQL.
        foreach ($pairs->chunk(20) as $batch) {
            $bindings = [];
            foreach ($batch as $pair) {
                $duplicateId = (int) $pair->DuplicateId;
                $canonicalId = (int) $pair->CanonicalId;
                array_push($bindings, $duplicateId, $duplicateId, $canonicalId, $canonicalId, $duplicateId);
            }
            $sql = implode("\nUNION ALL\n", array_fill(0, $batch->count(), $branch));
            foreach (DB::select($sql, $bindings) as $row) {
                $verified[(int) $row->Id] = true;
            }
        }

        return $verified;
    }

    private function sourceRows(array $filters, int $firstMonth, int $lastMonth, string $firstDate, string $lastDate, bool $monthlyExport = false, ?array $dashboardScope = null): Builder
    {
        $snapshotVersionIds = $filters['snapshot_version_ids'] ?? [];
        $strictMappings = $dashboardScope === null
            ? self::strictMappings($filters['customer_ids'], $snapshotVersionIds)
            : self::strictMappings([], $dashboardScope['versions']);
        $query = $this->sourcePeriods($filters, $firstMonth, $lastMonth, $firstDate, $lastDate, $monthlyExport, true, $dashboardScope);

        return $query->leftJoinSub($strictMappings, 'strict_cv', function ($join): void {
            $join->on('strict_cv.SnapshotVersionId', '=', 'version.Id')
                ->on('strict_cv.ProductNo', '=', 'product.ProductNo');
        })->select([
            'carmaker.Id as CarMakerId',
            'carmaker.CarMakerName',
            'model.Id as CarModelId',
            'model.CarModelName',
            'version.Id as SnapshotVersionId',
            'version.ActualUntilDate',
            'snapshot.SnapshotDate',
            'period.Id as SnapshotPeriodId',
            'period.TimeChartYear',
            'period.TimeChartMonth',
            'period.TimeChartWeek',
            'period.SrIssueDate',
            'period.EtdPort',
            'detail.Id as OrderDetailId',
            'detail.OriginalQty',
            'detail.OriginalCum',
            'product.Id as ProductId',
            'product.ProductNo',
            'product.SourceCarName',
            'product.Family',
            'strict_cv.CvMappingCount',
            'strict_cv.CvId',
            'strict_cv.CvCode',
        ])->orderBy('carmaker.Id')->orderBy('model.Id')->orderBy('snapshot.SnapshotDate')
            ->orderBy('version.Id')->orderBy('period.TimeChartYear')->orderBy('period.TimeChartMonth')
            ->orderBy('period.TimeChartWeek')->orderBy('period.SourceColumnNumber')
            ->orderBy('product.ProductNo')->orderBy('detail.Id');
    }

    public static function strictMappings(
        array $carmakerIds = [],
        array $snapshotVersionIds = [],
    ): Builder {
        $query = DB::table('dbo.SnapshotVersions as bound')
            ->join('dbo.ImportBatches as batch', 'batch.Id', '=', 'bound.ImportBatchId')
            ->join('dbo.CvVersions as bound_cv', 'bound_cv.Id', '=', 'bound.CvVersionId')
            ->join('dbo.CvVersions as opened', function ($join): void {
                $join->on('opened.VersionNumber', '<=', 'bound_cv.VersionNumber');
            })
            ->join('dbo.CvMappings as mapping', 'mapping.FromVersionId', '=', 'opened.Id')
            ->leftJoin('dbo.CvVersions as closed', 'closed.Id', '=', 'mapping.ToVersionId')
            ->join('dbo.MasterCvs as master', 'master.Id', '=', 'mapping.CvId')
            ->where('bound.IsDeleted', false)
            ->where('batch.IsDeleted', false)
            ->where('batch.Status', 'COMPLETED')
            ->where(function (Builder $query): void {
                $query->whereNull('closed.Id')->orWhereColumn('closed.VersionNumber', '>', 'bound_cv.VersionNumber');
            })
            ->groupBy('bound.Id', 'mapping.ProductNo')
            ->select(['bound.Id as SnapshotVersionId', 'mapping.ProductNo'])
            ->selectRaw('COUNT(DISTINCT mapping.CvId) AS CvMappingCount')
            ->selectRaw('MIN(mapping.CvId) AS CvId')
            ->selectRaw('MIN(master.CvCode) AS CvCode');

        if ($snapshotVersionIds !== []) {
            $query->whereIn('bound.Id', $snapshotVersionIds);
        } elseif ($carmakerIds !== []) {
            $query->whereIn('bound.CarMakerId', $carmakerIds)->where('bound.IsActive', true);
        } else {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function coverage(array $snapshotMonths, array $snapshots, array $unassignedPeriods): array
    {
        $coverage = [];
        foreach ($snapshotMonths as $monthKey => $versionSets) {
            $union = [];
            $invalid = false;
            foreach ($versionSets as $set) {
                $union += $set['periods'];
                $invalid = $invalid || $set['invalid'] || $set['duplicate'];
            }

            $first = reset($versionSets);
            $snapshot = $first === false ? null : $snapshots[array_key_first($versionSets)];
            $scopeKey = $snapshot === null ? null : $this->scopeKey($snapshot['customer_id'], $snapshot['model_type_id']);
            $unknownPeriods = $scopeKey !== null && isset($unassignedPeriods[$scopeKey]);
            $verified = count($versionSets) >= 2 && ! $invalid && ! $unknownPeriods && $union !== [];
            $completeVersions = [];
            if ($verified) {
                foreach ($versionSets as $snapshotKey => $set) {
                    if (count($set['periods']) === count($union)) {
                        $completeVersions[$snapshotKey] = true;
                    }
                }
                $verified = $completeVersions !== [];
            }
            $reasons = [];
            if (count($versionSets) < 2) {
                $reasons[] = 'INSUFFICIENT_SNAPSHOTS_TO_VERIFY';
            }
            if ($invalid) {
                $reasons[] = 'INVALID_OR_DUPLICATE_PERIOD_METADATA';
            }
            if ($unknownPeriods) {
                $reasons[] = 'UNASSIGNED_TIME_CHART_METADATA_EXISTS';
            }
            if ($completeVersions === [] && $reasons === []) {
                $reasons[] = 'NO_SNAPSHOT_MATCHES_EXPECTED_PERIOD_SET';
            }

            $snapshotStatuses = [];
            foreach ($versionSets as $snapshotKey => $set) {
                $status = ! $verified
                    ? 'UNVERIFIED'
                    : (isset($completeVersions[$snapshotKey]) ? 'VERIFIED_COMPLETE' : 'INCOMPLETE');
                $snapshotStatuses[$snapshotKey] = $status;
                $coverage[$monthKey]['snapshots'][$snapshotKey] = [
                    'snapshot_version_id' => $snapshots[$snapshotKey]['snapshot_version_id'],
                    'snapshot_date' => $snapshots[$snapshotKey]['snapshot_date'],
                    'period_count' => count($set['periods']),
                    'coverage_status' => $status,
                    'invalid_metadata' => $set['invalid'],
                    'duplicate_period_key' => $set['duplicate'],
                ];
            }

            // Both dashboard and export compare the newest two distinct dates.
            // Do not silently substitute an older complete version.
            [$baselineKey, $latestKey] = MonthlyReportComparison::latestPair(array_intersect_key($snapshots, $versionSets));
            if ($baselineKey !== null && ($snapshotStatuses[$baselineKey] !== 'VERIFIED_COMPLETE'
                || $snapshotStatuses[$latestKey] !== 'VERIFIED_COMPLETE')) {
                $reasons[] = 'LATEST_PAIR_INCOMPLETE';
            }
            $coverage[$monthKey] += [
                'customer_id' => $snapshot['customer_id'] ?? null,
                'customer_name' => $snapshot['customer_name'] ?? null,
                'model_type_id' => $snapshot['model_type_id'] ?? null,
                'model_type' => $snapshot['model_type'] ?? null,
                'year' => (int) substr($monthKey, -7, 4),
                'month' => (int) substr($monthKey, -2),
                'expected_period_count' => $verified ? count($union) : null,
                'coverage_status' => $verified ? 'VERIFIED' : 'UNVERIFIED',
                'coverage_reasons' => $reasons,
                'unassigned_metadata_present' => $unknownPeriods,
                'baseline_snapshot_key' => $baselineKey,
                'latest_snapshot_key' => $latestKey,
            ];
        }

        return $coverage;
    }

    /**
     * @return array{summary: list<array>, products: list<array>, top: array, breakdown: list<array>, without_comparator: list<array>}
     */
    private function varianceRows(
        array $coverage,
        array $products,
        array $detailIndexes,
        array &$details,
        array $snapshots,
        array $cvValidation,
        bool $dashboardOnly,
    ): array {
        $summaries = $varianceRows = $breakdown = $withoutComparator = [];
        $top = ['increases' => [], 'decreases' => []];
        $productsByMonth = [];
        foreach ($products as $snapshotKey => $months) {
            foreach ($months as $monthKey => $snapshotProducts) {
                $productsByMonth[$monthKey][$snapshotKey] = array_keys($snapshotProducts);
            }
        }

        foreach ($coverage as $monthKey => $monthCoverage) {
            $carmakerId = (int) $monthCoverage['customer_id'];
            $modelId = (int) $monthCoverage['model_type_id'];
            $snapshotRows = $monthCoverage['snapshots'] ?? [];
            $baselineKey = $monthCoverage['baseline_snapshot_key'];
            $latestKey = $monthCoverage['latest_snapshot_key'];
            $pairAvailable = $monthCoverage['coverage_status'] === 'VERIFIED'
                && $baselineKey !== null && $latestKey !== null && $baselineKey !== $latestKey
                && ($snapshotRows[$baselineKey]['coverage_status'] ?? null) === 'VERIFIED_COMPLETE'
                && ($snapshotRows[$latestKey]['coverage_status'] ?? null) === 'VERIFIED_COMPLETE';
            $baselineProducts = ($pairAvailable || $dashboardOnly) && $baselineKey !== null ? ($products[$baselineKey][$monthKey] ?? []) : [];
            $latestProducts = ($pairAvailable || $dashboardOnly) && $latestKey !== null ? ($products[$latestKey][$monthKey] ?? []) : [];
            $endpointProductKeys = array_fill_keys(array_merge(
                array_keys($baselineProducts),
                array_keys($latestProducts),
            ), true);
            $periodStatuses = $pairAvailable
                ? $this->productPeriodStatuses($baselineKey, $latestKey, $monthKey, $detailIndexes, $details)
                : [];
            if ($pairAvailable) {
                foreach ($periodStatuses as $productKey => $periodStatus) {
                    // Equal incomplete subsets must not masquerade as monthly totals.
                    if ($periodStatus === 'COMPARABLE' && (
                        count($detailIndexes[$baselineKey][$monthKey][$productKey] ?? []) !== $snapshotRows[$baselineKey]['period_count']
                        || count($detailIndexes[$latestKey][$monthKey][$productKey] ?? []) !== $snapshotRows[$latestKey]['period_count']
                    )) {
                        $periodStatuses[$productKey] = 'PERIOD_MISSING';
                    }
                }
            }
            $allProductKeys = [];
            foreach ($productsByMonth[$monthKey] ?? [] as $productKeys) {
                $allProductKeys += array_fill_keys($productKeys, true);
            }

            $historyProductCount = count($allProductKeys);

            // Dashboard population is the two endpoints, even when comparison
            // is unavailable. Older-only products must not inflate the donut.
            if ($dashboardOnly) {
                $allProductKeys = $endpointProductKeys;
            }

            $productChanges = [];
            $newProducts = 0;
            $missingProducts = 0;
            foreach (array_keys($allProductKeys) as $productKey) {
                $initial = $pairAvailable ? ($baselineProducts[$productKey] ?? null) : null;
                $latest = $pairAvailable ? ($latestProducts[$productKey] ?? null) : null;
                $status = match (true) {
                    ! $pairAvailable => 'NO_COMPARATOR',
                    $initial === null && $latest !== null => 'NEW_ORDER',
                    $initial !== null && $latest === null => 'MISSING_ORDER',
                    $initial === null || $latest === null => 'NO_ENDPOINT_DATA',
                    ($periodStatuses[$productKey] ?? null) !== 'COMPARABLE' => 'NOT_COMPARABLE',
                    $this->productQuantity($initial) === null || $this->productQuantity($latest) === null => 'NOT_COMPARABLE',
                    default => 'COMPARABLE',
                };
                $change = [
                    'customer_id' => $carmakerId,
                    'customer_name' => $monthCoverage['customer_name'],
                    'model_type_id' => $modelId,
                    'model_type' => $monthCoverage['model_type'],
                    'year' => $monthCoverage['year'],
                    'month' => $monthCoverage['month'],
                    'product_no' => ($latest ?? $initial ?? $this->productFromHistory($products, $monthKey, $productKey))['product_no'] ?? null,
                    'initial_family' => $initial['family'] ?? null,
                    'latest_family' => $latest['family'] ?? null,
                    'initial_cv_id' => $initial['cv_id'] ?? null,
                    'initial_cv' => $initial['cv'] ?? null,
                    'latest_cv_id' => $latest['cv_id'] ?? null,
                    'latest_cv' => $latest['cv'] ?? null,
                    'initial_qty' => $this->productQuantity($initial),
                    'latest_qty' => $this->productQuantity($latest),
                    'variance_qty' => null,
                    'percentage' => null,
                    'comparison_status' => $status,
                    'period_comparison_status' => $periodStatuses[$productKey] ?? null,
                    'duplicate_product' => count($initial['product_ids'] ?? []) > 1 || count($latest['product_ids'] ?? []) > 1,
                ];
                if ($status === 'COMPARABLE') {
                    $change['variance_qty'] = MonthlyDecimal::subtract($change['latest_qty'], $change['initial_qty']);
                    $change['percentage'] = MonthlyDecimal::percentage($change['variance_qty'], $change['initial_qty']);
                    $productChanges[$productKey] = $change;
                    if ($dashboardOnly) {
                        $sign = MonthlyDecimal::compare($change['variance_qty'], '0');
                        if ($sign > 0) {
                            $top['increases'][] = $change;
                        } elseif ($sign < 0) {
                            $top['decreases'][] = $change;
                        }
                    }
                } else {
                    $newProducts += (int) ($status === 'NEW_ORDER');
                    $missingProducts += (int) ($status === 'MISSING_ORDER');
                    if ($dashboardOnly) {
                        $withoutComparator[] = $change;
                    }
                }
                $varianceRows[] = $change;
            }

            if ($pairAvailable) {
                $this->attachDetailVariance($baselineKey, $latestKey, $monthKey, $detailIndexes, $details);
            }
            // The workbook uses summary, details and product variance only.
            if ($dashboardOnly) {
                if ($pairAvailable) {
                    $this->aggregateBreakdown($baselineKey, 'initial', $monthKey, $products, $snapshots, $breakdown);
                    $this->aggregateBreakdown($latestKey, 'latest', $monthKey, $products, $snapshots, $breakdown);
                }
                foreach (array_keys($productsByMonth[$monthKey] ?? []) as $snapshotKey) {
                    if ($pairAvailable && in_array($snapshotKey, [$baselineKey, $latestKey], true)) {
                        continue;
                    }
                    $this->aggregateBreakdown($snapshotKey, 'history', $monthKey, $products, $snapshots, $breakdown);
                }
            }

            $allComparable = $pairAvailable && $productChanges !== []
                && count($productChanges) === count($endpointProductKeys);
            $initialTotal = $allComparable ? $this->sumChanges($productChanges, 'initial_qty') : null;
            $latestTotal = $allComparable ? $this->sumChanges($productChanges, 'latest_qty') : null;
            $varianceTotal = $initialTotal !== null && $latestTotal !== null
                ? MonthlyDecimal::subtract($latestTotal, $initialTotal)
                : null;
            $summaries[] = [
                'customer_id' => $carmakerId,
                'customer_name' => $monthCoverage['customer_name'],
                'model_type_id' => $modelId,
                'model_type' => $monthCoverage['model_type'],
                'year' => $monthCoverage['year'],
                'month' => $monthCoverage['month'],
                'total_products' => ($pairAvailable || $dashboardOnly) ? count($endpointProductKeys) : count($allProductKeys),
                'products_in_history' => $historyProductCount,
                'initial_qty' => $initialTotal,
                'latest_qty' => $latestTotal,
                'increase_qty' => $varianceTotal === null ? null : $this->sumBySign($productChanges, 1),
                'decrease_qty' => $varianceTotal === null ? null : $this->sumBySign($productChanges, -1),
                'variance_qty' => $varianceTotal,
                'percentage' => $initialTotal === null || $varianceTotal === null
                    ? null
                    : MonthlyDecimal::percentage($varianceTotal, $initialTotal),
                'comparable_products' => count($productChanges),
                'new_products' => $newProducts,
                'missing_products' => $missingProducts,
                'coverage_status' => $monthCoverage['coverage_status'],
                'coverage_reasons' => $monthCoverage['coverage_reasons'],
                'baseline_snapshot_version_id' => $baselineKey === null ? null : (int) substr($baselineKey, strrpos($baselineKey, ':') + 1),
                'latest_snapshot_version_id' => $latestKey === null ? null : (int) substr($latestKey, strrpos($latestKey, ':') + 1),
                'comparison_available' => $pairAvailable,
                'percentage_denominator' => $initialTotal,
                'cv_validation' => $cvValidation[$monthKey] ?? [],
                'source_snapshots' => array_values($snapshotRows),
                // Dashboard needs both full endpoint totals; export keeps all historical totals.
                'snapshot_totals' => $this->snapshotTotals(
                    $dashboardOnly ? array_intersect_key($snapshotRows, array_fill_keys(
                        array_filter([$baselineKey, $latestKey], static fn ($key): bool => $key !== null), true,
                    )) : $snapshotRows,
                    $monthKey, $products, $detailIndexes,
                ),
            ];

            if ($dashboardOnly && ! $pairAvailable) {
                $withoutComparator[] = [
                    'customer_id' => $carmakerId,
                    'model_type_id' => $modelId,
                    'year' => $monthCoverage['year'],
                    'month' => $monthCoverage['month'],
                    'reason' => 'Tidak ada pasangan snapshot dengan cakupan bulan terverifikasi.',
                ];
            }
        }

        usort($top['increases'], static fn (array $left, array $right): int => MonthlyDecimal::compare($right['variance_qty'], $left['variance_qty']));
        usort($top['decreases'], static fn (array $left, array $right): int => MonthlyDecimal::compare($left['variance_qty'], $right['variance_qty']));

        return [
            'summary' => $summaries,
            'products' => $varianceRows,
            'top' => $top,
            'breakdown' => $this->finalizeBreakdown($breakdown),
            'without_comparator' => $withoutComparator,
        ];
    }

    private function attachDetailVariance(string $baselineKey, string $latestKey, string $monthKey, array $indexes, array &$details): void
    {
        $productKeys = array_unique(array_merge(
            array_keys($indexes[$baselineKey][$monthKey] ?? []),
            array_keys($indexes[$latestKey][$monthKey] ?? []),
        ));
        foreach ($productKeys as $productKey) {
            $periodKeys = array_unique(array_merge(
                array_keys($indexes[$baselineKey][$monthKey][$productKey] ?? []),
                array_keys($indexes[$latestKey][$monthKey][$productKey] ?? []),
            ));
            foreach ($periodKeys as $periodKey) {
                $baselineIndexes = $indexes[$baselineKey][$monthKey][$productKey][$periodKey] ?? [];
                $latestIndexes = $indexes[$latestKey][$monthKey][$productKey][$periodKey] ?? [];
                $status = match (true) {
                    count($latestIndexes) > 1 || count($baselineIndexes) > 1 => 'AMBIGUOUS_MATCH',
                    $baselineIndexes === [] => 'PERIOD_MISSING_IN_BASELINE',
                    $latestIndexes === [] => 'PERIOD_MISSING_IN_LATEST',
                    $details[$latestIndexes[0]][16] === null || $details[$baselineIndexes[0]][16] === null => 'QTY_MISSING',
                    default => 'COMPARABLE',
                };
                foreach ($latestIndexes as $detailIndex) {
                    $details[$detailIndex][19] = $status;
                    if ($status === 'COMPARABLE') {
                        $details[$detailIndex][18] = MonthlyDecimal::subtract(
                            $details[$detailIndex][16],
                            $details[$baselineIndexes[0]][16],
                        );
                    }
                }
                foreach ($baselineIndexes as $detailIndex) {
                    $details[$detailIndex][19] = $status === 'COMPARABLE' ? 'BASELINE' : $status;
                }
            }
        }
    }

    private function productPeriodStatuses(
        string $baselineKey,
        string $latestKey,
        string $monthKey,
        array $indexes,
        array $details,
    ): array {
        $statuses = [];
        $productKeys = array_unique(array_merge(
            array_keys($indexes[$baselineKey][$monthKey] ?? []),
            array_keys($indexes[$latestKey][$monthKey] ?? []),
        ));
        foreach ($productKeys as $productKey) {
            $periodKeys = array_unique(array_merge(
                array_keys($indexes[$baselineKey][$monthKey][$productKey] ?? []),
                array_keys($indexes[$latestKey][$monthKey][$productKey] ?? []),
            ));
            $status = 'COMPARABLE';
            foreach ($periodKeys as $periodKey) {
                $before = $indexes[$baselineKey][$monthKey][$productKey][$periodKey] ?? [];
                $after = $indexes[$latestKey][$monthKey][$productKey][$periodKey] ?? [];
                if (count($before) > 1 || count($after) > 1) {
                    $status = 'AMBIGUOUS_MATCH';

                    break;
                }
                if ($before === [] || $after === []) {
                    $status = 'PERIOD_MISSING';

                    break;
                }
                if ($details[$before[0]][16] === null || $details[$after[0]][16] === null) {
                    $status = 'QTY_MISSING';

                    break;
                }
            }
            $statuses[$productKey] = $status;
        }

        return $statuses;
    }

    private function aggregateBreakdown(
        string $snapshotKey,
        string $side,
        string $monthKey,
        array $products,
        array $snapshots,
        array &$breakdown,
    ): void {
        foreach ($products[$snapshotKey][$monthKey] ?? [] as $product) {
            foreach ($product['weeks'] as $week) {
                $groupKey = json_encode([
                    $snapshotKey,
                    $side,
                    $product['family'],
                    $product['cv_id'],
                    $week['week'],
                ], JSON_THROW_ON_ERROR);
                $group = &$breakdown[$groupKey];
                $group ??= [
                    'customer_id' => $snapshots[$snapshotKey]['customer_id'],
                    'customer_name' => $snapshots[$snapshotKey]['customer_name'],
                    'model_type_id' => $snapshots[$snapshotKey]['model_type_id'],
                    'model_type' => $snapshots[$snapshotKey]['model_type'],
                    'year' => (int) substr($monthKey, -7, 4),
                    'month' => (int) substr($monthKey, -2),
                    'snapshot_version_id' => (int) substr($snapshotKey, strrpos($snapshotKey, ':') + 1),
                    'snapshot_side' => $side,
                    'family' => $product['family'],
                    'cv_id' => $product['cv_id'],
                    'cv' => $product['cv'],
                    'week' => $week['week'],
                    'qty' => null,
                    'qty_seen' => false,
                    'qty_missing' => false,
                    'products' => [],
                ];
                $productKey = $product['product_no'];
                $group['products'][$productKey] = true;
                if ($week['qty_missing'] || ! $week['qty_seen'] || count($product['product_ids']) > 1) {
                    $group['qty_missing'] = true;
                } else {
                    $group['qty'] = $group['qty_seen']
                        ? MonthlyDecimal::add($group['qty'], $week['qty'])
                        : $week['qty'];
                    $group['qty_seen'] = true;
                }
                unset($group);
            }
        }
    }

    private function finalizeBreakdown(array $breakdown): array
    {
        foreach ($breakdown as &$group) {
            $group['product_count'] = count($group['products']);
            $group['qty_complete'] = ! $group['qty_missing'];
            if ($group['qty_missing'] || ! $group['qty_seen']) {
                $group['qty'] = null;
            }
            unset($group['qty_seen'], $group['qty_missing'], $group['products']);
        }
        unset($group);

        return array_values($breakdown);
    }

    private function snapshotContract(array $snapshots, array $coverage): array
    {
        foreach ($snapshots as $snapshotKey => &$snapshot) {
            $snapshot['coverage'] = [];
            foreach ($coverage as $monthKey => $month) {
                if (isset($month['snapshots'][$snapshotKey])) {
                    $snapshot['coverage'][] = [
                        'year' => $month['year'],
                        'month' => $month['month'],
                        ...$month['snapshots'][$snapshotKey],
                    ];
                }
            }
            unset($snapshot['periods']);
        }
        unset($snapshot);

        return $snapshots;
    }

    private function unassignedContract(array $unassignedPeriods, array $snapshots): array
    {
        $rows = [];
        foreach ($unassignedPeriods as $versions) {
            foreach ($versions as $snapshotKey => $periods) {
                $periodCount = count(array_filter(array_keys($periods), 'is_int'));
                $rows[] = [
                    'snapshot_version_id' => $snapshots[$snapshotKey]['snapshot_version_id'],
                    'customer_id' => $snapshots[$snapshotKey]['customer_id'],
                    'model_type_id' => $snapshots[$snapshotKey]['model_type_id'],
                    'snapshot_date' => $snapshots[$snapshotKey]['snapshot_date'],
                    'period_count' => $periodCount,
                    'order_detail_count' => (int) ($periods['details'] ?? 0),
                    'reason' => 'Metadata TimeChartYear/TimeChartMonth tidak tersedia; periode tidak dapat ditempatkan dengan aman.',
                ];
            }
        }

        return $rows;
    }

    /**
     * One monthly Qty total per snapshot, using the same filtered product groups
     * and coverage validation as the report. Incomplete totals remain unknown.
     */
    private function snapshotTotals(array $snapshotRows, string $monthKey, array $products, array $detailIndexes): array
    {
        $totals = [];
        foreach ($snapshotRows as $snapshotKey => $snapshot) {
            $group = $products[$snapshotKey][$monthKey] ?? [];
            $sum = '0';
            $validProducts = 0;
            $complete = $snapshot['coverage_status'] === 'VERIFIED_COMPLETE' && $group !== [];
            foreach ($group as $productKey => $product) {
                $qty = $this->productQuantity($product);
                $periods = $detailIndexes[$snapshotKey][$monthKey][$productKey] ?? [];
                if ($qty === null || count($periods) !== $snapshot['period_count']) {
                    $complete = false;
                    continue;
                }
                foreach ($periods as $indexes) {
                    if (count($indexes) !== 1) {
                        $complete = false;
                        continue 2;
                    }
                }
                $sum = MonthlyDecimal::add($sum, $qty);
                $validProducts++;
            }
            $totals[] = [
                'snapshot_version_id' => $snapshot['snapshot_version_id'],
                'snapshot_date' => $snapshot['snapshot_date'],
                'product_count' => count($group),
                'qty' => $complete ? $sum : null,
                'valid_product_count' => $validProducts,
                'valid_qty' => $validProducts === 0 ? null : $sum,
                'coverage_status' => $snapshot['coverage_status'],
            ];
        }
        usort($totals, static fn (array $a, array $b): int => [$a['snapshot_date'], $a['snapshot_version_id']]
            <=> [$b['snapshot_date'], $b['snapshot_version_id']]);

        return $totals;
    }

    private function productQuantity(?array $product): ?string
    {
        if ($product === null || ! $product['qty_seen'] || $product['qty_missing'] || count($product['product_ids']) > 1
            || ($product['identity_conflict'] ?? false)) {
            return null;
        }

        return $product['qty'];
    }

    private function productFromHistory(array $products, string $monthKey, string $productKey): ?array
    {
        foreach ($products as $months) {
            if (isset($months[$monthKey][$productKey])) {
                return $months[$monthKey][$productKey];
            }
        }

        return null;
    }

    private function sumChanges(array $changes, string $field): ?string
    {
        $sum = null;
        foreach ($changes as $change) {
            if ($change[$field] === null) {
                return null;
            }
            $sum = $sum === null ? $change[$field] : MonthlyDecimal::add($sum, $change[$field]);
        }

        return $sum;
    }

    private function sumBySign(array $changes, int $sign): ?string
    {
        $sum = null;
        foreach ($changes as $change) {
            if ($change['variance_qty'] === null) {
                return null;
            }
            $comparison = MonthlyDecimal::compare($change['variance_qty'], '0');
            if (($sign > 0 && $comparison > 0) || ($sign < 0 && $comparison < 0)) {
                $amount = $sign < 0 ? substr($change['variance_qty'], 1) : $change['variance_qty'];
                $sum = $sum === null ? $amount : MonthlyDecimal::add($sum, $amount);
            }
        }

        return $sum ?? '0.000';
    }

    private function snapshotDateBounds(array $filters): array
    {
        $first = $filters['start_period'].'-01';
        [$year, $month] = array_map(intval(...), explode('-', $filters['end_period']));
        $last = (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))
            ->modify('last day of this month')->format('Y-m-d');

        return [$first, $last];
    }

    private function snapshotKey(int $carmakerId, int $modelId, int $versionId): string
    {
        return "{$carmakerId}:{$modelId}:{$versionId}";
    }

    private function scopeKey(int $carmakerId, int $modelId): string
    {
        return "{$carmakerId}:{$modelId}";
    }

    private function monthKey(int $carmakerId, int $modelId, int $year, int $month): string
    {
        return sprintf('%d:%d:%04d-%02d', $carmakerId, $modelId, $year, $month);
    }

    private function coveragePeriodKey(?int $week, ?string $srIssueDate, ?string $etd): string
    {
        return json_encode([$week, $srIssueDate, $etd], JSON_THROW_ON_ERROR);
    }

    private function matchingPeriodKey(?string $srIssueDate, ?string $etd): string
    {
        return json_encode([$srIssueDate, $etd], JSON_THROW_ON_ERROR);
    }

    private function sharedDetailString(?string $value, array &$pool): ?string
    {
        if ($value === null) {
            return null;
        }

        return $pool[$value] ??= $value;
    }

    private function detailStatusCounts(array $details): array
    {
        $counts = [];
        foreach ($details as $detail) {
            $status = $detail[19];
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        return $counts;
    }

    private function dateString(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        return substr($value, 0, 10);
    }
}
