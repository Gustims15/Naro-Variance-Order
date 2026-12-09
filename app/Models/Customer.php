<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use HasBusinessColumns;
    use HasFactory;

    protected $table = 'dbo.Customers';

    protected $fillable = ['CustomerName'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'IsActive' => 'boolean',
            'IsDeleted' => 'boolean',
        ];
    }

    /** @param Builder<Customer> $query */
    public function scopeNotDeleted(Builder $query): void
    {
        $query->where('IsDeleted', false);
    }

    /** @param Builder<Customer> $query */
    public function scopeAvailableForReporting(Builder $query): void
    {
        $query->where(function (Builder $customers): void {
            $customers->where('IsActive', true)->orWhereHas(
                'snapshots.versions',
                static fn (Builder $versions): Builder => $versions->where('IsDeleted', false),
            );
        });
    }

    /** @return HasMany<CarModel, $this> */
    public function carModels(): HasMany
    {
        return $this->hasMany(CarModel::class, 'CustomerId', 'Id');
    }

    /** @return HasMany<ImportBatch, $this> */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'CustomerId', 'Id');
    }

    /** @return HasMany<Snapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class, 'CustomerId', 'Id');
    }

    /** @return HasMany<ExportRequest, $this> */
    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'CustomerId', 'Id');
    }
}
