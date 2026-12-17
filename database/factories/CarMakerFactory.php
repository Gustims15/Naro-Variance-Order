<?php

namespace Database\Factories;

use App\Models\CarMaker;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CarMaker> */
class CarMakerFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CarMakerName' => 'BF '.fake()->unique()->numerify('############'),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
