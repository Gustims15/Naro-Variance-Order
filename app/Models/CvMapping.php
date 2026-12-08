<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use App\Support\Cv\CvIdentifier;
use Database\Factories\CvMappingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CvMapping extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<CvMappingFactory> */
    use HasFactory;

    protected $table = 'dbo.CvMappings';

    protected $fillable = ['ProductNo'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'CvId' => 'integer',
            'FromVersionId' => 'integer',
            'ToVersionId' => 'integer',
        ];
    }

    protected function productNo(): Attribute
    {
        return Attribute::make(set: CvIdentifier::productNo(...));
    }

    /** @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeAtVersion(Builder $query, int $versionNumber): Builder
    {
        return $query->whereHas('fromVersion', fn (Builder $from): Builder => $from->where('VersionNumber', '<=', $versionNumber))
            ->where(fn (Builder $range): Builder => $range->whereNull('ToVersionId')
                ->orWhereHas('toVersion', fn (Builder $to): Builder => $to->where('VersionNumber', '>', $versionNumber)));
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeExplicitlyInactive(Builder $query): Builder
    {
        return $query->whereHas('toVersion', fn (Builder $closed): Builder => $closed->where('SourceType', 'DEACTIVATION'))
            ->whereNotExists(fn (QueryBuilder $deleted): QueryBuilder => $deleted->selectRaw('1')
                ->from('dbo.CvMappingDeletions')->whereColumn('MappingId', 'dbo.CvMappings.Id'))
            ->whereNotExists(fn (QueryBuilder $newer): QueryBuilder => $newer->selectRaw('1')
                ->from('dbo.CvMappings as candidate')
                ->join('dbo.CvVersions as started', 'started.Id', '=', 'candidate.FromVersionId')
                ->join('dbo.CvVersions as original', 'original.Id', '=', 'dbo.CvMappings.FromVersionId')
                ->whereColumn('candidate.ProductNo', 'dbo.CvMappings.ProductNo')
                ->whereColumn('started.VersionNumber', '>', 'original.VersionNumber'));
    }

    /** @return BelongsTo<MasterCv, $this> */
    public function masterCv(): BelongsTo
    {
        return $this->belongsTo(MasterCv::class, 'CvId', 'Id');
    }

    /** @return BelongsTo<CvVersion, $this> */
    public function fromVersion(): BelongsTo
    {
        return $this->belongsTo(CvVersion::class, 'FromVersionId', 'Id');
    }

    /** @return BelongsTo<CvVersion, $this> */
    public function toVersion(): BelongsTo
    {
        return $this->belongsTo(CvVersion::class, 'ToVersionId', 'Id');
    }
}
