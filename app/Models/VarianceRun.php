<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\VarianceRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VarianceRun extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<VarianceRunFactory> */
    use HasFactory;

    protected $table = 'dbo.VarianceRuns';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'PreviousVersionId' => 'integer',
            'LatestVersionId' => 'integer',
            'ActualUntilDate' => 'immutable_date',
            'IsCurrent' => 'boolean',
            'StartedAt' => 'immutable_datetime',
            'CompletedAt' => 'immutable_datetime',
            'ProcessingTimeMs' => 'integer',
        ];
    }

    /** @return BelongsTo<SnapshotVersion, $this> */
    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(SnapshotVersion::class, 'PreviousVersionId', 'Id');
    }

    /** @return BelongsTo<SnapshotVersion, $this> */
    public function latestVersion(): BelongsTo
    {
        return $this->belongsTo(SnapshotVersion::class, 'LatestVersionId', 'Id');
    }

    /** @return HasMany<VarianceResult, $this> */
    public function results(): HasMany
    {
        return $this->hasMany(VarianceResult::class, 'VarianceRunId', 'Id');
    }
}
