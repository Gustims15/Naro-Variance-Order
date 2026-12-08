<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\SnapshotWorksheetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SnapshotWorksheet extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotWorksheetFactory> */
    use HasFactory;

    protected $table = 'dbo.SnapshotWorksheets';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotVersionId' => 'integer',
            'CarModelId' => 'integer',
            'WorksheetOrder' => 'integer',
        ];
    }

    /** @return BelongsTo<SnapshotVersion, $this> */
    public function snapshotVersion(): BelongsTo
    {
        return $this->belongsTo(SnapshotVersion::class, 'SnapshotVersionId', 'Id');
    }

    /** @return BelongsTo<CarModel, $this> */
    public function carModel(): BelongsTo
    {
        return $this->belongsTo(CarModel::class, 'CarModelId', 'Id');
    }

    /** @return HasMany<SnapshotProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(SnapshotProduct::class, 'SnapshotWorksheetId', 'Id');
    }

    /** @return HasMany<SnapshotPeriod, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(SnapshotPeriod::class, 'SnapshotWorksheetId', 'Id');
    }
}
