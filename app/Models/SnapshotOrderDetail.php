<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\SnapshotOrderDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapshotOrderDetail extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotOrderDetailFactory> */
    use HasFactory;

    protected $table = 'dbo.SnapshotOrderDetails';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotProductId' => 'integer',
            'SnapshotPeriodId' => 'integer',
            'SnapshotWorksheetId' => 'integer',
            'OriginalQty' => 'decimal:3',
            'OriginalCum' => 'decimal:3',
            'CalculatedCum' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<SnapshotProduct, $this> */
    public function snapshotProduct(): BelongsTo
    {
        return $this->belongsTo(SnapshotProduct::class, 'SnapshotProductId', 'Id');
    }

    /** @return BelongsTo<SnapshotPeriod, $this> */
    public function snapshotPeriod(): BelongsTo
    {
        return $this->belongsTo(SnapshotPeriod::class, 'SnapshotPeriodId', 'Id');
    }

    /** @return HasMany<VarianceDetail, $this> */
    public function previousVarianceDetails(): HasMany
    {
        return $this->hasMany(VarianceDetail::class, 'PreviousOrderDetailId', 'Id');
    }

    /** @return HasMany<VarianceDetail, $this> */
    public function latestVarianceDetails(): HasMany
    {
        return $this->hasMany(VarianceDetail::class, 'LatestOrderDetailId', 'Id');
    }
}
