<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use App\Support\Cv\CvIdentifier;
use Database\Factories\MasterCvFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MasterCv extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<MasterCvFactory> */
    use HasFactory;

    protected $table = 'dbo.MasterCvs';

    protected $fillable = ['CvCode'];

    protected function cvCode(): Attribute
    {
        return Attribute::make(set: CvIdentifier::cvCode(...));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'IsActive' => 'boolean',
        ];
    }

    /** @return HasMany<CvMapping, $this> */
    public function cvMappings(): HasMany
    {
        return $this->hasMany(CvMapping::class, 'CvId', 'Id');
    }
}
