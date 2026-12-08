<?php

namespace App\Support\Cv;

final readonly class CvPreview
{
    /**
     * @param  list<array{productNo: string, cvCode: ?string, mappingId: ?int}>  $changes
     * @param  array{new: int, changed: int, unchanged: int, deactivated: int}  $counts
     * @param  list<CvIssue>  $warnings
     * @param  list<CvIssue>  $errors
     */
    public function __construct(
        public int $inputRows,
        public int $inputProducts,
        public int $duplicates,
        public ?string $previousCv,
        public array $changes,
        public array $counts,
        public array $warnings,
        public array $errors,
        public string $confirmation,
    ) {}
}
