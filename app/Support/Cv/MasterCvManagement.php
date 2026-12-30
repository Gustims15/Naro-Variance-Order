<?php

namespace App\Support\Cv;

use App\Enums\ActivityEvent;
use App\Enums\CvOperation;
use App\Enums\Permission;
use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\SnapshotCvBindingChange;
use App\Models\SnapshotVersion;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

final class MasterCvManagement
{
    private const int MATCH_BATCH_SIZE = 1000;

    public function __construct(private readonly AuditService $audit) {}

    public function preview(User $actor, CvChangeSet $changeSet): CvPreview
    {
        $connection = (new CvVersion)->getConnection();

        return $connection->transaction(function () use ($actor, $changeSet, $connection): CvPreview {
            CvVersionLock::acquire($connection, exclusive: false);
            $actor = $this->authorize($actor, $this->permission($changeSet));

            return $this->buildPreview($connection, $actor, $changeSet);
        });
    }

    public function commit(User $actor, CvChangeSet $changeSet, string $confirmation, ?string $importDraft = null): ?CvVersion
    {
        $connection = (new CvVersion)->getConnection();

        return $connection->transaction(function () use ($actor, $changeSet, $confirmation, $importDraft, $connection): ?CvVersion {
            CvVersionLock::acquire($connection, exclusive: true);
            $actor = $this->authorize($actor, $this->permission($changeSet), hold: true);
            if ($changeSet->operation === CvOperation::Import && $importDraft !== null) {
                $recorded = $this->audit->recordedOperation(ActivityEvent::CvImported, $actor, $importDraft);
                if ($recorded !== null) {
                    return $recorded->ReferenceId === null ? null : CvVersion::query()->findOrFail($recorded->ReferenceId);
                }
            }

            $latest = CvVersion::query()->orderByDesc('VersionNumber')->first();
            $preview = $this->buildPreview($connection, $actor, $changeSet, collectChanges: true);

            if (! hash_equals($preview->confirmation, $confirmation)) {
                throw new CvPreviewChanged($preview);
            }
            if ($preview->errors !== []) {
                throw ValidationException::withMessages(['cv' => array_column($preview->errors, 'message')]);
            }

            if ($changeSet->operation !== CvOperation::Delete
                && $preview->counts['new'] + $preview->counts['changed'] + $preview->counts['deactivated'] === 0) {
                if ($changeSet->operation === CvOperation::Import) {
                    $this->recordImport($actor, $preview, null, $importDraft);
                }

                return null;
            }

            $context = new AuditContext($actor->User);

            return $this->audit->runWithContext($context, function () use ($actor, $connection, $changeSet, $preview, $latest, $context, $importDraft): CvVersion {
                $counts = $preview->counts;
                $active = $connection->table('dbo.CvMappings')->whereNull('ToVersionId')->count();
                $version = new CvVersion;
                $version->forceFill([
                    'VersionNumber' => ($latest?->VersionNumber ?? 0) + 1,
                    'PreviousVersionId' => $latest?->Id,
                    'SourceType' => $changeSet->operation->sourceType(),
                    'OriginalFileName' => $changeSet->originalFileName,
                    'FileHash' => $changeSet->fileHash,
                    'ChangeReason' => $changeSet->reason,
                    'TotalInputProducts' => $preview->inputProducts,
                    'TotalNewMappings' => $counts['new'],
                    'TotalChangedMappings' => $counts['changed'],
                    'TotalUnchangedMappings' => $counts['unchanged'],
                    'TotalDeactivatedMappings' => $counts['deactivated'],
                    'TotalActiveMappings' => $active + $counts['new'] - $counts['deactivated'],
                ])->save();

                if ($changeSet->operation === CvOperation::Import) {
                    $this->recordImport($actor, $preview, $version->Id, $importDraft);
                } else {
                    $this->recordManualChange($actor, $changeSet, $preview, $version->Id);
                }

                if ($changeSet->operation !== CvOperation::Delete || $counts['deactivated'] === 1) {
                    $this->persistMappings($connection, $preview->changes, $version->Id, $context);
                }
                if ($changeSet->operation === CvOperation::Delete) {
                    $connection->table('dbo.CvMappingDeletions')->insert($this->audit->insertAttributes($context, [
                        'MappingId' => $changeSet->expectedMappingId,
                        'VersionId' => $version->Id,
                    ]));
                }

                return $version;
            });
        });
    }

