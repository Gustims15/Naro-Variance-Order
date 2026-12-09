<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapshotVersion extends Model
{
    use HasBusinessColumns;
    use HasFactory;

    protected $table = 'dbo.SnapshotVersions';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotId' => 'integer',
            'CvVersionId' => 'integer',
            'ImportBatchId' => 'integer',
            'CustomerId' => 'integer',
            'VersionNumber' => 'integer',
            'ReceivedDate' => 'immutable_date',
            'ActualUntilDate' => 'immutable_date',
            'IsActive' => 'boolean',
            'IsDeleted' => 'boolean',
            'DeletedAt' => 'immutable_datetime',
            'DeletedBy' => 'integer',
        ];
    }

    /** @return BelongsTo<CvVersion, $this> */
    public function cvVersion(): BelongsTo
    {
        return $this->belongsTo(CvVersion::class, 'CvVersionId', 'Id');
    }

    /** @return HasMany<SnapshotCvBindingChange, $this> */
    public function cvBindingChanges(): HasMany
    {
        return $this->hasMany(SnapshotCvBindingChange::class, 'SnapshotVersionId', 'Id');
    }

    /** @return BelongsTo<Snapshot, $this> */
    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(Snapshot::class, 'SnapshotId', 'Id');
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'ImportBatchId', 'Id');
    }

    /** @return HasMany<SnapshotWorksheet, $this> */
    public function worksheets(): HasMany
    {
        return $this->hasMany(SnapshotWorksheet::class, 'SnapshotVersionId', 'Id');
    }

    /** @return BelongsTo<User, $this> */
    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'DeletedBy', 'Id');
    }

    public function scopeNotDeleted(Builder $query): void
    {
        $query->where('IsDeleted', false);
    }

    public function scopeActiveOperational(Builder $query): void
    {
        $query->where('IsDeleted', false)->where('IsActive', true);
    }

    /** @return HasMany<VarianceRun, $this> */
    public function previousVarianceRuns(): HasMany
    {
        return $this->hasMany(VarianceRun::class, 'PreviousVersionId', 'Id');
    }

    /** @return HasMany<VarianceRun, $this> */
    public function latestVarianceRuns(): HasMany
    {
        return $this->hasMany(VarianceRun::class, 'LatestVersionId', 'Id');
    }
}
