<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected static ?string $password = null;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'User' => 'bf-'.fake()->unique()->numerify('############'),
            'Role' => UserRole::Staff,
            'Password' => self::$password ??= Hash::make(Str::random(40)),
            'Nik' => fake()->unique()->numerify('00##########'),
            'FullName' => fake()->name(),
            'IsActive' => true,
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
