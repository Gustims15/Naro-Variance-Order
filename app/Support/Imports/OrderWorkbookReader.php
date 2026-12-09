<?php

namespace App\Support\Imports;

use App\Support\CarModels\CarModelName;
use App\Support\Cv\CvIdentifier;
use App\Support\Cv\CvWorkbookLayout;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Exception;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

final class OrderWorkbookReader
{
    private const int MAX_SHEETS = 32;

    private const int MAX_SHEET_AREA = 105000;

    private const int MAX_WORKBOOK_AREA = 120000;

    /** @var array<int, string> */
    private array $decimalValues = [];

    /** @var array<int, list<array{int, int, string}>> */
    private array $mergeRanges = [];

    public function read(string $path, string $snapshotDate): array
    {
        $this->decimalValues = [];
        $calendar = Date::getExcelCalendar();
        try {
            $format = IOFactory::identify($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            if ($format === IOFactory::READER_XLSX) {
                (new CvWorkbookLayout)->checkArchive($path);
            }

            $reader = IOFactory::createReader($format);
            $reader->setReadEmptyCells(false);
            if ($reader instanceof Xlsx) {
                $reader->setIgnoreRowsWithNoCells(true);
            }
            $info = $reader->listWorksheetInfo($path);
            $areas = array_map(static fn (array $sheet): int => $sheet['totalRows'] * $sheet['totalColumns'], $info);
            if (count($info) > self::MAX_SHEETS || array_sum($areas) > self::MAX_WORKBOOK_AREA
                || ($areas !== [] && max($areas) > self::MAX_SHEET_AREA)) {
                throw ValidationException::withMessages(['file' => 'Workbook melebihi kapasitas impor yang diuji. Pisahkan worksheet atau hapus area kosong yang ikut tersimpan.']);
            }
        } catch (Exception) {
            throw ValidationException::withMessages(['file' => 'Workbook XLS/XLSX tidak dapat dibaca.']);
        }

        try {
            $sheets = $issues = $dates = $models = [];
            // Legacy previews scan the first 100 rows for headers; keep styles for merged cells and identifiers.
            $filter = new class implements IReadFilter
            {
                public int $lastRow = 100;

                public array $columns = [];

                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return isset($this->columns[$columnAddress]) && $row <= $this->lastRow;
                }
            };
            $reader->setReadFilter($filter);
            foreach ($info as ['worksheetName' => $name, 'totalRows' => $lastRow, 'totalColumns' => $lastColumn]) {
                $this->mergeRanges = [];
                $filter->lastRow = min(100, $lastRow);
                $filter->columns = [];
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $filter->columns[Coordinate::stringFromColumnIndex($column)] = true;
                }
                $workbook = $reader->setLoadSheetsOnly($name)->load($path);
                try {
                    Date::setExcelCalendar($workbook->getExcelCalendar());
                    $sheet = $workbook->getSheetByName($name);
                    if ($sheet === null || ($layout = $this->layout($sheet)) === []) {
                        continue;
                    }
                    $model = CarModelName::normalize($name);
                    $modelKey = mb_strtolower($model);
                    if (isset($models[$modelKey])) {
                        throw new RuntimeException('Model Type ganda dalam workbook.');
                    }
                    $models[$modelKey] = true;
                    $periods = $this->periods($sheet, $layout, $snapshotDate);
                    $columns = [1, ...array_column($layout, 1), ...array_keys($periods)];
                    $metadataColumns = array_column(array_intersect_key($layout, array_flip(['car', 'family', 'jig', 'line'])), 1);
                    if ($metadataColumns !== []) {
                        foreach ($sheet->getMergeCells() as $merge) {
                            [[$left, $top], [$right]] = Coordinate::rangeBoundaries($merge);
                            if ($top > $layout['product'][0] && array_filter($metadataColumns, static fn (int $column): bool => $left <= $column && $column <= $right)) {
                                $columns[] = $left;
                            }
                        }
                    }
                    $workbook->disconnectWorksheets();
                    unset($sheet, $workbook);
                    gc_collect_cycles();

                    $filter->lastRow = $lastRow;
                    $filter->columns = array_fill_keys(array_map(Coordinate::stringFromColumnIndex(...), $columns), true);
                    $workbook = $reader->load($path);
                    $sheet = $workbook->getSheetByName($name);
                    $products = $this->products($sheet, $layout, $periods, $issues);
                    if ($products === []) {
                        throw new RuntimeException('Worksheet order tidak berisi Product No.');
                    }
                    foreach ($periods as $period) {
                        $dates[$period['date']] = true;
                    }
                    $sheets[] = compact('name', 'model', 'periods', 'products');
                } catch (RuntimeException|ValidationException|\InvalidArgumentException $exception) {
                    $issues[] = $this->issue('ERROR', 'STRUCTURE', $name, null, null, $exception->getMessage());
                } finally {
                    if (isset($workbook)) {
                        $workbook->disconnectWorksheets();
                    }
                    unset($sheet, $workbook);
                    gc_collect_cycles();
                }
            }
            if ($sheets === [] && $issues === []) {
                $issues[] = $this->issue('ERROR', 'NO_ORDER', null, null, null, 'Tidak ditemukan worksheet dengan header order.');
            }
            $dates = array_keys($dates);
            sort($dates);

            return compact('sheets', 'dates', 'issues');
        } catch (Exception) {
            throw ValidationException::withMessages(['file' => 'Workbook XLS/XLSX tidak dapat dibaca.']);
        } finally {
            Date::setExcelCalendar($calendar);
        }
    }

    private function layout(Worksheet $sheet): array
    {
        $layout = [];
        $labels = [
            'PRODUCTNO' => 'product', 'PRODUCTNUMBER' => 'product', 'PRODNO' => 'product',
            'CARNAME' => 'car', 'FAMILY' => 'family', 'JIGTYPE' => 'jig', 'LINENO' => 'line',
            'LINENUMBER' => 'line', 'ITEM' => 'item', 'SRNO' => 'sr', 'SRISSUEDATE' => 'date',
            'ETD' => 'etd', 'ETDPORT' => 'etd', 'OPENINGBALANCE' => 'opening',
        ];
        foreach ($sheet->getRowIterator(1, min(100, $sheet->getHighestDataRow())) as $row) {
            foreach ($row->getCellIterator('A', 'AD', true) as $cell) {
                $value = $cell->getValue();
                if (! is_string($value)) {
                    continue;
                }
                $key = $labels[preg_replace('/[^A-Z0-9]/', '', strtoupper($value))] ?? null;
                if ($key !== null && ! isset($layout[$key])) {
                    $layout[$key] = [$cell->getRow(), Coordinate::columnIndexFromString($cell->getColumn())];
                }
            }
            if (isset($layout['product']) && $row->getRowIndex() > $layout['product'][0] + 1) {
                break;
            }
        }

        return isset($layout['product']) || isset($layout['date']) || isset($layout['car'], $layout['family'], $layout['item']) ? $layout : [];
    }

    private function periods(Worksheet $sheet, array $layout, string $snapshot): array
    {
        if (! isset($layout['product'], $layout['date'])) {
            throw new RuntimeException('Header Product No dan SR ISSUE DATE wajib ada pada worksheet order.');
        }
        [$row, $start] = $layout['date'];
        $last = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $parts = [];
        $offset = 0;
        $previousMonth = null;
        $baseYear = null;
        for ($column = $start + 1; $column <= $last; $column++) {
            $value = $this->value($sheet, $column, $row);
            if ($value === null || $value === '') {
                continue;
            }
            $location = Coordinate::stringFromColumnIndex($column).$row;
            [$month, $day, $year] = $this->dateParts($value, $location);
            $offset += (int) ($previousMonth !== null && $month < $previousMonth);
            $previousMonth = $month;
            if ($year !== null) {
                if ($baseYear !== null && $year - $offset !== $baseYear) {
                    throw new RuntimeException('Tahun SR ISSUE DATE tidak konsisten pada '.$location.'.');
                }
                $baseYear = $year - $offset;
            }
            $parts[$column] = [$month, $day, $offset];
        }
        if ($parts === []) {
            throw new RuntimeException('SR ISSUE DATE tidak berisi periode.');
        }
        if ($baseYear === null) {
            [$month, $day] = reset($parts);
            $snapshotDate = new DateTimeImmutable($snapshot);
            $year = (int) $snapshotDate->format('Y');
            $distances = [];
            foreach ([$year - 1, $year, $year + 1] as $candidate) {
                if (checkdate($month, $day, $candidate)) {
                    $distances[$candidate] = $snapshotDate->diff($snapshotDate->setDate($candidate, $month, $day))->days;
                }
            }
            asort($distances);
            if ($distances === [] || (count($distances) > 1 && array_values($distances)[0] === array_values($distances)[1])) {
                throw new RuntimeException('Tahun SR ISSUE DATE tidak dapat dipastikan dari tanggal snapshot.');
            }
            $baseYear = array_key_first($distances);
        }

        $periods = [];
        $previous = null;
        foreach ($parts as $column => [$month, $day, $offset]) {
            $location = Coordinate::stringFromColumnIndex($column).$row;
            $date = $this->isoDate($month, $day, $baseYear + $offset, $location);
            if ($previous !== null && $date <= $previous) {
                throw new RuntimeException('SR ISSUE DATE ganda atau tidak berurutan pada '.$location.'.');
            }
            $previous = $date;
            $etd = null;
            if (isset($layout['etd']) && ($value = $this->value($sheet, $column, $layout['etd'][0], true)) !== null && $value !== '') {
                $etdCell = Coordinate::stringFromColumnIndex($column).$layout['etd'][0];
                [$etdMonth, $etdDay, $etdYear] = $this->dateParts($value, $etdCell);
                $year = (int) substr($date, 0, 4);
                if ($etdYear === null) {
                    $srDate = new DateTimeImmutable($date);
                    $distance = [];
                    foreach ([$year - 1, $year, $year + 1] as $candidate) {
                        if (checkdate($etdMonth, $etdDay, $candidate)) {
                            $distance[$candidate] = $srDate->diff($srDate->setDate($candidate, $etdMonth, $etdDay))->days;
                        }
                    }
                    asort($distance);
                    if ($distance === [] || (count($distance) > 1 && array_values($distance)[0] === array_values($distance)[1])) {
                        throw new RuntimeException('Tahun ETD ambigu pada '.$etdCell.'.');
                    }
                    $etdYear = array_key_first($distance);
                }
                $etd = $this->isoDate($etdMonth, $etdDay, $etdYear, $etdCell);
            }
            $sr = null;
            if (isset($layout['sr'])) {
                [$srRow, $srColumn] = $layout['sr'];
                $sr = $this->text($sheet, $column, $srRow, 100, true)
                    ?? $this->text($sheet, $srColumn + 1, $srRow, 100, true);
                if ($sr !== null && preg_replace('/[^A-Z0-9]/', '', strtoupper($sr)) === 'SRNO') {
                    $sr = null;
                }
            }
            $periods[$column] = compact('date', 'etd', 'sr');
        }

        return $periods;
    }

    private function products(Worksheet $sheet, array $layout, array $periods, array &$issues): array
    {
        [$header, $productColumn] = $layout['product'];
        $products = $seen = $group = [];
        $last = $sheet->getHighestDataRow();
        for ($row = $header + 1; $row <= $last; $row++) {
            $metadata = [];
            try {
                foreach (['car' => 100, 'family' => 100, 'jig' => 100, 'line' => 50] as $key => $limit) {
                    $metadata[$key] = isset($layout[$key]) ? $this->text($sheet, $layout[$key][1], $row, $limit, true) : null;
                }
                if (strcasecmp($metadata['family'] ?? '', 'TOTAL') === 0) {
                    unset($group['family']);

                    continue;
                }
                foreach (['car', 'family'] as $key) {
                    if ($metadata[$key] !== null) {
                        $group[$key] = $metadata[$key];
                    }
                    $metadata[$key] ??= $group[$key] ?? null;
                }
                $raw = $this->text($sheet, $productColumn, $row, 100);
                if ($raw === null) {
                    if (strcasecmp($this->text($sheet, 1, $row, 100) ?? '', 'TOTAL') === 0) {
                        unset($group['car'], $group['family']);

                        continue;
                    }
                    foreach (array_keys($periods) as $column) {
                        if ($this->value($sheet, $column, $row) !== null) {
                            $issues[] = $this->issue('ERROR', 'ORPHAN_QTY', $sheet->getTitle(), $row, $column,
                                'Baris periode tidak terhubung ke Product No atau pasangan Cum.');
                            break;
                        }
                    }

                    continue;
                }
                $product = CvIdentifier::productNo($raw);
                $cumRow = null;
                if ($row < $last && $this->text($sheet, $productColumn, $row + 1, 100) === null) {
                    $item = isset($layout['item']) ? $this->text($sheet, $layout['item'][1], $row + 1, 100) : null;
                    $family = isset($layout['family']) ? $this->text($sheet, $layout['family'][1], $row + 1, 100) : null;
                    $hasValues = false;
                    foreach (array_keys($periods) as $column) {
                        $hasValues = $hasValues || $this->value($sheet, $column, $row + 1) !== null;
                    }
                    if (strcasecmp($family ?? '', 'TOTAL') !== 0
                        && ($item === null ? $hasValues : in_array(strtoupper($item), ['CUM', 'CUMULATIVE'], true))) {
                        $cumRow = $row + 1;
                    }
                }
                $opening = isset($layout['opening']) ? $this->number($this->value($sheet, $layout['opening'][1], $row)) : null;
                $source = $opening === null ? null : 'SOURCE';
                $running = $opening ?? 0;
                $chain = true;
                $details = [];
                foreach ($periods as $column => $period) {
                    $qty = $cum = null;
                    try {
                        $qty = $this->number($this->value($sheet, $column, $row));
                    } catch (RuntimeException) {
                        $issues[] = $this->issue('ERROR', 'INVALID_QTY', $sheet->getTitle(), $row, $column, 'Qty harus berupa angka dengan maksimal tiga desimal.', $product);
                    }
                    try {
                        $cum = $cumRow === null ? null : $this->number($this->value($sheet, $column, $cumRow));
                    } catch (RuntimeException) {
                        $issues[] = $this->issue('ERROR', 'INVALID_CUM', $sheet->getTitle(), $cumRow, $column, 'Cum harus berupa angka dengan maksimal tiga desimal.', $product);
                    }
                    $chain = $chain && $qty !== null;
                    if ($chain) {
                        $running = $this->checked($running + $qty);
                        if ($opening === null && $cum !== null) {
                            $opening = $this->checked($cum - $running);
                            $source = 'INFERRED';
                            $running = $cum;
                        }
                    }
                    $expected = $opening !== null && $chain ? $running : null;
                    $status = match (true) {
                        $cumRow === null => 'MISSING_CUM_ROW',
                        $cum === null => 'MISSING_CUM_VALUE',
                        $expected === null => 'UNVERIFIED',
                        $expected !== $cum => 'MISMATCH',
                        default => 'VALID',
                    };
                    if ($qty === null) {
                        $issues[] = $this->issue('WARNING', 'MISSING_QTY', $sheet->getTitle(), $row, $column, 'Qty kosong disimpan sebagai NULL.', $product);
                    }
                    if ($status !== 'VALID') {
                        $issues[] = $this->issue('WARNING', $status, $sheet->getTitle(), $cumRow ?? $row, $column, 'Cum kosong, berbeda, atau belum dapat diverifikasi.', $product);
                    }
                    array_push($details, $this->decimal($qty), $this->decimal($cum), $this->decimal($expected), $status);
                }
                $fingerprint = hash('sha256', json_encode([$metadata, $opening, $details], JSON_THROW_ON_ERROR));
                $duplicate = $seen[$product][0] ?? null;
                if ($duplicate !== null) {
                    $same = $seen[$product][1] === $fingerprint;
                    $issues[] = $this->issue($same ? 'WARNING' : 'ERROR', 'DUPLICATE_PRODUCT', $sheet->getTitle(), $row, $productColumn,
                        $same ? 'Produk identik dipertahankan dengan referensi ke baris pertama.' : 'Product No ganda memiliki nilai yang berbeda.', $product);
                }
                $seen[$product] ??= [$row, $fingerprint];
                $products[$row] = $metadata + ['product' => $product, 'opening' => $this->decimal($opening), 'source' => $source, 'duplicate' => $duplicate, 'details' => $details];
                if ($cumRow !== null) {
                    $row = $cumRow;
                }
            } catch (RuntimeException|\InvalidArgumentException $exception) {
                $issues[] = $this->issue('ERROR', 'PRODUCT_ROW', $sheet->getTitle(), $row, $productColumn, $exception->getMessage());
            }
        }

        return $products;
    }

    private function value(Worksheet $sheet, int $column, int $row, bool $merged = false): mixed
    {
        $coordinate = Coordinate::stringFromColumnIndex($column).$row;
        if ($merged && (! $sheet->cellExists($coordinate) || $sheet->getCell($coordinate)->getValue() === null)) {
            $coordinate = $this->mergeAnchor($sheet, $column, $row) ?? $coordinate;
        }
        if (! $sheet->cellExists($coordinate)) {
            return null;
        }
        $cell = $sheet->getCell($coordinate);
        if ($cell->getDataType() === DataType::TYPE_FORMULA && $cell->getOldCalculatedValue() === null) {
            throw new RuntimeException('Formula tanpa hasil tersimpan pada '.$coordinate.'.');
        }

        return $cell->getDataType() === DataType::TYPE_FORMULA ? $cell->getOldCalculatedValue() : $cell->getValue();
    }

    private function mergeAnchor(Worksheet $sheet, int $column, int $row): ?string
    {
        if (! isset($this->mergeRanges[$column])) {
            $ranges = [];
            foreach ($sheet->getMergeCells() as $range) {
                [[$left, $top], [$right, $bottom]] = Coordinate::rangeBoundaries($range);
                if ($column >= $left && $column <= $right) {
                    $ranges[] = [$top, $bottom, Coordinate::stringFromColumnIndex($left).$top];
                }
            }
            usort($ranges, static fn (array $first, array $second): int => $first[0] <=> $second[0]);
            $this->mergeRanges[$column] = $ranges;
        }

        $ranges = $this->mergeRanges[$column];
        $first = 0;
        $last = count($ranges) - 1;
        while ($first <= $last) {
            $middle = intdiv($first + $last, 2);
            [$top, $bottom, $anchor] = $ranges[$middle];
            if ($row < $top) {
                $last = $middle - 1;
            } elseif ($row > $bottom) {
                $first = $middle + 1;
            } else {
                return $anchor;
            }
        }

        return null;
    }

    private function text(Worksheet $sheet, int $column, int $row, int $limit, bool $merged = false): ?string
    {
        $value = $this->value($sheet, $column, $row, $merged);
        if (is_numeric($value) && ! is_string($value)) {
            $cell = $sheet->getCell([$column, $row]);
            $mask = $cell->getStyle()->getNumberFormat()->getFormatCode();
            if (preg_match('/^0{2,}$/D', $mask) && $value >= 0 && floor($value) === (float) $value) {
                $value = str_pad((string) $value, strlen($mask), '0', STR_PAD_LEFT);
            }
        }
        $text = is_scalar($value) ? trim((string) $value) : '';
        if (strlen($text) > $limit || preg_match('/\p{Cc}/u', $text) !== 0) {
            throw new RuntimeException('Teks sumber melampaui batas atau mengandung karakter kontrol.');
        }

        return $text === '' ? null : $text;
    }

    private function dateParts(mixed $value, string $location): array
    {
        if (is_numeric($value) && (float) $value >= 1 && (float) $value <= 2958465) {
            $date = Date::excelToDateTimeObject((float) $value);

            return [(int) $date->format('m'), (int) $date->format('d'), (int) $date->format('Y')];
        }
        if (is_string($value) && preg_match('~^(\d{1,2})[/-](\d{1,2})(?:[/-](\d{4}|\d{2}))?$~D', trim($value), $matches)) {
            $year = isset($matches[3]) ? (int) $matches[3] : null;
            if (isset($matches[3]) && strlen($matches[3]) === 2) {
                $year += $year < 70 ? 2000 : 1900;
            }

            return [(int) $matches[1], (int) $matches[2], $year];
        }
        if (is_string($value)) {
            $parts = date_parse($value);
            if (! $parts['error_count'] && ! $parts['warning_count'] && $parts['month'] !== false && $parts['day'] !== false) {
                return [$parts['month'], $parts['day'], $parts['year'] ?: null];
            }
        }

        throw new RuntimeException('Tanggal tidak valid pada '.$location.'.');
    }

    private function isoDate(int $month, int $day, int $year, string $location): string
    {
        if ($year < 1900 || $year > 9999 || ! checkdate($month, $day, $year)) {
            throw new RuntimeException('Tanggal tidak valid pada '.$location.'.');
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function number(mixed $value): ?int
    {
        if ($value === null || (is_string($value) && in_array(trim($value), ['', '-'], true))) {
            return null;
        }
        if (is_float($value) && is_finite($value) && abs($value) < 1e12 && abs($value - round($value, 3)) < 1e-9) {
            $value = number_format($value, 3, '.', '');
        }
        if ((! is_string($value) && ! is_int($value)) || ! preg_match('/^(-?)(\d{1,15})(?:\.(\d{1,3}))?$/D', trim((string) $value), $matches)) {
            throw new RuntimeException('Nilai desimal tidak valid.');
        }

        return ($matches[1] === '-' ? -1 : 1) * ((int) $matches[2] * 1000 + (int) str_pad($matches[3] ?? '', 3, '0'));
    }

    private function checked(int|float $value): int
    {
        if (! is_int($value) || abs($value) >= 1_000_000_000_000_000_000) {
            throw new RuntimeException('Cum melampaui batas penyimpanan.');
        }

        return $value;
    }

    private function decimal(?int $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (isset($this->decimalValues[$value])) {
            return $this->decimalValues[$value];
        }
        $formatted = sprintf('%s%d.%03d', $value < 0 ? '-' : '', intdiv(abs($value), 1000), abs($value) % 1000);
        if (count($this->decimalValues) < 2048) {
            $this->decimalValues[$value] = $formatted;
        }

        return $formatted;
    }

    private function issue(string $severity, string $code, ?string $sheet, ?int $row, ?int $column, string $message, ?string $product = null): array
    {
        return [
            'Severity' => $severity, 'ValidationCode' => $code, 'WorksheetName' => $sheet,
            'ProductNo' => $product, 'RowNumber' => $row, 'ColumnNumber' => $column, 'Message' => $message,
        ];
    }
}