    private function recordImport(User $actor, CvPreview $preview, ?int $versionId, ?string $importDraft): void
    {
        $this->audit->record(ActivityEvent::CvImported, $actor, $versionId, after: [
            'Input' => $preview->inputRows,
            'New' => $preview->counts['new'],
            'Changed' => $preview->counts['changed'],
            'Unchanged' => $preview->counts['unchanged'],
            'Deactivated' => $preview->counts['deactivated'],
            'Duplicates' => $preview->duplicates,
        ], operationId: $importDraft);
    }

    private function recordManualChange(User $actor, CvChangeSet $changeSet, CvPreview $preview, int $versionId): void
    {
        $event = match ($changeSet->operation) {
            CvOperation::Create => ActivityEvent::CvCreated,
            CvOperation::Update, CvOperation::Correction, CvOperation::ProductCorrection => ActivityEvent::CvEdited,
            CvOperation::Deactivation => ActivityEvent::CvDeactivated,
            CvOperation::Reactivate => ActivityEvent::CvReactivated,
            CvOperation::Delete => ActivityEvent::CvDeleted,
            CvOperation::Import => throw new LogicException('Use the import summary for this operation.'),
        };
        $mappingId = $changeSet->expectedMappingId ?? $preview->changes[0]['mappingId'] ?? null;
        $mapping = $mappingId === null ? null : CvMapping::query()->with('masterCv')->find($mappingId);
        if ($mapping === null && $changeSet->operation === CvOperation::Reactivate) {
            $mapping = $this->productMappings($changeSet->rows[0]['productNo'])->explicitlyInactive()->first();
        }
        $row = $changeSet->rows[array_key_last($changeSet->rows)];
        $before = $mapping === null ? [] : [
            'ProductNo' => $mapping->ProductNo,
            'CvCode' => $mapping->masterCv->CvCode,
            'IsActive' => $mapping->ToVersionId === null,
        ];
        $after = $event === ActivityEvent::CvDeleted ? [] : [
            'ProductNo' => $row['productNo'],
            'CvCode' => $row['cvCode'] ?? $mapping?->masterCv->CvCode,
            'IsActive' => $row['cvCode'] !== null,
        ];

        $this->audit->record($event, $actor, $versionId, $before, $after);
    }

    public function mappingAtVersion(User $actor, string $productNo, int $versionNumber): ?CvMapping
    {
        $this->authorize($actor, Permission::ViewMasterCv);
        if ($versionNumber < 1 || ! CvVersion::query()->where('VersionNumber', $versionNumber)->exists()) {
            throw ValidationException::withMessages(['version' => 'Versi CV tidak ditemukan. Pilih versi yang tersedia.']);
        }

        return $this->productMappings($productNo)->atVersion($versionNumber)->first();
    }

    /** @return Collection<int, CvMapping> */
    public function history(User $actor, string $productNo): Collection
    {
        $this->authorize($actor, Permission::ViewMasterCv);

        return $this->orderedHistory($productNo)->get();
    }

    /** @return Builder<CvMapping> */
    private function orderedHistory(string $productNo): Builder
    {
        return $this->productMappings($productNo)->orderBy(
            CvVersion::query()->select('VersionNumber')->whereColumn('dbo.CvVersions.Id', 'dbo.CvMappings.FromVersionId'),
        );
    }

