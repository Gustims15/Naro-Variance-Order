<?php

namespace App\Support\Cv;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xls;

final class CvXlsReader extends Xls
{
    /** @var array<string, string> */
    public array $identifierErrors = [];

    /** @var array<string, float|string> */
    public array $formulaResults = [];

    protected function readFormula(): void
    {
        $length = self::getUInt2d($this->data, $this->pos + 2);
        $record = $this->readRecordData($this->data, $this->pos + 4, $length);
        $row = self::getUInt2d($record, 0) + 1;
        $column = Coordinate::stringFromColumnIndex(self::getUInt2d($record, 2) + 1);
        $selected = $this->getReadFilter()->readCell($column, $row, $this->phpSheetTitle);

        parent::readFormula();
        if (! $selected) {
            return;
        }

        $address = $column.$row;
        if (substr($record, 12, 2) !== "\xff\xff") {
            $this->formulaResults[$address] = unpack('evalue', $record, 6)['value'];

            return;
        }

        $type = ord($record[6]);
        $value = $type === 0 ? $this->phpSheet->getCell($address)->getOldCalculatedValue() : null;
        if (is_string($value) && $value !== '') {
            $this->formulaResults[$address] = $value;

            return;
        }

        $this->identifierErrors[$address] = match ($type) {
            0, 3 => CvIdentifier::FORMULA_EMPTY,
            2 => CvIdentifier::FORMULA_ERROR,
            default => CvIdentifier::FORMULA_AMBIGUOUS,
        };
    }

    protected function readString(): string
    {
        // A text result requires a following BIFF STRING record.
        if ($this->pos + 4 > $this->dataSize || self::getUInt2d($this->data, $this->pos) !== 0x0207) {
            return '';
        }

        return parent::readString();
    }
}
