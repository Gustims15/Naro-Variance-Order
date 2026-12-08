<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\SnapshotFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Snapshot extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotFactory> */
    use HasFactory;

    protected $table = 'dbo.Snapshots';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'CustomerId' => 'integer',
            'SnapshotDate' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'CustomerId', 'Id');
    }

    /** @return HasMany<SnapshotVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(SnapshotVersion::class, 'SnapshotId', 'Id');
    }

    /** @return HasMany<ImportBatch, $this> */
    public function targetedByImportBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'TargetSnapshotId', 'Id');
    }
}
