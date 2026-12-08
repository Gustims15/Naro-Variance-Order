<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use SensitiveParameter;

class AuditedUserProvider extends EloquentUserProvider
{
    /** @param array<string, mixed> $credentials */
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        $hash = $user->getAuthPassword();

        return is_string($hash) && password_get_info($hash)['algoName'] === 'bcrypt'
            && parent::validateCredentials($user, $credentials);
    }

    /** @param array<string, mixed> $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $force && ! $this->hasher->needsRehash($user->getAuthPassword())) {
            return;
        }

        if (! $user instanceof User) {
            throw new LogicException('The web provider requires the NORA-PPC User model.');
        }

        app(AuditService::class)->runWithContext(new AuditContext($user->User),
            fn () => parent::rehashPasswordIfRequired($user, $credentials, $force));
    }
}
