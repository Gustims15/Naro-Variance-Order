<?php

namespace Database\Factories;

use App\Models\CarModel;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CarModel> */
class CarModelFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CustomerId' => Customer::factory(),
            'CarModelName' => fake()->unique()->bothify('Model-####-??'),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
