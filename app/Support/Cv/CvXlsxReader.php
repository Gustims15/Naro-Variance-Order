<?php

namespace App\Support\Cv;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use SimpleXMLElement;
use ZipArchive;

final class CvXlsxReader extends Xlsx
{
    // XLSM uses the XLSX reader. Import worksheet data without loading VBA payloads.
    protected function getFromZipArchive(ZipArchive $archive, string $fileName = ''): string
    {
        if (in_array(strtolower(ltrim($fileName, '/')), ['xl/vbaproject.bin', 'xl/vbaprojectsignature.bin'], true)) {
            return '';
        }

        return parent::getFromZipArchive($archive, $fileName);
    }

    /** @var array<string, string> */
    public array $identifierErrors = [];

    /** @var array<string, int|float|string> */
    public array $formulaResults = [];

    protected function loadSheetData(
        ?SimpleXMLElement $xmlSheetNS,
        string $filename,
        string $dir,
        array $richData,
        Worksheet $docSheet,
        array $sharedStrings,
        array $styles,
        array $extraParameters = [],
    ): void {
        $rowIndex = 1;
        foreach ($xmlSheetNS?->sheetData->row ?? [] as $row) {
            $columnIndex = 1;
            foreach ($row->c as $cell) {
                $attributes = self::getAttributes($cell);
                $address = (string) $attributes['r'];
                if ($address === '') {
                    $address = Coordinate::stringFromColumnIndex($columnIndex).$rowIndex;
                }
                $columnIndex++;
                $type = (string) $attributes['t'];
                if (! isset($cell->f) && ! in_array($type, ['', DataType::TYPE_NUMERIC, DataType::TYPE_ISO_DATE], true)) {
                    continue;
                }
                [$column, $number] = Coordinate::coordinateFromString($address);
                if (! $this->getReadFilter()->readCell($column, (int) $number, $docSheet->getTitle())) {
                    continue;
                }

                if (isset($cell->f)) {
                    $this->readFormulaResult($cell, $column.$number, $type, $sharedStrings);
                }
                $message = match (true) {
                    $type === DataType::TYPE_ISO_DATE => 'Tanggal atau waktu tidak dapat diimpor. Masukkan identifier asli sebagai teks.',
                    ! isset($cell->f) && $this->roundsToInteger((string) $cell->v) => CvIdentifier::precisionMessage(),
                    default => null,
                };
                if ($message !== null) {
                    $this->identifierErrors[$column.$number] = $message;
                    if ($type === DataType::TYPE_ISO_DATE) {
                        $attributes['t'] = DataType::TYPE_ERROR;
                        $cell->v = '#VALUE!';
                    }
                }
            }
            $rowIndex++;
        }

        parent::loadSheetData($xmlSheetNS, $filename, $dir, $richData, $docSheet, $sharedStrings, $styles, $extraParameters);
    }

    /** @param array<int, mixed> $sharedStrings */
    private function readFormulaResult(SimpleXMLElement $cell, string $address, string $type, array $sharedStrings): void
    {
        $raw = (string) $cell->v;
        $value = match ($type) {
            '', DataType::TYPE_NUMERIC => is_numeric($raw) ? $raw + 0 : null,
            DataType::TYPE_STRING2 => StringHelper::controlCharacterOOXML2PHP($raw),
            DataType::TYPE_STRING => ctype_digit($raw) ? ($sharedStrings[(int) $raw] ?? null) : null,
            default => null,
        };
        if ($value instanceof RichText) {
            $value = $value->getPlainText();
        }

        $error = match (true) {
            $type === DataType::TYPE_ERROR => CvIdentifier::FORMULA_ERROR,
            $raw === '' || $value === '' => CvIdentifier::FORMULA_EMPTY,
            $value === null => CvIdentifier::FORMULA_AMBIGUOUS,
            (is_float($value) || is_int($value)) && $this->roundsToInteger($raw) => CvIdentifier::precisionMessage(),
            default => null,
        };
        if ($error !== null) {
            $this->identifierErrors[$address] = $error;
            if ($type === DataType::TYPE_STRING && $value === null) {
                self::getAttributes($cell)['t'] = DataType::TYPE_ERROR;
                $cell->v = '#VALUE!';
            }

            return;
        }

        $this->formulaResults[$address] = $value;
    }

    private function roundsToInteger(string $raw): bool
    {
        if (strpbrk($raw, '.eE') === false || ! is_numeric($raw)) {
            return false;
        }
        $number = (float) $raw;
        if (! is_finite($number) || floor($number) !== $number) {
            return false;
        }

        preg_match('/\A[+-]?(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?\z/', trim($raw), $parts);
        $fraction = $parts[2] ?? '';
        $digits = ltrim($parts[1].$fraction, '0');
        if ($digits === '') {
            return false;
        }
        $significantDigits = rtrim($digits, '0');
        $trailingZeros = strlen($digits) - strlen($significantDigits);

        return (int) ($parts[3] ?? 0) < strlen($fraction) - $trailingZeros;
    }
}
