<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\ImportValidationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportValidation extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<ImportValidationFactory> */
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

    /** @return BelongsTo<ImportBatch, $this> */
    public function importBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'ImportBatchId', 'Id');
    }
}
