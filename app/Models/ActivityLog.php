<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\ActivityLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use HasBusinessColumns;

    /** @use HasFactory<ActivityLogFactory> */
    use HasFactory;

    protected $table = 'dbo.ActivityLogs';

    protected function isAppendOnly(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'Role' => UserRole::class,
            'UserId' => 'integer',
            'ReferenceId' => 'integer',
            'OldValues' => 'array',
            'NewValues' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'UserId', 'Id');
    }
}