    public function rebind(
        User $actor,
        int $snapshotVersionId,
        ?int $expectedCvVersionId,
        ?int $newCvVersionNumber,
        string $reason,
    ): SnapshotCvBindingChange {
        $connection = (new CvVersion)->getConnection();

        return $connection->transaction(function () use ($connection, $actor, $snapshotVersionId, $expectedCvVersionId, $newCvVersionNumber, $reason): SnapshotCvBindingChange {
            CvVersionLock::acquire($connection, exclusive: false);
            $actor = $this->authorize($actor, Permission::RebindSnapshotCv, hold: true);
            $reason = CvChangeSet::validateReason($reason, required: true);
            $snapshot = SnapshotVersion::query()->lockForUpdate()->findOrFail($snapshotVersionId);
            if ($snapshot->CvVersionId !== $expectedCvVersionId) {
                throw ValidationException::withMessages(['binding' => 'Versi CV yang terhubung ke snapshot sudah berubah. Muat ulang halaman dan konfirmasi kembali.']);
            }

            $newVersionId = $newCvVersionNumber === null ? null : CvVersion::query()
                ->where('VersionNumber', $newCvVersionNumber)->firstOrFail(['Id'])->Id;
            if ($newVersionId === $expectedCvVersionId) {
                throw ValidationException::withMessages(['binding' => 'Pilih versi CV yang berbeda dari versi saat ini.']);
            }

            return $this->audit->runWithContext(new AuditContext($actor->User), function () use ($snapshotVersionId, $expectedCvVersionId, $newVersionId, $reason): SnapshotCvBindingChange {
                $history = new SnapshotCvBindingChange;
                $history->forceFill([
                    'SnapshotVersionId' => $snapshotVersionId,
                    'PreviousCvVersionId' => $expectedCvVersionId,
                    'NewCvVersionId' => $newVersionId,
                    'ChangeReason' => $reason,
                ])->save();

                return $history;
            });
        });
    }

    private function permission(CvChangeSet $changeSet): Permission
    {
        return $changeSet->operation === CvOperation::Import ? Permission::ImportCv : Permission::ManageMasterCv;
    }

