<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use App\Support\Cv\CvIdentifier;
use Database\Factories\SnapshotProductFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapshotProduct extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotProductFactory> */
    use HasFactory;

    protected $table = 'dbo.SnapshotProducts';

    protected function productNo(): Attribute
    {
        return Attribute::make(set: CvIdentifier::productNo(...));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotWorksheetId' => 'integer',
            'SourceRowNumber' => 'integer',
            'OpeningBalance' => 'decimal:3',
            'DuplicateOfProductId' => 'integer',
        ];
    }

    /** @return BelongsTo<SnapshotWorksheet, $this> */
    public function snapshotWorksheet(): BelongsTo
    {
        return $this->belongsTo(SnapshotWorksheet::class, 'SnapshotWorksheetId', 'Id');
    }

    /** @return BelongsTo<self, $this> */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'DuplicateOfProductId', 'Id');
    }

    /** @return HasMany<self, $this> */
    public function duplicates(): HasMany
    {
        return $this->hasMany(self::class, 'DuplicateOfProductId', 'Id');
    }

    /** @return HasMany<SnapshotOrderDetail, $this> */
    public function orderDetails(): HasMany
    {
        return $this->hasMany(SnapshotOrderDetail::class, 'SnapshotProductId', 'Id');
    }

    /** @return HasMany<VarianceResult, $this> */
    public function previousVarianceResults(): HasMany
    {
        return $this->hasMany(VarianceResult::class, 'PreviousProductId', 'Id');
    }

    /** @return HasMany<VarianceResult, $this> */
    public function latestVarianceResults(): HasMany
    {
        return $this->hasMany(VarianceResult::class, 'LatestProductId', 'Id');
    }
}
