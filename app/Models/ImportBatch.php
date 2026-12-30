<?php

namespace App\Models;

use App\Enums\Permission;
use App\Models\Concerns\HasBusinessColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImportBatch extends Model
{
    use HasBusinessColumns;
    use HasFactory;

    protected $table = 'dbo.ImportBatches';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'CarMakerId' => 'integer',
            'UserId' => 'integer',
            'FileSize' => 'integer',
            'TargetSnapshotId' => 'integer',
            'SnapshotDate' => 'immutable_date',
            'ActualUntilDate' => 'immutable_date',
            'TotalWorksheets' => 'integer',
            'TotalCarModels' => 'integer',
            'TotalProducts' => 'integer',
            'TotalErrors' => 'integer',
            'TotalWarnings' => 'integer',
            'WarningsConfirmedAt' => 'immutable_datetime',
            'StartedAt' => 'immutable_datetime',
            'CompletedAt' => 'immutable_datetime',
            'ExpiredAt' => 'immutable_datetime',
            'IsDeleted' => 'boolean',
            'DeletedAt' => 'immutable_datetime',
            'DeletedBy' => 'integer',
        ];
    }

    /** @return BelongsTo<CarMaker, $this> */
    public function carmaker(): BelongsTo
    {
        return $this->belongsTo(CarMaker::class, 'CarMakerId', 'Id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'UserId', 'Id');
    }

    /** @return BelongsTo<User, $this> */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'DeletedBy', 'Id');
    }

    /** @return BelongsTo<Snapshot, $this> */
    public function targetSnapshot(): BelongsTo
    {
        return $this->belongsTo(Snapshot::class, 'TargetSnapshotId', 'Id');
    }

    /** @return HasMany<ImportValidation, $this> */
    public function validations(): HasMany
    {
        return $this->hasMany(ImportValidation::class, 'ImportBatchId', 'Id');
    }

    /** @return HasOne<SnapshotVersion, $this> */
    public function snapshotVersion(): HasOne
    {
        return $this->hasOne(SnapshotVersion::class, 'ImportBatchId', 'Id');
    }

    public function scopeNotDeleted(Builder $query): void
    {
        $query->where('IsDeleted', false);
    }

    public function scopeVisibleInHistory(Builder $query): void
    {
        $now = now('Asia/Jakarta');

        $query->notDeleted()
            ->whereNotIn('Status', ['CANCELLED', 'EXPIRED'])
            ->where(function (Builder $q) use ($now): void {
                $q->where('Status', '!=', 'READY')
                    ->orWhereNull('ExpiredAt')
                    ->orWhere('ExpiredAt', '>', $now);
            });
    }

    /** @return array<string, string> */
    public static function statusFilterOptions(): array
    {
        return [
            'PROCESSING' => 'Diproses',
            'READY' => 'Menunggu Konfirmasi',
            'COMPLETED' => 'Berhasil',
            'FAILED' => 'Gagal',
        ];
    }

    public function isExpiredDraft(): bool
    {
        return $this->Status === 'READY' && $this->ExpiredAt !== null && $this->ExpiredAt->isPast();
    }

    public function isReadyDraft(): bool
    {
        return ! $this->IsDeleted && $this->Status === 'READY' && $this->TotalErrors === 0 && ! $this->isExpiredDraft();
    }

    public function isProcessingStatus(): bool
    {
        return $this->statusKey() === 'processing';
    }

    public function isDeletable(): bool
    {
        if ($this->IsDeleted) {
            return false;
        }

        return $this->isReadyDraft() || in_array($this->Status, ['FAILED', 'COMPLETED'], true);
    }

    public function canBeDeletedBy(User $actor): bool
    {
        if (! $actor->can(Permission::ImportOrders->value) || ! $this->isDeletable() || $this->UserId !== $actor->Id) {
            return false;
        }

        if ($this->Status === 'COMPLETED') {
            return $actor->can(Permission::DeleteCompletedOrders->value);
        }

        return true;
    }

    public function isPollingStatus(): bool
    {
        return ! $this->IsDeleted && $this->isProcessingStatus();
    }

    public function statusKey(): string
    {
        if ($this->isExpiredDraft()) {
            return 'expired';
        }

        return match ($this->Status) {
            'QUEUED', 'PENDING', 'PROCESSING', 'COMMITTING' => 'processing',
            'READY' => 'ready',
            'COMPLETED' => 'completed',
            'FAILED' => 'failed',
            'CANCELLED' => 'cancelled',
            'EXPIRED' => 'expired',
            default => 'processing',
        };
    }

    public function statusLabel(): string
    {
        return match ($this->statusKey()) {
            'processing' => 'Diproses',
            'ready' => 'Menunggu Konfirmasi',
            'completed' => 'Berhasil',
            'failed' => 'Gagal',
            'cancelled' => 'Dibatalkan',
            'expired' => 'Kedaluwarsa',
        };
    }
}
