<?php

namespace App\Models;

use App\Enums\UserRole;
use App\Models\Concerns\HasBusinessColumns;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasBusinessColumns;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $table = 'dbo.Users';

    protected $fillable = ['Nik', 'FullName'];

    protected $hidden = ['Password'];

    protected $authPasswordName = 'Password';

    protected $rememberTokenName = '';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'Role' => UserRole::class,
            'Password' => 'hashed',
            'IsActive' => 'boolean',
        ];
    }

    /** @return HasMany<ActivityLog, $this> */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class, 'UserId', 'Id');
    }

    /** @return HasMany<ImportBatch, $this> */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class, 'UserId', 'Id');
    }

    /** @return HasMany<ExportRequest, $this> */
    public function exportRequests(): HasMany
    {
        return $this->hasMany(ExportRequest::class, 'UserId', 'Id');
    }
}
