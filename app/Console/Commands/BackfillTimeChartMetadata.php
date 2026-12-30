<?php

namespace App\Console\Commands;

use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\Imports\OrderWorkbookReader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Exception as SpreadsheetException;
use RuntimeException;

#[Signature('nora:backfill-time-chart-metadata {--apply : Apply metadata updates to SnapshotPeriods}')]
#[Description('Backfill TIME CHART metadata from verified historical workbooks')]
final class BackfillTimeChartMetadata extends Command
{
    /** @var array<string, string> */
    private const array METADATA_COLUMNS = [
        'TimeChartMonth' => 'timeChartMonth',
        'TimeChartWeek' => 'timeChartWeek',
        'TimeChartYear' => 'timeChartYear',
    ];

    public function handle(OrderWorkbookReader $reader): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Mode apply: perubahan akan ditulis.' : 'Mode dry-run: database tidak akan diubah.');

        $totals = ['batches' => 0, 'updated' => 0, 'skipped' => 0];
        $this->candidateBatches()->chunkById(
            100,
            function (Collection $batches) use ($reader, $apply, &$totals): void {
                foreach ($batches as $batch) {
                    $totals['batches']++;
                    $result = $this->backfillBatch($batch, $reader, $apply);
                    $totals['updated'] += $result['updated'];
                    $totals['skipped'] += $result['skipped'];
                }
            },
            'batch.Id',
            'ImportBatchId',
        );

        $action = $apply ? 'periode diperbarui' : 'periode akan diperbarui';
        $this->info("Selesai: {$totals['batches']} batch diperiksa, {$totals['updated']} {$action}, {$totals['skipped']} dilewati.");
        if (! $apply) {
            $this->comment('Tidak ada perubahan database yang ditulis. Gunakan --apply untuk menerapkan hasil.');
        }

