<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\ImportBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImportBatch extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<ImportBatchFactory> */
    use HasFactory;

    protected $table = 'dbo.ImportBatches';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'CustomerId' => 'integer',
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
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'CustomerId', 'Id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'UserId', 'Id');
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
}
