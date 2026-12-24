<?php

namespace App\Support\Imports;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Models\CarMaker;
use App\Models\CvVersion;
use App\Models\ImportBatch;
use App\Models\Snapshot;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\CarModels\CarLaneIdentity;
use App\Support\CarModels\CarModelName;
use App\Support\CarModels\CarModelRegistration;
use App\Support\Queue\OperationConflict;
use App\Support\Variance\VarianceLock;
use App\Support\Variance\VarianceScheduling;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class OrderImport
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly OrderWorkbookReader $reader,
        private readonly CarModelRegistration $carModels,
    ) {}

    public function stage(User $actor, int $carmakerId, string $date, UploadedFile $file): ImportBatch
    {
        $id = (string) Str::uuid();

        CarMaker::query()->where('IsActive', true)->findOrFail($carmakerId);
        $this->expireDrafts($actor);
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if ($name === '' || strlen($name) > 255 || preg_match('/\p{Cc}/u', $name) !== 0) {
            throw ValidationException::withMessages(['file' => 'Nama file tidak valid.']);
        }

        try {
            $data = $this->reader->read($file->getPathname(), $date);
        } catch (ValidationException $exception) {
            $this->audit->record(ActivityEvent::OrderImportFailed, $actor);
            throw $exception;
        }

        $prefix = $this->prefix($id);
        $disk = Storage::disk('local');
        $path = $prefix.'.workbook';
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false || $disk->putFileAs('order-imports', $file, $id.'.workbook') === false) {
            throw new RuntimeException('File sumber tidak dapat disimpan.');
        }

        try {
            // Pure workbook computations do not need the CarMaker row lock.
            $normalizedHash = $this->normalizedHash($data['sheets']);
            $counts = $this->counts($data);
            $errors = 0;
            foreach ($data['issues'] as $issue) {
                if ($issue['Severity'] === 'ERROR') {
                    $errors++;
                }
            }
            $warnings = count($data['issues']) - $errors;

            return DB::transaction(function () use (
                $actor, $carmakerId, $date, $data, $disk, $file, $hash, $id, $name, $path, $prefix,
                $normalizedHash, $counts, $errors, $warnings
            ): ImportBatch {
                CarMaker::query()->where('IsActive', true)->lockForUpdate()->findOrFail($carmakerId);
                [$snapshot, $active] = $this->snapshotState($carmakerId, $date);
                $preview = $data;
                $preview['expectedVersion'] = $active?->Id;
                $preview['cvId'] = $this->cvBindingId($active);
                $preview['hash'] = $normalizedHash;
                $preview['counts'] = $counts;
                $storedPreview = $preview;
                unset($storedPreview['issues']);
                if (! $disk->put($prefix.'.json', json_encode($storedPreview, JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('Hasil validasi tidak dapat disimpan.');
                }

                return $this->audit->runWithContext(new AuditContext($actor->User), function () use (
                    $actor, $carmakerId, $date, $errors, $file, $hash, $id, $name, $path, $preview, $snapshot, $warnings
                ): ImportBatch {
                    $batch = new ImportBatch;
                    $batch->forceFill([
                        'UserId' => $actor->Id, 'CarMakerId' => $carmakerId, 'StagingId' => $id,
                        'OriginalFileName' => $name, 'FilePath' => $path, 'FileHash' => $hash, 'FileSize' => $file->getSize(),
                        'ImportType' => $snapshot === null ? 'NEW' : 'REVISION', 'TargetSnapshotId' => $snapshot?->Id,
                        'SnapshotDate' => $date, 'Status' => $errors === 0 ? 'READY' : 'FAILED',
                        'TotalWorksheets' => $preview['counts']['Worksheets'], 'TotalCarModels' => $preview['counts']['Worksheets'],
                        'TotalProducts' => $preview['counts']['Products'], 'TotalWarnings' => $warnings, 'TotalErrors' => $errors,
                        'ExpiredAt' => now('UTC')->addHours(24),
                    ])->save();
                    $maxValidationRows = $preview['issues'] === []
                        ? 0
                        : $this->audit->maxRowsPerInsert(
                            count($preview['issues'][0]) + 1,
                            maxBindings: AuditService::SQL_SERVER_MAX_BINDINGS,
                        );
                    $validationRows = [];
                    foreach ($preview['issues'] as $issue) {
                        $validationRows[] = ['ImportBatchId' => $batch->Id] + $issue;
                        if (count($validationRows) === $maxValidationRows) {
                            $this->insert('ImportValidations', $validationRows);
                            $validationRows = [];
                        }
                    }
                    $this->insert('ImportValidations', $validationRows);
                    $this->audit->record(
                        $errors > 0 ? ActivityEvent::OrderImportFailed : ActivityEvent::OrderValidated,
                        $actor,
                        $batch->Id,
                        after: $errors > 0 ? ['Errors' => $errors] : $preview['counts'],
                    );

                    return $batch;
                });
            });
        } catch (Throwable $exception) {
            $disk->delete([$path, $prefix.'.json']);
            throw $exception;
        }
    }

    public function confirm(User $actor, int $id, string $actual, bool $acknowledged, ?string $reason): ImportBatch
    {
        $job = new CommitOrderImport($id, $actor->Id);
        DB::transaction(function () use ($actor, $id, $actual, $acknowledged, $reason, $job): void {
            $batch = ImportBatch::query()->where('UserId', $actor->Id)->lockForUpdate()->findOrFail($id);
            if ($batch->TotalErrors > 0) {
                throw ValidationException::withMessages(['file' => 'Perbaiki kesalahan validasi sebelum menyimpan data.']);
            }
            if ($batch->Status !== 'READY') {
                return;
            }
            abort_if($batch->ExpiredAt->isPast(), 410, 'Preview sudah kedaluwarsa.');
            CarMaker::query()->where('IsActive', true)->lockForUpdate()->findOrFail($batch->CarMakerId);
            $data = $this->staged($batch);
            if (! in_array($actual, $data['dates'], true)) {
                throw ValidationException::withMessages(['actual_date' => 'Pilih salah satu SR ISSUE DATE dari workbook.']);
            }
            $hasWarnings = $batch->validations()->orderData()->where('Severity', 'WARNING')->exists();
            if ($hasWarnings && ! $acknowledged) {
                throw ValidationException::withMessages(['acknowledge' => 'Konfirmasi peringatan diperlukan.']);
            }
            if ($batch->ImportType === 'REVISION') {
                Gate::forUser($actor)->authorize(Permission::ReviseSnapshot->value);
                if ($reason === null || trim($reason) === '' || strlen($reason) > 500 || preg_match('/\p{Cc}/u', $reason) !== 0) {
                    throw ValidationException::withMessages(['reason' => 'Alasan revisi wajib diisi, maksimal 500 byte tanpa karakter kontrol.']);
                }
            }

            $this->audit->runWithContext(new AuditContext($actor->User), function () use ($hasWarnings, $actual, $batch, $reason): void {
                $batch->forceFill([
                    'Status' => 'QUEUED', 'ActualUntilDate' => $actual,
                    'RevisionReason' => $batch->ImportType === 'REVISION' ? trim($reason) : null,
                    'WarningsConfirmedAt' => $hasWarnings ? now('UTC') : null,
                ])->save();
            });
            $job->submit();
            $this->audit->record(ActivityEvent::OrderQueued, $actor, $id);
        });

        return ImportBatch::query()->where('UserId', $actor->Id)->findOrFail($id);
    }

    public function staged(ImportBatch $batch): array
    {
        return $this->findStaged($batch) ?? throw OperationConflict::stagingMissing();
    }

    public function findStaged(ImportBatch $batch): ?array
    {
        $raw = Storage::disk('local')->get($this->prefix($batch->StagingId).'.json');

        return $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function delete(User $actor, int $id): ImportBatch
    {
        Gate::forUser($actor)->authorize(Permission::ImportOrders->value);

        return DB::transaction(function () use ($actor, $id): ImportBatch {
            $carmakerId = ImportBatch::query()->where('UserId', $actor->Id)->whereKey($id)->value('CarMakerId');
            if ($carmakerId !== null) {
                VarianceLock::acquire((int) $carmakerId);
            }
            $batch = ImportBatch::query()->where('UserId', $actor->Id)->lockForUpdate()->findOrFail($id);

            if ($batch->IsDeleted || $batch->Status === 'CANCELLED' || $batch->Status === 'EXPIRED' || $batch->isExpiredDraft()) {
                throw ValidationException::withMessages(['batch' => 'Data impor ini sudah dihapus atau tidak lagi aktif.']);
            }
            if ($batch->isProcessingStatus()) {
                throw ValidationException::withMessages(['batch' => 'Impor yang sedang diproses tidak dapat dihapus.']);
            }
            if ($batch->Status === 'READY') {
                return $this->cancelLockedDraft($actor, $batch);
            }
            if ($batch->Status === 'FAILED') {
                return $this->deleteLockedBatch($actor, $batch, null, 'Impor gagal dihapus');
            }
            if ($batch->Status === 'COMPLETED') {
                Gate::forUser($actor)->authorize(Permission::DeleteCompletedOrders->value);

                $version = SnapshotVersion::query()->where('ImportBatchId', $batch->Id)->lockForUpdate()->first();
                if ($version !== null) {
                    if ($version->IsDeleted) {
                        throw ValidationException::withMessages(['batch' => 'Versi snapshot ini sudah dihapus.']);
                    }
                    Snapshot::query()->where('Id', $version->SnapshotId)->lockForUpdate()->first();
                    SnapshotVersion::query()->where('SnapshotId', $version->SnapshotId)->lockForUpdate()->get(['Id']);
                }

                return $this->deleteLockedBatch($actor, $batch, $version, 'Impor berhasil dinonaktifkan');
            }

            throw ValidationException::withMessages(['batch' => 'Status data impor tidak mendukung penghapusan.']);
        });
    }

    private function cancelLockedDraft(User $actor, ImportBatch $batch): ImportBatch
    {
        if (! $batch->isReadyDraft() || $batch->snapshotVersion()->exists()) {
            throw ValidationException::withMessages(['batch' => 'Draft ini tidak dapat dibatalkan karena sudah diproses atau tidak lagi aktif.']);
        }

        $previousStatus = $batch->Status;
        $this->audit->runWithContext(new AuditContext($actor->User), function () use ($actor, $batch, $previousStatus): void {
            $batch->forceFill(['Status' => 'CANCELLED'])->save();
            $this->audit->record(
                ActivityEvent::OrderImportCancelled,
                $actor,
                $batch->Id,
                before: ['ImportBatchId' => $batch->Id, 'Status' => $previousStatus, 'IsDeleted' => false],
                after: ['ImportBatchId' => $batch->Id, 'Status' => 'CANCELLED', 'IsDeleted' => false, 'Result' => 'Draft dibatalkan'],
            );
        });

        $this->cleanupStagingAfterCommit($batch);

        return $batch;
    }

    private function deleteLockedBatch(User $actor, ImportBatch $batch, ?SnapshotVersion $version, string $result): ImportBatch
    {
        $previousStatus = $batch->Status;
        $context = new AuditContext($actor->User);

        $this->audit->runWithContext($context, function () use ($actor, $batch, $context, $previousStatus, $result, $version): void {
            if ($version !== null) {
                $version->forceFill([
                    'IsActive' => false,
                    'IsDeleted' => true,
                    'DeletedAt' => $context->timestamp,
                    'DeletedBy' => $actor->Id,
                ])->save();
            }

            $batch->forceFill([
                'IsDeleted' => true,
                'DeletedAt' => $context->timestamp,
                'DeletedBy' => $actor->Id,
            ])->save();

            if ($version !== null) {
                app(VarianceScheduling::class)->changed($version->SnapshotId, $actor);
            }

            $this->audit->record(
                ActivityEvent::OrderImportDeleted,
                $actor,
                $batch->Id,
                before: [
                    'ImportBatchId' => $batch->Id,
                    'SnapshotVersionId' => $version?->Id,
                    'Status' => $previousStatus,
                    'IsDeleted' => false,
                ],
                after: [
                    'ImportBatchId' => $batch->Id,
                    'SnapshotVersionId' => $version?->Id,
                    'Status' => $previousStatus,
                    'IsDeleted' => true,
                    'Result' => $result,
                ],
            );
        });

        $this->cleanupStagingAfterCommit($batch);

        return $batch;
    }

    private function cleanupStagingAfterCommit(ImportBatch $batch): void
    {
        DB::afterCommit(fn () => Storage::disk('local')->delete([
            $this->prefix($batch->StagingId).'.json',
            $batch->FilePath,
        ]));
    }

    public function publish(ImportBatch $batch, User $actor): array
    {
        VarianceLock::acquire($batch->CarMakerId);
        $data = $this->staged($batch);
        if (
            ! isset($data['hash'], $data['sheets'])
            || ! is_string($data['hash'])
            || ! is_array($data['sheets'])
            || ! hash_equals(
                $data['hash'],
                $this->normalizedHash($data['sheets'])
            )
        ) {
            throw new RuntimeException(
                'Integritas data staging tidak valid. Silakan lakukan preview import ulang.'
            );
        }
        CarLaneIdentity::validateStagedSheets($data['sheets']);
        $carmaker = CarMaker::query()->lockForUpdate()->findOrFail($batch->CarMakerId);
        if (! $carmaker->IsActive) {
            throw OperationConflict::carmakerInactive();
        }

        $date = $batch->SnapshotDate->toDateString();
        [$snapshot, $active] = $this->snapshotState($carmaker->Id, $date);
        $actual = $batch->ActualUntilDate->toDateString();
        if ($snapshot !== null) {
            Gate::forUser($actor)->authorize(Permission::ReviseSnapshot->value);
        }
        if ($active?->Id !== $data['expectedVersion']) {
            throw OperationConflict::snapshotChanged();
        }
        DB::afterCommit(fn () => Storage::disk('local')->delete($this->prefix($batch->StagingId).'.json'));
        if ($active !== null && $active->NormalizedDataHash === $data['hash'] && $active->ActualUntilDate->toDateString() === $actual) {
            return $data['counts'] + ['Duplicate' => true];
        }

        if ($active !== null) {
            $active->forceFill(['IsActive' => false])->save();
        }
        if ($snapshot === null) {
            $snapshot = new Snapshot;
            $snapshot->forceFill(['CarMakerId' => $carmaker->Id, 'SnapshotDate' => $date])->save();
        }
        $batch->forceFill(['TargetSnapshotId' => $snapshot->Id])->save();
        $next = (int) SnapshotVersion::query()->where('SnapshotId', $snapshot->Id)->max('VersionNumber') + 1;
        $version = new SnapshotVersion;
        $version->forceFill([
            'SnapshotId' => $snapshot->Id, 'ImportBatchId' => $batch->Id, 'CarMakerId' => $carmaker->Id,
            'VersionNumber' => $next, 'ReceivedDate' => $batch->RegisterDate->setTimezone('Asia/Jakarta')->toDateString(),
            'ActualUntilDate' => $actual, 'RevisionReason' => $batch->RevisionReason,
            'NormalizedDataHash' => $data['hash'], 'IsActive' => true, 'CvVersionId' => $this->cvBindingId($active),
        ])->save();

        $models = $this->carModels->resolveOrCreate($actor, $carmaker->Id, array_column($data['sheets'], 'model'));
        foreach ($data['sheets'] as $order => $sheet) {
            $this->persistSheet($version->Id, $models[$order]['CarModelId'], $order + 1, $sheet, $actor);
        }

        // The snapshot, completion state, invalidation and queue tickets commit together.
        $batch->forceFill(['Status' => 'COMPLETED'])->save();
        app(VarianceScheduling::class)->changed($snapshot->Id, $actor);

        return $data['counts'] + ['Duplicate' => false];
    }

    private function expireDrafts(User $actor): void
    {
        DB::transaction(function () use ($actor): void {
            $expired = ImportBatch::query()->where('UserId', $actor->Id)->where('Status', 'READY')
                ->where('ExpiredAt', '<=', now('UTC'))->lockForUpdate()->orderBy('Id')->limit(10)->get();
            foreach ($expired as $batch) {
                $this->audit->runWithContext(new AuditContext($actor->User), function () use ($batch): void {
                    $batch->forceFill(['Status' => 'EXPIRED'])->save();
                });
                DB::afterCommit(fn () => Storage::disk('local')->delete([
                    $this->prefix($batch->StagingId).'.json', $batch->FilePath,
                ]));
            }
        });
    }

    private function snapshotState(int $carmaker, string $date): array
    {
        $snapshot = Snapshot::query()->where('CarMakerId', $carmaker)->where('SnapshotDate', $date)->first();
        $active = $snapshot === null ? null : SnapshotVersion::query()
            ->where('SnapshotId', $snapshot->Id)
            ->where('IsDeleted', false)
            ->where('IsActive', true)
            ->first();

        return [$snapshot, $active];
    }

    private function cvBindingId(?SnapshotVersion $active): ?int
    {
        return $active === null
            ? CvVersion::query()->orderByDesc('VersionNumber')->value('Id')
            : $active->CvVersionId;
    }

    private function persistSheet(int $version, int $model, int $order, array $sheet, User $actor): void
    {
        $auditContext = $this->audit->requireContext();
        if ($auditContext->verifiedActor !== $actor->User) {
            throw new RuntimeException('Snapshot period actor does not match the verified audit context.');
        }

        $sheetId = DB::table('dbo.SnapshotWorksheets')->insertGetId($this->audit->insertAttributes($auditContext, [
            'SnapshotVersionId' => $version, 'CarModelId' => $model, 'WorksheetName' => $sheet['name'], 'WorksheetOrder' => $order,
        ]));
        $periods = [];
        foreach ($sheet['periods'] as $column => $period) {
            $periods[] = [
                'SnapshotWorksheetId' => $sheetId, 'SourceColumnNumber' => $column, 'PeriodOrder' => count($periods) + 1,
                'SrIssueDate' => $period['date'], 'EtdPort' => $period['etd'], 'SrNumber' => $period['sr'],
                'User' => $auditContext->verifiedActor, 'Role' => $actor->Role->value,
                'TimeChartMonth' => $period['timeChartMonth'] ?? null,
                'TimeChartWeek' => $period['timeChartWeek'] ?? null,
                'TimeChartYear' => $period['timeChartYear'] ?? null,
            ];
        }
        $this->insert('SnapshotPeriods', $periods);
        $periodIds = DB::table('dbo.SnapshotPeriods')->where('SnapshotWorksheetId', $sheetId)->pluck('Id', 'SourceColumnNumber');
        $rows = $duplicates = [];
        foreach ($sheet['products'] as $row => $product) {
            $attributes = [
                'SnapshotWorksheetId' => $sheetId, 'ProductNo' => $product['product'], 'SourceCarName' => $product['car'],
                'Family' => $product['family'], 'JigType' => $product['jig'], 'LineNumber' => $product['line'],
                'SourceRowNumber' => $row, 'OpeningBalance' => $product['opening'], 'OpeningBalanceSource' => $product['source'],
                'DuplicateOfProductId' => null,
            ];
            if ($product['duplicate'] === null) {
                $rows[] = $attributes;
            } else {
                $duplicates[$row] = $attributes;
            }
        }
        $this->insert('SnapshotProducts', $rows);
        $productIds = DB::table('dbo.SnapshotProducts')->where('SnapshotWorksheetId', $sheetId)->pluck('Id', 'SourceRowNumber');
        foreach ($duplicates as $row => &$attributes) {
            $attributes['DuplicateOfProductId'] = $productIds[$sheet['products'][$row]['duplicate']];
        }
        unset($attributes);
        if ($duplicates !== []) {
            $this->insert('SnapshotProducts', array_values($duplicates));
            $duplicateProductIds = DB::table('dbo.SnapshotProducts')
                ->where('SnapshotWorksheetId', $sheetId)
                ->whereNotNull('DuplicateOfProductId')
                ->pluck('Id', 'SourceRowNumber');
            $productIds = $productIds->union($duplicateProductIds);
        }

        $details = [];
        $maxDetailsPerInsert = $this->maxInsertRows(7);
        foreach ($sheet['products'] as $row => $product) {
            foreach ($product['details'] as $column => [$qty, $cum, $expected, $status]) {
                $details[] = [
                    'SnapshotProductId' => $productIds[$row], 'SnapshotPeriodId' => $periodIds[$column],
                    'SnapshotWorksheetId' => $sheetId, 'OriginalQty' => $qty, 'OriginalCum' => $cum,
                    'CalculatedCum' => $expected, 'CumValidationStatus' => $status,
                ];
                if (count($details) === $maxDetailsPerInsert) {
                    $this->insert('SnapshotOrderDetails', $details);
                    $details = [];
                }
            }
        }
        $this->insert('SnapshotOrderDetails', $details);
    }

    private function insert(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $context = $this->audit->requireContext();
        $auditAttributes = $this->audit->insertAttributes($context);
        $columns = array_keys($rows[0]);
        $grammar = DB::connection()->getQueryGrammar();
        $businessColumns = $grammar->columnize($columns);
        $targetColumns = $grammar->columnize([...$columns, ...array_keys($auditAttributes)]);
        $target = $grammar->wrapTable('dbo.'.$table);
        $auditPlaceholders = implode(', ', array_fill(0, count($auditAttributes), '?'));
        $rowPlaceholder = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $maxRows = $this->maxInsertRows(count($columns));
        $chunks = count($rows) > $maxRows ? array_chunk($rows, $maxRows) : [$rows];
        foreach ($chunks as $chunk) {

            $bindings = array_values($auditAttributes);
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $bindings[] = $row[$column];
                }
            }
            $values = implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
            DB::insert(
                "INSERT INTO {$target} ({$targetColumns}) SELECT {$businessColumns}, {$auditPlaceholders} FROM (VALUES {$values}) AS [source] ({$businessColumns})",
                $bindings,
            );
        }
    }

    private function maxInsertRows(int $businessColumns): int
    {
        return intdiv(AuditService::MAX_BINDINGS - count(AuditService::COLUMNS), $businessColumns);
    }

    private function normalizedHash(array $sheets): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, '[');
        $firstSheet = true;
        foreach ($sheets as $sheet) {
            if (! $firstSheet) {
                hash_update($hash, ',');
            }
            $firstSheet = false;

            // Keep the historical content-fingerprint format: before CarLane, model
            // was the normalized worksheet title. Product metadata already includes
            // CARNAME. A renamed sheet is still a source revision, not a new CarLane.
            $sourceName = CarModelName::normalize($sheet['name']);
            hash_update($hash, '['.json_encode($sourceName, JSON_THROW_ON_ERROR).',[');
            $firstPeriod = true;
            foreach ($sheet['periods'] as $period) {
                if (! $firstPeriod) {
                    hash_update($hash, ',');
                }
                $firstPeriod = false;

                hash_update($hash, json_encode($period, JSON_THROW_ON_ERROR));
            }

            hash_update($hash, '],[');
            $firstProduct = true;
            foreach ($sheet['products'] as $product) {
                if (! $firstProduct) {
                    hash_update($hash, ',');
                }
                $firstProduct = false;

                $normalizedProduct = array_replace($product, [
                    'duplicate' => $product['duplicate'] !== null,
                    'details' => array_values($product['details']),
                ]);
                hash_update($hash, json_encode($normalizedProduct, JSON_THROW_ON_ERROR));
            }

            hash_update($hash, ']]');
        }
        hash_update($hash, ']');

        return hash_final($hash);
    }

    private function counts(array $data): array
    {
        $products = $details = 0;
        foreach ($data['sheets'] as $sheet) {
            $products += count($sheet['products']);
            $details += count($sheet['products']) * count($sheet['periods']);
        }

        return ['Worksheets' => count($data['sheets']), 'Products' => $products, 'Periods' => count($data['dates']), 'Details' => $details];
    }

    private function prefix(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Identitas staging tidak valid.');
        }

        return 'order-imports/'.strtolower($id);
    }
}
