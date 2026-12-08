<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\VarianceDetailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VarianceDetail extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<VarianceDetailFactory> */
    use HasFactory;

    protected $table = 'dbo.VarianceDetails';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'VarianceResultId' => 'integer',
            'SrIssueDate' => 'immutable_date',
            'PreviousOrderDetailId' => 'integer',
            'LatestOrderDetailId' => 'integer',
            'VarianceQty' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<VarianceResult, $this> */
    public function varianceResult(): BelongsTo
    {
        return $this->belongsTo(VarianceResult::class, 'VarianceResultId', 'Id');
    }

    /** @return BelongsTo<SnapshotOrderDetail, $this> */
    public function previousOrderDetail(): BelongsTo
    {
        return $this->belongsTo(SnapshotOrderDetail::class, 'PreviousOrderDetailId', 'Id');
    }

    /** @return BelongsTo<SnapshotOrderDetail, $this> */
    public function latestOrderDetail(): BelongsTo
    {
        return $this->belongsTo(SnapshotOrderDetail::class, 'LatestOrderDetailId', 'Id');
    }
}
