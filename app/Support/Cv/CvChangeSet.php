<?php

namespace App\Support\Cv;

use App\Enums\CvOperation;
use InvalidArgumentException;

final readonly class CvChangeSet
{
    /**
     * @param  list<CvInputRow>  $rows
     * @param  list<CvIssue>  $warnings
     * @param  list<CvIssue>  $errors
     */
    private function __construct(
        public CvOperation $operation,
        public array $rows,
        public int $inputRows,
        public int $duplicates,
        public array $warnings = [],
        public array $errors = [],
        public ?string $originalFileName = null,
        public ?string $fileHash = null,
        public ?string $reason = null,
    ) {}

    /**
     * @param  list<CvInputRow>  $rows
     * @param  list<CvIssue>  $warnings
     * @param  list<CvIssue>  $errors
     */
    public static function workbook(
        array $rows,
        int $inputRows,
        int $duplicates,
        array $warnings,
        array $errors,
        string $originalFileName,
        string $fileHash,
    ): self {
        if ($duplicates < 0 || $inputRows < count($rows) + $duplicates
            || preg_match('/\A[0-9a-f]{64}\z/', $fileHash) !== 1) {
            throw new InvalidArgumentException('Invalid workbook change set metadata.');
        }

        $products = [];
        foreach ($rows as ['productNo' => $productNo, 'cvCode' => $cvCode]) {
            $key = 'p'.$productNo;
            if (isset($products[$key]) || $productNo !== CvIdentifier::productNo($productNo)
                || $cvCode === null || $cvCode !== CvIdentifier::cvCode($cvCode)) {
                throw new InvalidArgumentException('Workbook change sets must contain unique, normalized identifiers.');
            }
            $products[$key] = true;
        }

        return new self(CvOperation::Import, $rows, $inputRows, $duplicates, $warnings, $errors, $originalFileName, $fileHash);
    }

    public static function manual(CvOperation $operation, string $productNo, ?string $cvCode, ?string $reason = null): self
    {
        if ($operation === CvOperation::Import) {
            throw new InvalidArgumentException('Use the workbook reader for a CV import.');
        }

        if ($operation === CvOperation::Deactivation ? $cvCode !== null : $cvCode === null) {
            throw new InvalidArgumentException('A CV code is required for a mapping and must be omitted for deactivation.');
        }

        return new self(
            $operation,
            [['productNo' => CvIdentifier::productNo($productNo), 'cvCode' => $cvCode === null ? null : CvIdentifier::cvCode($cvCode)]],
            1,
            0,
            reason: self::validateReason($reason, in_array($operation, [CvOperation::Deactivation, CvOperation::Correction], true)),
        );
    }

    public static function validateReason(?string $reason, bool $required): ?string
    {
        if ($reason === null && ! $required) {
            return null;
        }

        if ($reason === null || ! mb_check_encoding($reason, 'UTF-8') || preg_match('/\p{Cc}/u', $reason) !== 0) {
            throw new InvalidArgumentException('Change reason must be nonblank UTF-8 text without control characters.');
        }

        $reason = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $reason);
        if ($reason === null || $reason === '' || strlen($reason) > 500) {
            throw new InvalidArgumentException('Change reason must contain 1 to 500 bytes.');
        }

        return $reason;
    }
}
