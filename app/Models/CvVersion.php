<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\CvVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CvVersion extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<CvVersionFactory> */
    use HasFactory;

    protected $table = 'dbo.CvVersions';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'VersionNumber' => 'integer',
            'PreviousVersionId' => 'integer',
            'TotalInputProducts' => 'integer',
            'TotalNewMappings' => 'integer',
            'TotalChangedMappings' => 'integer',
            'TotalUnchangedMappings' => 'integer',
            'TotalDeactivatedMappings' => 'integer',
            'TotalActiveMappings' => 'integer',
        ];
    }

    protected function isAppendOnly(): bool
    {
        return true;
    }

    /** @return BelongsTo<self, $this> */
    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'PreviousVersionId', 'Id');
    }

    /** @return HasMany<CvMapping, $this> */
    public function openedMappings(): HasMany
    {
        return $this->hasMany(CvMapping::class, 'FromVersionId', 'Id');
    }

    /** @return HasMany<CvMapping, $this> */
    public function closedMappings(): HasMany
    {
        return $this->hasMany(CvMapping::class, 'ToVersionId', 'Id');
    }

    /** @return HasMany<SnapshotVersion, $this> */
    public function snapshotVersions(): HasMany
    {
        return $this->hasMany(SnapshotVersion::class, 'CvVersionId', 'Id');
    }
}
