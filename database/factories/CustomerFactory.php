<?php

namespace Database\Factories;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CustomerName' => 'BF '.fake()->unique()->numerify('############'),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
