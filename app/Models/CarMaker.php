<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CarMaker extends Model
{
    use HasBusinessColumns;
    use HasFactory;

    protected $table = 'dbo.CarMakers';

    protected $fillable = ['CarMakerName'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'IsActive' => 'boolean',
            'IsDeleted' => 'boolean',
        ];
    }

    /** @param Builder<CarMaker> $query */
    public function scopeNotDeleted(Builder $query): void
    {
        $query->where('IsDeleted', false);
    }

    /** @param Builder<CarMaker> $query */
    public function scopeAvailableForReporting(Builder $query): void
    {
        $query->where(function (Builder $carmakers): void {
            $carmakers->where('IsActive', true)->orWhereHas(
                'snapshots.versions',
                static fn (Builder $versions): Builder => $versions->where('IsDeleted', false),
            );
        });
    }

    /** @return HasMany<CarModel, $this> */
    public function carModels(): HasMany
    {
        return $this->hasMany(CarModel::class, 'CarMakerId', 'Id');
    }

    /** @return HasMany<ImportBatch, $this> */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'CarMakerId', 'Id');
    }

    /** @return HasMany<Snapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class, 'CarMakerId', 'Id');
    }

    /** @return HasMany<ExportRequest, $this> */
    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'CarMakerId', 'Id');
    }
}
