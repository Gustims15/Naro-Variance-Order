<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\SnapshotPeriodFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapshotPeriod extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotPeriodFactory> */
    use HasFactory;

    protected $table = 'dbo.SnapshotPeriods';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotWorksheetId' => 'integer',
            'SrIssueDate' => 'immutable_date',
            'EtdPort' => 'immutable_date',
            'SourceColumnNumber' => 'integer',
            'PeriodOrder' => 'integer',
        ];
    }

    /** @return BelongsTo<SnapshotWorksheet, $this> */
    public function snapshotWorksheet(): BelongsTo
    {
        return $this->belongsTo(SnapshotWorksheet::class, 'SnapshotWorksheetId', 'Id');
    }

    /** @return HasMany<SnapshotOrderDetail, $this> */
    public function orderDetails(): HasMany
    {
        return $this->hasMany(SnapshotOrderDetail::class, 'SnapshotPeriodId', 'Id');
    }
}
