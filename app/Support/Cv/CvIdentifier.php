<?php

namespace App\Support\Cv;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

final class CvIdentifier
{
    public static function productNo(string $value): string
    {
        return self::normalize($value, 100);
    }

    public static function cvCode(string $value): string
    {
        return self::normalize($value, 50);
    }

    public static function excelText(Cell $cell): string
    {
        $value = $cell->getValue();
        if (! is_string($value) || ! in_array($cell->getDataType(), [
            DataType::TYPE_STRING,
            DataType::TYPE_STRING2,
            DataType::TYPE_INLINE,
        ], true)) {
            throw new InvalidArgumentException('Identifiers must be stored as plain text in Excel.');
        }

        return $value;
    }

    private static function normalize(string $value, int $maxBytes): string
    {
        if (! mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) === 1) {
            throw new InvalidArgumentException('Identifiers must be valid UTF-8 without control characters.');
        }

        $value = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $value);
        if ($value === null || $value === '' || strlen($value) > $maxBytes) {
            throw new InvalidArgumentException("Identifier must contain between 1 and {$maxBytes} bytes after trimming.");
        }

        return $value;
    }
}
