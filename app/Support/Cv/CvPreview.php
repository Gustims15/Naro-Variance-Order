<?php

namespace App\Support\Cv;

final readonly class CvPreview
{
    /**
     * @param  list<CvPlanRow>  $rows
     * @param  array{new: int, changed: int, unchanged: int, deactivated: int}  $counts
     * @param  list<CvIssue>  $warnings
     * @param  list<CvIssue>  $errors
     */
    public function __construct(
        public ?int $versionNumber,
        public int $inputRows,
        public int $inputProducts,
        public int $duplicates,
        public array $rows,
        public array $counts,
        public array $warnings,
        public array $errors,
        public string $confirmation,
    ) {}
}
