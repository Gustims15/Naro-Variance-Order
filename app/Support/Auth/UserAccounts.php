<?php

namespace App\Support\Auth;

use App\Enums\ActivityEvent;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class UserAccounts
{
    public function __construct(private readonly AuditService $audit) {}

    /** @param array{username: string, nik: string, full_name: string, password: string} $input */
    public function bootstrap(AuditContext $context, #[SensitiveParameter] array $input): User
    {
        return $this->write(function () use ($context, $input): User {
            if (User::query()->exists()) {
                throw ValidationException::withMessages(['account' => 'Provisioning awal hanya tersedia saat tabel pengguna kosong.']);
            }

            return $this->audit->runWithContext($context, fn (): User => $this->insert($input, UserRole::SuperAdmin, true));
        });
    }

    /** @param array{username: string, nik: string, full_name: string, role: string, is_active: bool|int|string, password: string} $input */
    public function create(User $sessionUser, #[SensitiveParameter] array $input): User
    {
        return $this->write(fn (): User => $this->asCurrentActor($sessionUser, function (User $actor) use ($input): User {
            $role = UserRole::from($input['role']);
            Gate::forUser($actor)->authorize('create', [User::class, $role]);

            $user = $this->insert($input, $role, (bool) $input['is_active']);
            $this->audit->record(ActivityEvent::UserCreated, $actor, $user->Id, after: $user->getAttributes());

            return $user;
        }));
    }

    /** @param array{username: string, nik: string, full_name: string, role?: string, is_active: bool|int|string} $input */
    public function update(User $sessionUser, int $id, array $input): void
    {
        $this->write(fn () => $this->asCurrentActor($sessionUser, function (User $actor) use ($id, $input): void {
            $target = User::query()->where('IsDeleted', false)->findOrFail($id);
            Gate::forUser($actor)->authorize('update', $target);
            $role = isset($input['role']) ? UserRole::from($input['role']) : $target->Role;
            $active = (bool) $input['is_active'];

            if ($role !== $target->Role) {
                Gate::forUser($actor)->authorize('changeRole', [$target, $role]);
            }

            $this->ensureAllowedTransition($actor, $target, $role, $active);
            $this->ensureUniqueIdentity($input['username'], $input['nik'], $id);

            $before = $target->getAttributes();
            $target->forceFill($this->identityAttributes($input) + [
                'Role' => $role,
                'IsActive' => $active,
            ])->save();

            $this->recordChanges($actor, $target, $before, ActivityEvent::UserEdited, ActivityEvent::UserRoleChanged, ActivityEvent::UserStatusChanged);
        }));
    }

    public function setActive(User $sessionUser, int $id, bool $active): void
    {
        $this->write(fn () => $this->asCurrentActor($sessionUser, function (User $actor) use ($id, $active): void {
            $target = User::query()->where('IsDeleted', false)->findOrFail($id);
            Gate::forUser($actor)->authorize('update', $target);
            $this->ensureAllowedTransition($actor, $target, $target->Role, $active);
            $before = $target->getAttributes();
            $target->forceFill(['IsActive' => $active])->save();
            $this->recordChanges($actor, $target, $before, ActivityEvent::UserStatusChanged);
        }));
    }

    public function softDelete(User $sessionUser, int $id): void
    {
        $this->write(fn () => $this->asCurrentActor($sessionUser, function (User $actor) use ($id): void {
            $target = User::query()->where('IsDeleted', false)->findOrFail($id);
            Gate::forUser($actor)->authorize('update', $target);
            Gate::forUser($actor)->authorize('deactivate', $target);

            if ($actor->is($target)) {
                throw ValidationException::withMessages(['account' => 'Anda tidak dapat menghapus akun sendiri.']);
            }
            $this->ensureAllowedTransition($actor, $target, $target->Role, false);

            $before = $target->getAttributes();
            if (! $target->forceFill(['IsActive' => false, 'IsDeleted' => true])->save()) {
                throw ValidationException::withMessages(['account' => 'Penghapusan pengguna gagal disimpan.']);
            }
            $this->audit->record(ActivityEvent::UserDeleted, $actor, $target->Id, $before, $target->getAttributes());
        }));
    }

    public function resetPassword(User $sessionUser, int $id, #[SensitiveParameter] string $password): void
    {
        $this->write(fn () => $this->asCurrentActor($sessionUser, function (User $actor) use ($id, $password): void {
            $target = User::query()->where('IsDeleted', false)->findOrFail($id);
            Gate::forUser($actor)->authorize('resetPassword', $target);
            $this->replacePassword($target, $password);
            $this->audit->record(ActivityEvent::UserPasswordChanged, $actor, $target->Id);
        }));
    }

    public function changeOwnPassword(User $sessionUser, #[SensitiveParameter] string $current, #[SensitiveParameter] string $password): User
    {
        return $this->write(fn (): User => $this->asCurrentActor($sessionUser, function (User $actor) use ($current, $password): User {
            Gate::forUser($actor)->authorize('changeOwnPassword', $actor);

            if (! Hash::check($current, $actor->getAuthPassword())) {
                throw ValidationException::withMessages(['current_password' => 'Password saat ini tidak valid.']);
            }

            $this->replacePassword($actor, $password);
            $this->audit->record(ActivityEvent::UserPasswordChanged, $actor, $actor->Id);

            return $actor;
        }));
    }

    /**
     * @template TResult
     *
     * @param  callable(User): TResult  $operation
     * @return TResult
     */
    private function asCurrentActor(User $sessionUser, callable $operation): mixed
    {
        $actor = User::query()->find($sessionUser->Id);
        if ($actor === null || ! $actor->IsActive || $actor->IsDeleted || ! hash_equals($actor->getAuthPassword(), $sessionUser->getAuthPassword())) {
            throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
        }

        return $this->audit->runWithContext(new AuditContext($actor->User), fn () => $operation($actor));
    }

    /** @param array{username: string, nik: string, full_name: string, password: string} $input */
    private function insert(#[SensitiveParameter] array $input, UserRole $role, bool $active): User
    {
        $this->ensureUniqueIdentity($input['username'], $input['nik']);

        $user = new User;
        $user->forceFill($this->identityAttributes($input) + [
            'Role' => $role,
            'IsActive' => $active,
            'IsDeleted' => false,
            'Password' => Hash::make($input['password']),
        ])->save();

        return $user;
    }

    /**
     * @param  array{username: string, nik: string, full_name: string}  $input
     * @return array{User: string, Nik: string, FullName: string}
     */
    private function identityAttributes(array $input): array
    {
        return ['User' => $input['username'], 'Nik' => $input['nik'], 'FullName' => $input['full_name']];
    }

    private function ensureUniqueIdentity(string $username, string $nik, ?int $except = null): void
    {
        $query = User::query()->when($except !== null, fn ($query) => $query->where('Id', '<>', $except));
        if ((clone $query)->where('User', $username)->exists()) {
            throw ValidationException::withMessages(['username' => 'Username sudah digunakan.']);
        }
        if ($query->where('Nik', $nik)->exists()) {
            throw ValidationException::withMessages(['nik' => 'NIK sudah digunakan.']);
        }
    }

    private function ensureAllowedTransition(User $actor, User $target, UserRole $role, bool $active): void
    {
        if ($target->IsActive && ! $active) {
            Gate::forUser($actor)->authorize('deactivate', $target);
        }

        if (! $active && $actor->is($target)) {
            throw ValidationException::withMessages(['is_active' => 'Anda tidak dapat menonaktifkan akun sendiri.']);
        }

        if ($target->IsActive && $target->Role === UserRole::SuperAdmin && (! $active || $role !== UserRole::SuperAdmin)
            && ! User::query()->where('Role', UserRole::SuperAdmin->value)->where('IsActive', true)->where('IsDeleted', false)->where('Id', '<>', $target->Id)->exists()) {
            throw ValidationException::withMessages([
                $active ? 'role' : 'is_active' => 'Minimal satu akun Super Admin harus tetap aktif.',
            ]);
        }
    }

    /** @param array<string, mixed> $before */
    private function recordChanges(User $actor, User $target, array $before, ActivityEvent ...$events): void
    {
        foreach ($events as $event) {
            $changed = array_intersect_key($target->getChanges(), array_flip($event->fields()));
            if ($event === ActivityEvent::UserEdited && array_key_exists('Nik', $target->getChanges())) {
                $changed['NikChanged'] = true;
            }
            if ($changed !== []) {
                $this->audit->record($event, $actor, $target->Id, array_intersect_key($before, $changed), $changed);
            }
        }
    }

    private function replacePassword(User $target, #[SensitiveParameter] string $password): void
    {
        $target->forceFill(['Password' => Hash::make($password)])->save();
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    private function write(callable $operation): mixed
    {
        $connection = (new User)->getConnection();

        try {
            return $connection->transaction(function () use ($connection, $operation): mixed {
                $status = $connection->scalar(<<<'SQL'
                    SET NOCOUNT ON;
                    DECLARE @result int;
                    EXEC @result = sys.sp_getapplock
                        @Resource = N'NoraPpc.UserAccounts',
                        @LockMode = 'Exclusive',
                        @LockOwner = 'Transaction',
                        @LockTimeout = 5000;
                    SELECT @result;
                    SQL, [], false);

                if (! is_numeric($status) || (int) $status < 0) {
                    throw ValidationException::withMessages(['account' => 'Akun sedang diperbarui. Silakan coba kembali.']);
                }

                return $operation();
            });
        } catch (UniqueConstraintViolationException $exception) {
            $nik = str_contains($exception->getMessage(), 'UX_Users_Nik');
            throw ValidationException::withMessages($nik
                ? ['nik' => 'NIK sudah digunakan.']
                : ['username' => 'Username sudah digunakan.']);
        } catch (QueryException) {
            throw ValidationException::withMessages(['account' => 'Perubahan akun gagal disimpan. Silakan coba kembali.']);
        }
    }
}
