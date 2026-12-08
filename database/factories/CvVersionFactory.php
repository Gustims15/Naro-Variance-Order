<?php

namespace Database\Factories;

use App\Models\CvVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

class CvVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'VersionNumber' => function (): int {
                return (int) CvVersion::query()->max('VersionNumber') + 1;
            },
            'PreviousVersionId' => fn (): ?int => CvVersion::query()->orderByDesc('VersionNumber')->value('Id'),
            'SourceType' => 'MANUAL',
            'TotalInputProducts' => 0,
            'TotalNewMappings' => 0,
            'TotalChangedMappings' => 0,
            'TotalUnchangedMappings' => 0,
            'TotalDeactivatedMappings' => 0,
            'TotalActiveMappings' => 0,
        ];
    }
}
