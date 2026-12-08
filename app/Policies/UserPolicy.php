<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(Permission::ManageUsers->value);
    }

    public function view(User $actor, User $target): bool
    {
        return $this->update($actor, $target);
    }

    public function create(User $actor, UserRole $role = UserRole::Staff): bool
    {
        return $this->viewAny($actor)
            && ($role === UserRole::Staff || $actor->can(Permission::ChangeUserRoles->value));
    }

    public function update(User $actor, User $target): bool
    {
        return $this->viewAny($actor)
            && ($target->Role === UserRole::Staff || $actor->can(Permission::ChangeUserRoles->value));
    }

    public function deactivate(User $actor, User $target): bool
    {
        return $this->update($actor, $target);
    }

    public function resetPassword(User $actor, User $target): bool
    {
        return ! $actor->is($target) && $this->update($actor, $target);
    }

    public function changeRole(User $actor, User $target, UserRole $role): bool
    {
        return $actor->can(Permission::ChangeUserRoles->value)
            && $this->update($actor, $target)
            && $this->create($actor, $role);
    }

    public function viewProfile(User $actor, User $target): bool
    {
        return $actor->IsActive && $actor->exists && $target->exists && $actor->is($target);
    }

    public function changeOwnPassword(User $actor, User $target): bool
    {
        return $this->viewProfile($actor, $target);
    }
}
