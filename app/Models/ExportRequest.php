<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\ExportRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExportRequest extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<ExportRequestFactory> */
    use HasFactory;

    protected $table = 'dbo.ExportRequests';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'UserId' => 'integer',
            'CustomerId' => 'integer',
            'FilterParameters' => 'array',
            'SourceReferences' => 'array',
            'FileSize' => 'integer',
            'StartedAt' => 'immutable_datetime',
            'CompletedAt' => 'immutable_datetime',
            'ProcessingTimeMs' => 'integer',
            'ExpiredAt' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'UserId', 'Id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'CustomerId', 'Id');
    }
}