    private function authorize(User $actor, Permission $permission, bool $hold = false): User
    {
        $query = User::query();
        if ($hold) {
            $query->sharedLock();
        }

        $verified = $query->find($actor->getKey(), ['Id', 'User', 'Role', 'IsActive']);
        if ($verified === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($verified)->authorize($permission->value);

        return $verified;
    }

    /** @return Builder<CvMapping> */
    private function productMappings(string $productNo): Builder
    {
        return CvMapping::query()->with(['masterCv', 'fromVersion', 'toVersion'])
            ->whereRaw('ProductNo = CONVERT(varchar(100), CAST(? AS nvarchar(100)) COLLATE Latin1_General_100_BIN2_UTF8)', [
                CvIdentifier::productNo($productNo),
            ]);
    }

    private function buildPreview(Connection $connection, User $actor, CvChangeSet $changeSet, bool $collectChanges = false): CvPreview
    {
        $mappingIds = [];
        $changes = [];
        $previousCv = null;
        $includePreviousCv = in_array($changeSet->operation, [CvOperation::Update, CvOperation::Correction, CvOperation::ProductCorrection], true);
        $errors = $changeSet->errors;
        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'deactivated' => 0];
        foreach (array_chunk($changeSet->rows, self::MATCH_BATCH_SIZE) as $batch) {
            $current = $this->activeMappings($connection, array_column($batch, 'productNo'));
            if ($changeSet->operation === CvOperation::ProductCorrection) {
                $source = $current['p'.$batch[0]['productNo']] ?? null;
                if ($source === null || (int) $source->Id !== $changeSet->expectedMappingId) {
                    $errors[] = ['code' => 'stale_product_mapping', 'message' => 'Mapping Product No lama sudah berubah. Kembali ke daftar dan pilih mapping aktif yang terbaru.'];
                }
                if (isset($current['p'.$batch[1]['productNo']])) {
                    $errors[] = ['code' => 'active_replacement', 'message' => 'Product No baru sudah memiliki mapping aktif. Masukkan Product No lain.'];
                }
                if ($errors !== []) {
                    break;
                }
            }
            foreach ($batch as ['productNo' => $productNo, 'cvCode' => $cvCode]) {
                $mapping = $current['p'.$productNo] ?? null;
                if ($changeSet->operation === CvOperation::Delete || $changeSet->operation === CvOperation::Reactivate) {
                    $inactiveId = $mapping === null
                        ? $this->productMappings($productNo)->withoutEagerLoads()->explicitlyInactive()->value('Id')
                        : null;
                    if ($changeSet->operation === CvOperation::Reactivate) {
                        if ($inactiveId === null || ($changeSet->expectedMappingId !== null && (int) $inactiveId !== $changeSet->expectedMappingId)) {
                            $errors[] = ['code' => 'invalid_operation', 'message' => 'Pilih mapping yang terakhir dinonaktifkan dari daftar.'];

                            continue;
                        }
                    } else {
                        $targetId = $mapping?->Id ?? $inactiveId;
                        if ($targetId === null || (int) $targetId !== $changeSet->expectedMappingId) {
                            $errors[] = ['code' => 'invalid_operation', 'message' => 'Data yang akan dihapus sudah berubah. Pilih kembali dari daftar.'];

                            continue;
                        }
                        if ($mapping !== null) {
                            $counts['deactivated']++;
                            if ($collectChanges) {
                                $changes[] = ['productNo' => $productNo, 'cvCode' => null, 'mappingId' => (int) $targetId];
                            }
                        }
                        $mappingIds[] = (int) $targetId;

                        continue;
                    }
                }
                $error = $changeSet->operation !== CvOperation::ProductCorrection && $changeSet->expectedMappingId !== null
                    && $changeSet->operation !== CvOperation::Reactivate
                    && ($mapping === null || (int) $mapping->Id !== $changeSet->expectedMappingId)
                    ? 'Mapping sudah berubah. Pilih data aktif terbaru dari daftar.'
                    : $this->manualConflict($changeSet->operation, $productNo, $mapping !== null);
                if ($error !== null) {
                    $errors[] = ['code' => 'invalid_operation', 'message' => $error];

                    continue;
                }

                $status = match (true) {
                    $cvCode === null => 'deactivated',
                    $mapping === null => 'new',
                    $mapping->CvCode === $cvCode => 'unchanged',
                    default => 'changed',
                };

                $counts[$status]++;
                $mappingId = $mapping === null ? null : (int) $mapping->Id;
                $mappingIds[] = $mappingId;
                if ($includePreviousCv) {
                    $previousCv ??= $mapping?->CvCode;
                }
                if ($collectChanges && $status !== 'unchanged') {
                    $changes[] = compact('productNo', 'cvCode', 'mappingId');
                }
            }
        }

        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new LogicException('An application key is required to confirm CV previews.');
        }

        $confirmationInput = get_object_vars($changeSet);
        if ($changeSet->expectedMappingId === null) {
            unset($confirmationInput['expectedMappingId']);
        }
        $confirmationData = [$actor->Id, $confirmationInput, $mappingIds, $errors];
        if ($changeSet->operation === CvOperation::Delete) {
            $confirmationData[] = $counts['deactivated'];
        }

