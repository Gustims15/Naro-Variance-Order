<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\CarModelFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CarModel extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<CarModelFactory> */
    use HasFactory;

    protected $table = 'dbo.CarModels';

    protected $fillable = ['CarModelName'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'CustomerId' => 'integer',
        ];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'CustomerId', 'Id');
    }

    /** @return HasMany<SnapshotWorksheet, $this> */
    public function snapshotWorksheets(): HasMany
    {
        return $this->hasMany(SnapshotWorksheet::class, 'CarModelId', 'Id');
    }
}