        return self::SUCCESS;
    }

    private function candidateBatches(): Builder
    {
        return DB::table('dbo.ImportBatches as batch')
            ->where('batch.Status', 'COMPLETED')
            ->where('batch.IsDeleted', false)
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('dbo.SnapshotVersions as version')
                    ->join('dbo.SnapshotWorksheets as worksheet', 'worksheet.SnapshotVersionId', '=', 'version.Id')
                    ->join('dbo.SnapshotPeriods as period', 'period.SnapshotWorksheetId', '=', 'worksheet.Id')
                    ->whereColumn('version.ImportBatchId', 'batch.Id')
                    ->where('version.IsDeleted', false)
                    ->where(function (Builder $query): void {
                        $query->whereNull('period.TimeChartMonth')
                            ->orWhereNull('period.TimeChartWeek')
                            ->orWhereNull('period.TimeChartYear');
                    });
            })
            ->select(['batch.Id as ImportBatchId', 'batch.FilePath', 'batch.FileHash'])
            ->orderBy('batch.Id');
    }

    /**
     * @return array{updated: int, skipped: int}
     */
    private function backfillBatch(object $batch, OrderWorkbookReader $reader, bool $apply): array
    {
        $batchId = (int) $batch->ImportBatchId;
        $relativePath = $batch->FilePath;
        if (! is_string($relativePath)
            || preg_match('~\Aorder-imports/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\.workbook\z~i', $relativePath) !== 1) {
            return $this->skipBatch($batchId, 'FilePath tidak valid.');
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($relativePath)) {
            return $this->skipBatch($batchId, 'File sumber tidak ditemukan.');
        }
        $absolutePath = $disk->path($relativePath);
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return $this->skipBatch($batchId, 'File sumber tidak dapat dibaca.');
        }

        $expectedHash = strtolower(trim((string) $batch->FileHash));
        if (preg_match('/\A[a-f0-9]{64}\z/', $expectedHash) !== 1) {
            return $this->skipBatch($batchId, 'FileHash pada ImportBatches tidak valid.');
        }
        $actualHash = hash_file('sha256', $absolutePath);
        if ($actualHash === false || ! hash_equals($expectedHash, strtolower($actualHash))) {
            return $this->skipBatch($batchId, 'FileHash tidak cocok dengan file sumber.');
        }

        $versions = DB::table('dbo.SnapshotVersions as version')
            ->join('dbo.Snapshots as snapshot', 'snapshot.Id', '=', 'version.SnapshotId')
            ->where('version.ImportBatchId', $batchId)
            ->where('version.IsDeleted', false)
            ->get(['version.Id as SnapshotVersionId', 'snapshot.SnapshotDate']);
        if ($versions->count() !== 1) {
            return $this->skipBatch($batchId, 'Snapshot version tidak ada atau pemetaan version ambigu.');
        }

        $snapshotVersionId = (int) $versions[0]->SnapshotVersionId;
        $snapshotDate = $this->dateString($versions[0]->SnapshotDate);
        if ($snapshotDate === null) {
            return $this->skipBatch($batchId, 'Tanggal snapshot tidak valid untuk membaca workbook sumber.');
        }

        try {
            $data = $reader->read($absolutePath, $snapshotDate);
        } catch (ValidationException|SpreadsheetException|InvalidArgumentException|RuntimeException $exception) {
            return $this->skipBatch($batchId, 'Workbook sumber tidak dapat dipetakan: '.$exception->getMessage());
        }

        $finalHash = hash_file('sha256', $absolutePath);
        if ($finalHash === false || ! hash_equals($expectedHash, strtolower($finalHash))) {
            return $this->skipBatch($batchId, 'File berubah saat dibaca; hash akhir tidak cocok.');
        }
        foreach ($data['issues'] as $issue) {
            if (($issue['Severity'] ?? null) === 'ERROR') {
                return $this->skipBatch($batchId, 'Workbook menghasilkan validasi ERROR saat dibaca ulang.');
            }
        }
        if ($data['sheets'] === []) {
            return $this->skipBatch($batchId, 'Workbook tidak menghasilkan worksheet order yang dapat dipetakan.');
        }

        $reconcile = fn (): array => $this->reconcileVersion(
            $batchId,
            $snapshotVersionId,
            $snapshotDate,
            $data,
            $apply,
        );

        return $apply ? DB::transaction($reconcile) : $reconcile();
    }

    /**
     * @param  array{sheets: array, issues: array}  $data
     * @return array{updated: int, skipped: int}
     */
    private function reconcileVersion(
        int $batchId,
        int $snapshotVersionId,
        string $snapshotDate,
        array $data,
        bool $apply,
    ): array {
        $result = ['updated' => 0, 'skipped' => 0];
        $versionQuery = DB::table('dbo.SnapshotVersions as version')
            ->join('dbo.Snapshots as snapshot', 'snapshot.Id', '=', 'version.SnapshotId')
            ->where('version.Id', $snapshotVersionId)
            ->where('version.ImportBatchId', $batchId)
            ->where('version.IsDeleted', false)
            ->select(['version.Id', 'snapshot.SnapshotDate']);
        if ($apply) {
            $versionQuery->lockForUpdate();
        }
        $version = $versionQuery->first();
        if ($version === null || $this->dateString($version->SnapshotDate) !== $snapshotDate) {
            return $this->skipBatch($batchId, 'Snapshot version berubah atau tidak cocok dengan file sumber.');
        }

        $sourceSheets = array_values($data['sheets']);
        $worksheetQuery = DB::table('dbo.SnapshotWorksheets')
            ->where('SnapshotVersionId', $snapshotVersionId)
            ->select(['Id', 'WorksheetName']);
        if ($apply) {
            $worksheetQuery->lockForUpdate();
        }
        $storedWorksheets = $worksheetQuery->get();
        if ($storedWorksheets->count() !== count($sourceSheets)) {
            return $this->skipBatch($batchId, 'Jumlah worksheet sumber dan snapshot tidak cocok.');
        }

        $worksheetMappings = [];
        $sourceNames = [];
        $storedIds = [];
        foreach ($sourceSheets as $sourceSheet) {
            $name = $sourceSheet['name'] ?? null;
            if (! is_string($name) || in_array($name, $sourceNames, true)) {
                return $this->skipBatch($batchId, 'Nama worksheet sumber duplikat atau tidak valid.');
            }
            $sourceNames[] = $name;

            $matches = $storedWorksheets->filter(
                static fn (object $worksheet): bool => $worksheet->WorksheetName === $name
            )->values();
            if ($matches->count() !== 1 || in_array((int) $matches[0]->Id, $storedIds, true)) {
                return $this->skipBatch($batchId, "Pemetaan worksheet ambigu: {$name}.");
            }

            $worksheetMappings[] = [$sourceSheet, $matches[0]];
            $storedIds[] = (int) $matches[0]->Id;
        }

        foreach ($worksheetMappings as [$sourceSheet, $worksheet]) {
            $worksheetId = (int) $worksheet->Id;
            $periodQuery = DB::table('dbo.SnapshotPeriods')
                ->where('SnapshotWorksheetId', $worksheetId)
                ->select([
                    'Id', 'SnapshotWorksheetId', 'SourceColumnNumber', 'SrIssueDate', 'EtdPort',
                    'TimeChartMonth', 'TimeChartWeek', 'TimeChartYear',
                ]);
            if ($apply) {
                $periodQuery->lockForUpdate();
            }
            $storedPeriods = $periodQuery->get();
            $sourcePeriods = $sourceSheet['periods'] ?? [];
            if ($storedPeriods->count() !== count($sourcePeriods)) {
                $this->reportSkip($batchId, 'Jumlah periode worksheet tidak cocok.', $sourceSheet['name']);
                $result['skipped']++;

                continue;
            }

            $periodsByColumn = [];
            $ambiguousColumn = false;
            foreach ($storedPeriods as $period) {
                $column = (int) $period->SourceColumnNumber;
                if (array_key_exists($column, $periodsByColumn)) {
                    $ambiguousColumn = true;

                    break;
                }
                $periodsByColumn[$column] = $period;
            }
            if ($ambiguousColumn) {
                $this->reportSkip($batchId, 'SourceColumnNumber duplikat pada snapshot.', $sourceSheet['name']);
                $result['skipped']++;

                continue;
            }

            $periodMappings = [];
            $mappingError = false;
            foreach ($sourcePeriods as $sourceColumn => $sourcePeriod) {
                $column = (int) $sourceColumn;
                $storedPeriod = $periodsByColumn[$column] ?? null;
                if ($storedPeriod === null
                    || $this->dateString($storedPeriod->SrIssueDate) !== ($sourcePeriod['date'] ?? null)
                    || $this->dateString($storedPeriod->EtdPort) !== ($sourcePeriod['etd'] ?? null)) {
                    $this->reportSkip(
                        $batchId,
                        'SourceColumnNumber, SrIssueDate, atau EtdPort tidak cocok.',
                        $sourceSheet['name'],
                        $column,
                    );
                    $mappingError = true;

                    break;
                }
                $periodMappings[] = [$column, $sourcePeriod, $storedPeriod];
            }
            if ($mappingError) {
                $result['skipped']++;

                continue;
            }

            foreach ($periodMappings as [$column, $sourcePeriod, $storedPeriod]) {
                $metadata = [];
                foreach (self::METADATA_COLUMNS as $field => $sourceKey) {
                    $metadata[$field] = $sourcePeriod[$sourceKey] ?? null;
                }
                if (! array_key_exists('timeChartMonth', $sourcePeriod)
                    && ! array_key_exists('timeChartWeek', $sourcePeriod)
                    && ! array_key_exists('timeChartYear', $sourcePeriod)) {
                    $this->reportSkip($batchId, 'Header TIME CHART MONTH tidak tersedia pada workbook sumber.', $sourceSheet['name'], $column);
                    $result['skipped']++;

                    continue;
                }
                if ($metadata['TimeChartYear'] === null) {
                    $this->reportSkip($batchId, 'Tahun TIME CHART tidak pasti.', $sourceSheet['name'], $column);
                    $result['skipped']++;

                    continue;
                }
                if (! is_int($metadata['TimeChartMonth']) || $metadata['TimeChartMonth'] < 1 || $metadata['TimeChartMonth'] > 12
                    || ! is_int($metadata['TimeChartWeek']) || $metadata['TimeChartWeek'] < 1 || $metadata['TimeChartWeek'] > 6
                    || ! is_int($metadata['TimeChartYear']) || $metadata['TimeChartYear'] < 1900 || $metadata['TimeChartYear'] > 9999) {
                    $this->reportSkip($batchId, 'Metadata TIME CHART tidak lengkap atau tidak valid.', $sourceSheet['name'], $column);
                    $result['skipped']++;

                    continue;
                }

                $conflicts = [];
                foreach ($metadata as $field => $value) {
                    $existing = $storedPeriod->{$field};
                    if ($existing !== null && (int) $existing !== $value) {
                        $conflicts[] = $field;
                    }
                }
                if ($conflicts !== []) {
                    $this->reportSkip(
                        $batchId,
                        'Konflik metadata: '.implode(', ', $conflicts).'.',
                        $sourceSheet['name'],
                        $column,
                    );
                    $result['skipped']++;

                    continue;
                }

                $updates = [];
                foreach ($metadata as $field => $value) {
                    if ($storedPeriod->{$field} === null) {
                        $updates[$field] = $value;
                    }
                }
                if ($updates === []) {
                    continue;
                }

                if ($apply) {
                    $updateQuery = DB::table('dbo.SnapshotPeriods')
                        ->where('Id', (int) $storedPeriod->Id)
                        ->where('SnapshotWorksheetId', $worksheetId);
                    foreach (array_keys($updates) as $field) {
                        $updateQuery->whereNull($field);
                    }
                    $attributes = app(AuditService::class)->updateAttributes(new AuditContext('Time chart metadata backfill'), $updates);
                    if ($updateQuery->update($attributes) !== 1) {
                        $this->reportSkip($batchId, 'Periode berubah sebelum metadata diterapkan.', $sourceSheet['name'], $column);
                        $result['skipped']++;

                        continue;
                    }
                }

                $result['updated']++;
            }
        }

        return $result;
    }

    /**
     * @return array{updated: int, skipped: int}
     */
    private function skipBatch(int $batchId, string $reason): array
    {
        $this->reportSkip($batchId, $reason);

        return ['updated' => 0, 'skipped' => 1];
    }

    private function reportSkip(int $batchId, string $reason, ?string $worksheet = null, ?int $sourceColumn = null): void
    {
        $location = $worksheet === null ? '' : " worksheet={$worksheet}";
        $location .= $sourceColumn === null ? '' : " source_column={$sourceColumn}";
        $this->warn("Skip ImportBatchId={$batchId}: {$reason}{$location}");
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
