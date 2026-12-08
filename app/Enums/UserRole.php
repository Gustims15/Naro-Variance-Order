<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'SuperAdmin';
    case Admin = 'Admin';
    case Staff = 'Staff';

    public function label(): string
    {
        return $this === self::SuperAdmin ? 'Super Admin' : $this->value;
    }
}