        return new CvPreview(
            $changeSet->inputRows,
            count($changeSet->rows),
            $changeSet->duplicates,
            $previousCv,
            $changes,
            $counts,
            $changeSet->warnings,
            $errors,
            hash_hmac('sha256', json_encode($confirmationData, JSON_THROW_ON_ERROR), $key),
        );
    }

    private function manualConflict(CvOperation $operation, string $productNo, bool $isActive): ?string
    {
        return match ($operation) {
            CvOperation::Import, CvOperation::ProductCorrection, CvOperation::Reactivate, CvOperation::Delete => null,
            CvOperation::Update, CvOperation::Correction, CvOperation::Deactivation => $isActive ? null : 'Product No ini tidak memiliki mapping CV aktif. Pilih mapping yang masih aktif.',
            CvOperation::Create => $isActive || $this->productMappings($productNo)->exists() ? 'Product No ini sudah terdaftar. Ubah mapping aktif atau aktifkan kembali mapping lama.' : null,
        };
    }

    /**
     * @param  list<string>  $products
     * @return array<string, object{Id: int, ProductNo: string, CvCode: string}>
     */
    private function activeMappings(Connection $connection, array $products): array
    {
        $active = [];
        $matches = $connection->select(<<<'SQL'
            SELECT m.Id, m.ProductNo, c.CvCode
            FROM OPENJSON(CAST(? AS nvarchar(max))) AS incoming
            INNER JOIN dbo.CvMappings AS m
                ON m.ProductNo = CONVERT(varchar(100), incoming.[value] COLLATE Latin1_General_100_BIN2_UTF8)
                AND m.ToVersionId IS NULL
            INNER JOIN dbo.MasterCvs AS c ON c.Id = m.CvId
            SQL, [json_encode($products, JSON_THROW_ON_ERROR)], false);
        foreach ($matches as $match) {
            $active['p'.$match->ProductNo] = $match;
        }

        return $active;
    }

    /** @param list<array{productNo: string, cvCode: ?string, mappingId: ?int}> $changes */
    private function persistMappings(Connection $connection, array $changes, int $versionId, AuditContext $context): void
    {
        $codes = [];
        $closingIds = [];
        foreach ($changes as $change) {
            if ($change['cvCode'] !== null) {
                $codes['c'.$change['cvCode']] = $change['cvCode'];
            }
            if ($change['mappingId'] !== null) {
                $closingIds[] = $change['mappingId'];
            }
        }

        $cvIds = $this->registerCodes($connection, $codes, $context);
        $attributes = $this->audit->updateAttributes($context, ['ToVersionId' => $versionId]);
        foreach (array_chunk($closingIds, AuditService::MAX_BINDINGS - count($attributes)) as $ids) {
            $closed = $connection->table('dbo.CvMappings')->whereIntegerInRaw('Id', $ids)
                ->whereNull('ToVersionId')->update($attributes);
            if ($closed !== count($ids)) {
                throw new LogicException('The active CV mapping set changed during publication.');
            }
        }

        $batch = [];
        $batchSize = $this->audit->maxRowsPerInsert(3);
        $audit = $this->audit->insertAttributes($context);
        foreach ($changes as $change) {
            if ($change['cvCode'] === null) {
                continue;
            }

            $batch[] = [
                'ProductNo' => $change['productNo'],
                'CvId' => $cvIds['c'.$change['cvCode']],
                'FromVersionId' => $versionId,
            ] + $audit;
            if (count($batch) === $batchSize) {
                $connection->table('dbo.CvMappings')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $connection->table('dbo.CvMappings')->insert($batch);
        }
    }

    /**
     * @param  array<string, string>  $codes
     * @return array<string, int>
     */
    private function registerCodes(Connection $connection, array $codes, AuditContext $context): array
    {
        $existing = $this->cvIds($connection, array_values($codes));
        $missing = array_diff_key($codes, $existing);
        $audit = $this->audit->insertAttributes($context);
        foreach (array_chunk($missing, $this->audit->maxRowsPerInsert(1)) as $batch) {
            $connection->table('dbo.MasterCvs')->insert(array_map(
                fn (string $code): array => ['CvCode' => $code] + $audit, $batch,
            ));
        }

        return $existing + $this->cvIds($connection, array_values($missing));
    }

    /**
     * @param  list<string>  $codes
     * @return array<string, int>
     */
    private function cvIds(Connection $connection, array $codes): array
    {
        $ids = [];
        foreach (array_chunk($codes, self::MATCH_BATCH_SIZE) as $batch) {
            $matches = $connection->select(<<<'SQL'
                SELECT c.Id, c.CvCode
                FROM OPENJSON(CAST(? AS nvarchar(max))) AS incoming
                INNER JOIN dbo.MasterCvs AS c
                    ON c.CvCode = CONVERT(varchar(50), incoming.[value] COLLATE Latin1_General_100_BIN2_UTF8)
                SQL, [json_encode($batch, JSON_THROW_ON_ERROR)], false);
            foreach ($matches as $match) {
                $ids['c'.$match->CvCode] = (int) $match->Id;
            }
        }

        return $ids;
    }
}
