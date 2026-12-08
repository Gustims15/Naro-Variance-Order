<?php

namespace Database\Factories;

use App\Models\CvMapping;
use App\Models\CvVersion;
use App\Models\MasterCv;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CvMapping> */
class CvMappingFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'CvId' => MasterCv::factory(),
            'FromVersionId' => CvVersion::factory(),
            'ToVersionId' => null,
            'ProductNo' => fake()->unique()->numerify('00########'),
            'RegisterUser' => 'bf-fixture',
        ];
    }
}
