<?php

namespace App\Support\Imports;

use App\Enums\ActivityEvent;
use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CvVersion;
use App\Models\ImportBatch;
use App\Models\Snapshot;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use App\Support\CarModels\CarModelRegistration;
use Illuminate\Bus\Dispatcher;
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

    public function stage(User $actor, int $customerId, string $date, UploadedFile $file): ImportBatch
    {
        Customer::query()->where('IsActive', true)->findOrFail($customerId);
        $this->expireDrafts($actor);
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if ($name === '' || strlen($name) > 255 || preg_match('/\p{Cc}/u', $name) !== 0) {
            throw ValidationException::withMessages(['file' => 'Nama file tidak valid.']);
        }

        try {
            $data = $this->reader->read($file->getPathname(), $date);
            // Keep the private draft format compatible with jobs and previews from the previous release.
            foreach ($data['sheets'] as &$sheet) {
                $columns = array_keys($sheet['periods']);
                foreach ($sheet['products'] as &$product) {
                    $product['details'] = array_combine($columns, array_chunk($product['details'], 4));
                }
                unset($product);
            }
            unset($sheet);
        } catch (ValidationException $exception) {
            $this->audit->record(ActivityEvent::OrderImportFailed, $actor);
            throw $exception;
        }

        $id = (string) Str::uuid();
        $prefix = $this->prefix($id);
        $disk = Storage::disk('local');
        $path = $prefix.'.workbook';
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false || $disk->putFileAs('order-imports', $file, $id.'.workbook') === false) {
            throw new RuntimeException('File sumber tidak dapat disimpan.');
        }

        try {
            return DB::transaction(function () use ($actor, $customerId, $date, $data, $disk, $file, $hash, $id, $name, $path, $prefix): ImportBatch {
                Customer::query()->where('IsActive', true)->lockForUpdate()->findOrFail($customerId);
                [$snapshot, $active] = $this->snapshotState($customerId, $date);
                $preview = $data;
                $preview['expectedVersion'] = $active?->Id;
                // Retain the internal draft binding field for rollback to the previous release.
                $preview['cvId'] = $this->cvBindingId($active);
                $preview['hash'] = $this->normalizedHash($data['sheets']);
                $preview['counts'] = $this->counts($data);
                $errors = count(array_filter($preview['issues'], static fn (array $issue): bool => $issue['Severity'] === 'ERROR'));
                $warnings = count($preview['issues']) - $errors;
                $storedPreview = $preview;
                unset($storedPreview['issues']);
                if (! $disk->put($prefix.'.json', json_encode($storedPreview, JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('Hasil validasi tidak dapat disimpan.');
                }

                return $this->audit->runWithContext(new AuditContext($actor->User), function () use (
                    $actor, $customerId, $date, $errors, $file, $hash, $id, $name, $path, $preview, $snapshot, $warnings
                ): ImportBatch {
                    $batch = new ImportBatch;
                    $batch->forceFill([
                        'UserId' => $actor->Id, 'CustomerId' => $customerId, 'StagingId' => $id,
                        'OriginalFileName' => $name, 'FilePath' => $path, 'FileHash' => $hash, 'FileSize' => $file->getSize(),
                        'ImportType' => $snapshot === null ? 'NEW' : 'REVISION', 'TargetSnapshotId' => $snapshot?->Id,
                        'SnapshotDate' => $date, 'Status' => $errors === 0 ? 'READY' : 'FAILED',
                        'TotalWorksheets' => $preview['counts']['Worksheets'], 'TotalCarModels' => $preview['counts']['Worksheets'],
                        'TotalProducts' => $preview['counts']['Products'], 'TotalWarnings' => $warnings, 'TotalErrors' => $errors,
                        'ExpiredAt' => now('UTC')->addHours(24),
                    ])->save();
                    $this->insert('ImportValidations', array_map(static fn (array $issue): array => ['ImportBatchId' => $batch->Id] + $issue, $preview['issues']));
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
        $runInline = DB::transaction(function () use ($actor, $id, $actual, $acknowledged, $reason): bool {
            $batch = ImportBatch::query()->where('UserId', $actor->Id)->lockForUpdate()->findOrFail($id);
            if ($batch->TotalErrors > 0) {
                throw ValidationException::withMessages(['file' => 'Perbaiki kesalahan validasi sebelum menyimpan data.']);
            }
            if ($batch->Status !== 'READY') {
                return false;
            }
            abort_if($batch->ExpiredAt->isPast(), 410, 'Preview sudah kedaluwarsa.');
            Customer::query()->where('IsActive', true)->lockForUpdate()->findOrFail($batch->CustomerId);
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
            $job = new CommitOrderImport($id, $actor->Id);
            $job->submit(background: true);
            $this->audit->record(ActivityEvent::OrderQueued, $actor, $id);

            return $data['counts']['Details'] <= 500;
        });

        // Short imports may finish in the request. The durable ticket also covers an interrupted request.
        if ($runInline) {
            try {
                app(Dispatcher::class)->dispatchNow(new CommitOrderImport($id, $actor->Id));
            } catch (RuntimeException) {
                // The durable job owns retries and final failure reporting.
            }
        }

        return ImportBatch::query()->where('UserId', $actor->Id)->findOrFail($id);
    }

    public function staged(ImportBatch $batch): array
    {
        return $this->findStaged($batch) ?? throw new RuntimeException('Hasil staging tidak tersedia.');
    }

    public function findStaged(ImportBatch $batch): ?array
    {
        $raw = Storage::disk('local')->get($this->prefix($batch->StagingId).'.json');

        return $raw === null ? null : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    public function delete(User $actor, int $id): ImportBatch
    {
        return DB::transaction(function () use ($actor, $id): ImportBatch {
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
                if ($actor->Role !== UserRole::SuperAdmin) {
                    abort(403, 'Hanya Super Admin yang dapat menghapus data impor berhasil.');
                }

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
        $data = $this->staged($batch);
        $customer = Customer::query()->lockForUpdate()->findOrFail($batch->CustomerId);
        if (! $customer->IsActive) {
            throw new RuntimeException('Customer nonaktif.');
        }

        $date = $batch->SnapshotDate->toDateString();
        [$snapshot, $active] = $this->snapshotState($customer->Id, $date);
        $actual = $batch->ActualUntilDate->toDateString();
        DB::afterCommit(fn () => Storage::disk('local')->delete($this->prefix($batch->StagingId).'.json'));
        if ($active?->NormalizedDataHash === $data['hash'] && $active->ActualUntilDate->toDateString() === $actual) {
            return $data['counts'] + ['Duplicate' => true];
        }
        $historicalDuplicate = $snapshot !== null && SnapshotVersion::query()->where('SnapshotId', $snapshot->Id)
            ->where('IsDeleted', false)
            ->where('NormalizedDataHash', $data['hash'])->where('ActualUntilDate', $actual)->exists();
        if ($historicalDuplicate || $active?->Id !== $data['expectedVersion']) {
            throw new RuntimeException('Versi berubah atau data sudah pernah dipublikasikan. Unggah ulang untuk membuat preview.');
        }
        if ($active !== null) {
            Gate::forUser($actor)->authorize(Permission::ReviseSnapshot->value);
            $active->forceFill(['IsActive' => false])->save();
        }
        if ($snapshot === null) {
            $snapshot = new Snapshot;
            $snapshot->forceFill(['CustomerId' => $customer->Id, 'SnapshotDate' => $date])->save();
        }
        $batch->forceFill(['TargetSnapshotId' => $snapshot->Id])->save();
        $next = (int) SnapshotVersion::query()->where('SnapshotId', $snapshot->Id)->max('VersionNumber') + 1;
        $version = new SnapshotVersion;
        $version->forceFill([
            'SnapshotId' => $snapshot->Id, 'ImportBatchId' => $batch->Id, 'CustomerId' => $customer->Id,
            'VersionNumber' => $next, 'ReceivedDate' => $batch->RegisterDate->setTimezone('Asia/Jakarta')->toDateString(),
            'ActualUntilDate' => $actual, 'RevisionReason' => $batch->RevisionReason,
            'NormalizedDataHash' => $data['hash'], 'IsActive' => true, 'CvVersionId' => $this->cvBindingId($active),
        ])->save();

        $models = $this->carModels->resolveOrCreate($actor, $customer->Id, array_column($data['sheets'], 'model'));
        foreach ($data['sheets'] as $order => $sheet) {
            $this->persistSheet($version->Id, $models[$order]['CarModelId'], $order + 1, $sheet);
        }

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

    private function snapshotState(int $customer, string $date): array
    {
        $snapshot = Snapshot::query()->where('CustomerId', $customer)->where('SnapshotDate', $date)->first();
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

    private function persistSheet(int $version, int $model, int $order, array $sheet): void
    {
        $sheetId = DB::table('dbo.SnapshotWorksheets')->insertGetId($this->audit->insertAttributes($this->audit->requireContext(), [
            'SnapshotVersionId' => $version, 'CarModelId' => $model, 'WorksheetName' => $sheet['name'], 'WorksheetOrder' => $order,
        ]));
        $periods = [];
        foreach ($sheet['periods'] as $column => $period) {
            $periods[] = [
                'SnapshotWorksheetId' => $sheetId, 'SourceColumnNumber' => $column, 'PeriodOrder' => count($periods) + 1,
                'SrIssueDate' => $period['date'], 'EtdPort' => $period['etd'], 'SrNumber' => $period['sr'],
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
            $productIds = DB::table('dbo.SnapshotProducts')->where('SnapshotWorksheetId', $sheetId)->pluck('Id', 'SourceRowNumber');
        }

        foreach (array_chunk($sheet['products'], 30, true) as $products) {
            $details = [];
            foreach ($products as $row => $product) {
                foreach ($product['details'] as $column => [$qty, $cum, $expected, $status]) {
                    $details[] = [
                        'SnapshotProductId' => $productIds[$row], 'SnapshotPeriodId' => $periodIds[$column],
                        'SnapshotWorksheetId' => $sheetId, 'OriginalQty' => $qty, 'OriginalCum' => $cum,
                        'CalculatedCum' => $expected, 'CumValidationStatus' => $status,
                    ];
                }
            }
            $this->insert('SnapshotOrderDetails', $details);
        }
    }

    private function insert(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $context = $this->audit->requireContext();
        foreach (array_chunk($rows, $this->audit->maxRowsPerInsert(count($rows[0]))) as $chunk) {
            DB::table('dbo.'.$table)->insert(array_map(fn (array $row): array => $this->audit->insertAttributes($context, $row), $chunk));
        }
    }

    private function normalizedHash(array $sheets): string
    {
        $content = [];
        foreach ($sheets as $sheet) {
            $products = array_map(static fn (array $product): array => array_replace($product, [
                'duplicate' => $product['duplicate'] !== null,
                'details' => array_values($product['details']),
            ]), $sheet['products']);
            $content[] = [$sheet['model'], array_values($sheet['periods']), array_values($products)];
        }

        return hash('sha256', json_encode($content, JSON_THROW_ON_ERROR));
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
