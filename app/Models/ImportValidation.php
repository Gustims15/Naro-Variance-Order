<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportValidation extends Model
{
    use HasBusinessColumns;
    use HasFactory;

    protected $table = 'dbo.ImportValidations';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'ImportBatchId' => 'integer',
            'RowNumber' => 'integer',
            'ColumnNumber' => 'integer',
        ];
    }

    /** @param Builder<self> $query */
    public function scopeOrderData(Builder $query): Builder
    {
        // Exclude CV-only warnings persisted by earlier releases without rewriting their history.
        return $query->where(fn (Builder $issue): Builder => $issue
            ->where('Severity', '<>', 'WARNING')
            ->orWhereNotIn('ValidationCode', ['CV_NOT_FOUND', 'HISTORICAL_BINDING']));
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'ImportBatchId', 'Id');
    }
}
