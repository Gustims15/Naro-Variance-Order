<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\VarianceResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VarianceResult extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<VarianceResultFactory> */
    use HasFactory;

    protected $table = 'dbo.VarianceResults';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'VarianceRunId' => 'integer',
            'PreviousProductId' => 'integer',
            'LatestProductId' => 'integer',
            'PreviousTotalQty' => 'decimal:3',
            'LatestTotalQty' => 'decimal:3',
            'TotalIncrease' => 'decimal:3',
            'TotalDecrease' => 'decimal:3',
            'NetVariance' => 'decimal:3',
            'ComparedPeriods' => 'integer',
        ];
    }

    /** @return BelongsTo<VarianceRun, $this> */
    public function varianceRun(): BelongsTo
    {
        return $this->belongsTo(VarianceRun::class, 'VarianceRunId', 'Id');
    }

    /** @return BelongsTo<SnapshotProduct, $this> */
    public function previousProduct(): BelongsTo
    {
        return $this->belongsTo(SnapshotProduct::class, 'PreviousProductId', 'Id');
    }

    /** @return BelongsTo<SnapshotProduct, $this> */
    public function latestProduct(): BelongsTo
    {
        return $this->belongsTo(SnapshotProduct::class, 'LatestProductId', 'Id');
    }

    /** @return HasMany<VarianceDetail, $this> */
    public function details(): HasMany
    {
        return $this->hasMany(VarianceDetail::class, 'VarianceResultId', 'Id');
    }
}
