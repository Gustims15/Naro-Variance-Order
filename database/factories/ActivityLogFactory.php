<?php

namespace Database\Factories;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ActivityLog> */
class ActivityLogFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'UserId' => User::factory(),
            'User' => fn (array $attributes): string => User::query()->findOrFail($attributes['UserId'])->User,
            'Module' => 'TEST',
            'Action' => 'TEST',
            'Description' => fake()->sentence(),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
