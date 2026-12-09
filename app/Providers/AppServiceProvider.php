<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Audit\AuditService;
use App\Support\Auth\AuditedUserProvider;
use App\Support\Queue\FoundationDatabaseQueue;
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AuditService::class);
    }

    public function boot(): void
    {
        Auth::provider('audited-eloquent', function ($app, array $config): AuditedUserProvider {
            return new AuditedUserProvider($app['hash'], $config['model']);
        });

        $this->app['queue']->addConnector('foundation-database', fn () => new class($this->app['db']) extends DatabaseConnector
        {
            public function connect(array $config): FoundationDatabaseQueue
            {
                return new FoundationDatabaseQueue(
                    $this->connections->connection(),
                    $config['table'],
                    $config['queue'],
                    $config['retry_after'],
                    $config['after_commit'],
                );
            }
        });

        Gate::policy(User::class, UserPolicy::class);
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user): bool => $user->IsActive
                && $user->Role instanceof UserRole && $permission->allows($user->Role));
        }
    }
}
