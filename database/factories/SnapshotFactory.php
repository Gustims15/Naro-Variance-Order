<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Snapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Snapshot> */
class SnapshotFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CustomerId' => Customer::factory(),
            'SnapshotDate' => '2026-01-01',
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
