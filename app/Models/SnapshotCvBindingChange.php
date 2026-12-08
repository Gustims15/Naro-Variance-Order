<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\SnapshotCvBindingChangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SnapshotCvBindingChange extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<SnapshotCvBindingChangeFactory> */
    use HasFactory;

    protected $table = 'dbo.SnapshotCvBindingChanges';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'SnapshotVersionId' => 'integer',
            'PreviousCvVersionId' => 'integer',
            'NewCvVersionId' => 'integer',
        ];
    }

    protected function isAppendOnly(): bool
    {
        return true;
    }

    /** @return BelongsTo<SnapshotVersion, $this> */
    public function snapshotVersion(): BelongsTo
    {
        return $this->belongsTo(SnapshotVersion::class, 'SnapshotVersionId', 'Id');
    }

    /** @return BelongsTo<CvVersion, $this> */
    public function previousCvVersion(): BelongsTo
    {
        return $this->belongsTo(CvVersion::class, 'PreviousCvVersionId', 'Id');
    }

    /** @return BelongsTo<CvVersion, $this> */
    public function newCvVersion(): BelongsTo
    {
        return $this->belongsTo(CvVersion::class, 'NewCvVersionId', 'Id');
    }
}
