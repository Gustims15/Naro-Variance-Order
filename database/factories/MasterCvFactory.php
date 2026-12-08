<?php

namespace Database\Factories;

use App\Models\MasterCv;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MasterCv> */
class MasterCvFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CvCode' => fake()->unique()->numerify('00######'),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
