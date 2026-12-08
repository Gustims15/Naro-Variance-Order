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
        public ?int $expectedMappingId = null,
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

    public static function manual(CvOperation $operation, string $productNo, ?string $cvCode, ?string $reason = null, ?int $expectedMappingId = null): self
    {
        if (in_array($operation, [CvOperation::Import, CvOperation::ProductCorrection], true)) {
            throw new InvalidArgumentException('Pilih proses yang sesuai untuk tindakan ini.');
        }

        $closesMapping = in_array($operation, [CvOperation::Deactivation, CvOperation::Delete], true);
        if ($closesMapping ? $cvCode !== null : $cvCode === null) {
            throw new InvalidArgumentException('Isi kode CV untuk mapping, atau kosongkan kode CV saat menonaktifkan mapping.');
        }
        if ($operation === CvOperation::Delete && $expectedMappingId === null) {
            throw new InvalidArgumentException('Pilih mapping yang ingin dihapus.');
        }

        return new self(
            $operation,
            [['productNo' => CvIdentifier::productNo($productNo), 'cvCode' => $cvCode === null ? null : CvIdentifier::cvCode($cvCode)]],
            1,
            0,
            reason: self::validateReason($reason, in_array($operation, [CvOperation::Deactivation, CvOperation::Correction], true)),
            expectedMappingId: $expectedMappingId,
        );
    }

    public static function edit(int $mappingId, string $oldProduct, string $product, string $cvCode): self
    {
        $product = CvIdentifier::productNo($product);

        return $product === $oldProduct
            ? self::manual(CvOperation::Update, $product, $cvCode, expectedMappingId: $mappingId)
            : self::correctProduct($mappingId, $oldProduct, $product, $cvCode, 'Koreksi Product No melalui Edit Data Master CV.');
    }

    public static function correctProduct(int $mappingId, string $oldProduct, string $newProduct, string $cvCode, ?string $reason): self
    {
        $oldProduct = CvIdentifier::productNo($oldProduct);
        $newProduct = CvIdentifier::productNo($newProduct);
        if ($oldProduct === $newProduct) {
            throw new InvalidArgumentException('Masukkan Product No baru yang berbeda dari Product No lama.');
        }

        return new self(
            CvOperation::ProductCorrection,
            [
                ['productNo' => $oldProduct, 'cvCode' => null],
                ['productNo' => $newProduct, 'cvCode' => CvIdentifier::cvCode($cvCode)],
            ],
            2,
            0,
            reason: self::validateReason($reason, required: true),
            expectedMappingId: $mappingId,
        );
    }

    public static function validateReason(?string $reason, bool $required): ?string
    {
        if ($reason === null && ! $required) {
            return null;
        }

        if ($reason === null || ! mb_check_encoding($reason, 'UTF-8') || preg_match('/\p{Cc}/u', $reason) !== 0) {
            throw new InvalidArgumentException('Isi alasan dengan teks UTF-8 yang valid tanpa karakter kontrol seperti tab atau baris baru.');
        }

        $reason = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $reason);
        if ($reason === null || $reason === '' || strlen($reason) > 500) {
            throw new InvalidArgumentException('Isi alasan dengan 1 sampai 500 byte setelah spasi di awal dan akhir dihapus.');
        }

        return $reason;
    }
}
