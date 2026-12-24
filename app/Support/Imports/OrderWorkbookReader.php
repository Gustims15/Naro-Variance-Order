<?php

namespace App\Support\Imports;

use App\Support\CarModels\CarLaneIdentity;
use App\Support\CarModels\CarModelName;
use App\Support\Cv\CvIdentifier;
use App\Support\Cv\CvWorkbookLayout;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Exception;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

final class OrderWorkbookReader
{
    private const int MAX_SHEETS = 32;

    private const int MAX_SHEET_AREA = 105000;

    private const int MAX_WORKBOOK_AREA = 120000;

    // Bound simultaneous XLSX sheets without splitting any individual sheet.
    private const int XLSX_LOAD_GROUP_AREA = 60000;

    private const array HEADER_LABELS = [
        'PRODUCTNO' => 'product', 'PRODUCTNUMBER' => 'product', 'PRODNO' => 'product',
        'CARNAME' => 'car', 'CARMODEL' => 'car', 'FAMILY' => 'family', 'JIGTYPE' => 'jig', 'LINENO' => 'line',
        'LINENUMBER' => 'line', 'ITEM' => 'item', 'SRNO' => 'sr', 'SRISSUEDATE' => 'date',
        'TIMECHARTMONTH' => 'timeChartMonth',
        'ETD' => 'etd', 'ETDPORT' => 'etd', 'OPENINGBALANCE' => 'opening',
    ];

    private const array METADATA_LIMITS = ['car' => 100, 'family' => 100, 'jig' => 100, 'line' => 50];

    private const array GROUPED_METADATA = ['car', 'family'];

    /** @var array<int, string> */
    private array $decimalValues = [];

    /** @var array<int, list<array{int, int, string}>> */
    private array $mergeRanges = [];

    public function read(string $path, string $snapshotDate): array
    {
        $this->decimalValues = [];
        $calendar = Date::getExcelCalendar();
        $workbook = null;

        try {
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

            $groups = [$info];
            if ($format === IOFactory::READER_XLSX && array_sum($areas) > self::XLSX_LOAD_GROUP_AREA) {
                $groups = [];
                $group = [];
                $groupArea = 0;
                foreach ($info as $index => $sheetInfo) {
                    $area = $areas[$index];
                    if ($group !== [] && $groupArea + $area > self::XLSX_LOAD_GROUP_AREA) {
                        $groups[] = $group;
                        $group = [];
                        $groupArea = 0;
                    }
                    $group[] = $sheetInfo;
                    $groupArea += $area;
                }
                if ($group !== []) {
                    $groups[] = $group;
                }
            }

            try {
                $sheets = $issues = $dates = $models = [];
                foreach ($groups as $group) {
                    if (count($groups) > 1) {
                        // Fresh reader per group; retain cached formulas, styles and merges.
                        $reader = IOFactory::createReader($format);
                        $reader->setReadEmptyCells(false);
                        $reader->setIgnoreRowsWithNoCells(true);
                        $reader->setLoadSheetsOnly(array_column($group, 'worksheetName'));
                    }
                    $workbook = $reader->load($path);
                    Date::setExcelCalendar($workbook->getExcelCalendar());
                    try {
                        foreach ($group as ['worksheetName' => $name]) {
                            $this->mergeRanges = [];
                            $sheet = $workbook->getSheetByName($name);
                            try {
                                if ($sheet === null) {
                                    throw new RuntimeException('Worksheet tercantum dalam workbook tetapi tidak dapat dibaca.');
                                }
                                $layout = $this->layout($sheet);
                                if ($layout === []) {
                                    $issues[] = $this->issue('WARNING', 'UNRECOGNIZED_WORKSHEET', $name, null, null,
                                        'Worksheet tidak diimpor karena header order tidak dikenali. Periksa isi worksheet sebelum melanjutkan.');

                                    continue;
                                }
                                // Validate the source title for the existing fingerprint format only.
                                CarModelName::normalize($name);
                                if (! isset($layout['car'])) {
                                    throw new RuntimeException('Header CARNAME atau CARMODEL wajib ada pada worksheet order.');
                                }
                                $periods = $this->periods($sheet, $layout, $snapshotDate, $issues);
                                $products = $this->products($sheet, $layout, $periods, $issues);
                                if ($products === []) {
                                    throw new RuntimeException('Worksheet order tidak berisi Product No.');
                                }
                                $model = CarLaneIdentity::fromProducts($products);
                                $modelKey = 'lane:'.$model;
                                if (isset($models[$modelKey])) {
                                    throw new RuntimeException('CarLane ganda dalam workbook: '.$model.'. Satu CarLane hanya boleh berada dalam satu worksheet per CarMaker.');
                                }
                                $models[$modelKey] = true;
                                foreach ($periods as $period) {
                                    $dates[$period['date']] = true;
                                }
                                $sheets[] = compact('name', 'model', 'periods', 'products');
                            } catch (RuntimeException|ValidationException|\InvalidArgumentException $exception) {
                                $issues[] = $this->issue('ERROR', 'STRUCTURE', $name, null, null, $exception->getMessage());
                            }
                        }
                    } finally {
                        unset($sheet);
                        $workbook->disconnectWorksheets();
                        $workbook = null;
                    }
                }
                if ($sheets === []) {
                    $issues[] = $this->issue('ERROR', 'NO_ORDER', null, null, null, 'Tidak ditemukan worksheet dengan header order.');
                }
                $dates = array_keys($dates);
                sort($dates);

                return compact('sheets', 'dates', 'issues');
            } catch (Exception) {
                throw ValidationException::withMessages(['file' => 'Workbook XLS/XLSX tidak dapat dibaca.']);
            }
        } finally {
            if ($workbook !== null) {
                $workbook->disconnectWorksheets();
            }
            Date::setExcelCalendar($calendar);
        }
    }

    private function layout(Worksheet $sheet): array
    {
        $layout = [];
        foreach ($sheet->getRowIterator(1, min(100, $sheet->getHighestDataRow())) as $row) {
            foreach ($row->getCellIterator('A', 'AD', true) as $cell) {
                $value = $cell->getValue();
                if (! is_string($value)) {
                    continue;
                }
                $key = self::HEADER_LABELS[preg_replace('/[^A-Z0-9]/', '', strtoupper($value))] ?? null;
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

    private function periods(Worksheet $sheet, array $layout, string $snapshot, array &$issues): array
    {
        if (! isset($layout['product'], $layout['date'])) {
            throw new RuntimeException('Header Product No dan SR ISSUE DATE wajib ada pada worksheet order.');
        }
        [$row, $start] = $layout['date'];

        $last = Coordinate::columnIndexFromString(
            $sheet->getHighestDataColumn()
        );
        for ($column = $start + 1; $column <= $last; $column++) {
            $header = $this->value(
                $sheet,
                $column,
                $layout['product'][0]
            );

            if (! is_string($header)) {
                continue;
            }

            $normalized = preg_replace(
                '/[^A-Z0-9]/',
                '',
                strtoupper($header)
            );

            if ($normalized === 'ROUTENO') {
                $last = $column - 1;
                break;
            }
        }

        $parts = [];
        $offset = 0;
        $previousMonth = null;
        $baseYear = null;
        $periodStarted = false;
        for ($column = $start + 1; $column <= $last; $column++) {
            $value = $this->value($sheet, $column, $row);

            if ($value === null || $value === '') {
                if ($periodStarted) {
                    $this->assertEmptyUndatedColumn(
                        $sheet, $layout, $column, $row
                    );
                }

                continue;
            }
            $periodStarted = true;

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

        if (isset($layout['timeChartMonth'])) {
            $periods = $this->timeChartMetadata($sheet, $layout, $periods, $issues);
        }

        return $periods;
    }

    private function timeChartMetadata(Worksheet $sheet, array $layout, array $periods, array &$issues): array
    {
        [$monthRow] = $layout['timeChartMonth'];
        $weekRow = $layout['product'][0];
        $offsets = [];
        $monthOffset = 0;
        $previousMonth = null;
        $baseYear = null;
        $yearSequenceValid = true;
        $uncertainColumn = null;
        $invalidMonthColumn = null;
        $invalidWeekColumn = null;

        foreach ($periods as $column => $period) {
            $month = $this->headerInteger($this->value($sheet, $column, $monthRow, true), 1, 12);
            $week = $this->headerInteger($this->value($sheet, $column, $weekRow, true), 1, 6);
            $periods[$column]['timeChartMonth'] = $month;
            $periods[$column]['timeChartWeek'] = $week;

            if ($week === null) {
                $invalidWeekColumn ??= $column;
            }
            if ($month === null) {
                $invalidMonthColumn ??= $column;
                $uncertainColumn ??= $column;
                $yearSequenceValid = false;
                $offsets[$column] = $monthOffset;

                continue;
            }

            if ($previousMonth !== null && $month < $previousMonth) {
                $monthOffset++;
            }
            $previousMonth = $month;
            $offsets[$column] = $monthOffset;

            if (! $yearSequenceValid) {
                continue;
            }

            $year = $this->chartYearFromSourceDate($period['date'], $month);
            if ($year === null) {
                $uncertainColumn ??= $column;
                $yearSequenceValid = false;

                continue;
            }

            $candidateBaseYear = $year - $monthOffset;
            if ($baseYear === null) {
                $baseYear = $candidateBaseYear;
            } elseif ($candidateBaseYear !== $baseYear) {
                $uncertainColumn ??= $column;
                $yearSequenceValid = false;
            }
        }

        if ($invalidMonthColumn !== null) {
            $issues[] = $this->issue(
                'WARNING',
                'TIME_CHART_MONTH_INVALID',
                $sheet->getTitle(),
                $monthRow,
                $invalidMonthColumn,
                'TIME CHART MONTH tidak valid; metadata bulan disimpan sebagai NULL.'
            );
        }
        if ($invalidWeekColumn !== null) {
            $issues[] = $this->issue(
                'WARNING',
                'TIME_CHART_WEEK_INVALID',
                $sheet->getTitle(),
                $weekRow,
                $invalidWeekColumn,
                'Nomor minggu pada header sumber tidak valid; metadata minggu disimpan sebagai NULL.'
            );
        }

        foreach ($periods as $column => &$period) {
            $period['timeChartYear'] = $yearSequenceValid && $baseYear !== null
                ? $baseYear + $offsets[$column]
                : null;
        }
        unset($period);

        if (! $yearSequenceValid || $baseYear === null) {
            $issues[] = $this->issue(
                'WARNING',
                'TIME_CHART_YEAR_UNCERTAIN',
                $sheet->getTitle(),
                $layout['date'][0],
                $uncertainColumn ?? array_key_first($periods),
                'Tahun TIME CHART MONTH tidak dapat dipastikan dari tanggal SR ISSUE DATE dan urutan bulan; metadata tahun disimpan sebagai NULL.'
            );
        }

        return $periods;
    }

    private function assertEmptyUndatedColumn(Worksheet $sheet, array $layout, int $column, int $dateRow): void
    {
        foreach (['product', 'car', 'family', 'jig', 'line', 'item', 'opening'] as $key) {
            if (isset($layout[$key]) && $layout[$key][1] === $column) {
                return;
            }
        }

        $letter = Coordinate::stringFromColumnIndex($column);
        $last = $sheet->getHighestDataRow();
        for ($row = $layout['product'][0] + 1; $row <= $last; $row++) {
            $value = $this->value($sheet, $column, $row);
            if ($value !== null && $value !== '') {
                throw new RuntimeException('SR ISSUE DATE kosong pada '.$letter.$dateRow
                    .', tetapi kolom Qty/Cum berisi data pada '.$letter.$row.'.');
            }
        }
    }

    private function products(Worksheet $sheet, array $layout, array $periods, array &$issues): array
    {
        [$header, $productColumn] = $layout['product'];
        $products = $seen = $group = [];
        $last = $sheet->getHighestDataRow();
        $periodColumns = array_keys($periods);
        for ($row = $header + 1; $row <= $last; $row++) {
            $metadata = [];
            try {
                foreach (self::METADATA_LIMITS as $key => $limit) {
                    $metadata[$key] = isset($layout[$key]) ? $this->text($sheet, $layout[$key][1], $row, $limit, true) : null;
                }
                $raw = $this->text($sheet, $productColumn, $row, 100, productNo: true);
                if (
                    $raw !== null
                    && preg_match('/^\d{1,2}\/\d{1,2}\s*SR$/i', trim($raw)) === 1
                    && $row < $last
                ) {
                    $percentageRow = $row + 1;
                    $hasPercentage = false;
                    $onlyPercentages = true;

                    foreach ($periodColumns as $column) {
                        $cell = $sheet->getCell(
                            Coordinate::stringFromColumnIndex($column).$percentageRow
                        );

                        $value = trim((string) $cell->getFormattedValue());

                        if ($value === '') {
                            continue;
                        }

                        if (preg_match('/^\d+(?:[.,]\d+)?\s*%$/', $value) !== 1) {
                            $onlyPercentages = false;
                            break;
                        }

                        $hasPercentage = true;
                    }

                    if ($hasPercentage && $onlyPercentages) {
                        $row = $percentageRow;

                        continue;
                    }
                }

                if ($raw === null && $this->isTotalRow($sheet, $layout, $row)) {
                    if (strcasecmp($metadata['family'] ?? '', 'TOTAL') === 0
                        && strcasecmp($metadata['car'] ?? '', 'TOTAL') !== 0
                        && strcasecmp($this->text($sheet, 1, $row, 100) ?? '', 'TOTAL') !== 0) {
                        unset($group['family']);
                    } else {
                        unset($group['car'], $group['family']);
                    }

                    continue;
                }
                foreach (self::GROUPED_METADATA as $key) {
                    if (strcasecmp($metadata[$key] ?? '', 'TOTAL') === 0) {
                        unset($group[$key]);
                    } elseif ($metadata[$key] !== null) {
                        $group[$key] = $metadata[$key];
                    }
                    $metadata[$key] ??= $group[$key] ?? null;
                }
                if ($raw === null) {
                    foreach ($periodColumns as $column) {
                        if ($this->value($sheet, $column, $row) !== null) {
                            $issues[] = $this->issue('ERROR', 'ORPHAN_QTY', $sheet->getTitle(), $row, $column,
                                'Baris periode tidak terhubung ke Product No atau pasangan Cum.');
                            break;
                        }
                    }

                    continue;
                }
                $product = CvIdentifier::productNo($raw);
                $qtyItem = isset($layout['item']) ? $this->text($sheet, $layout['item'][1], $row, 100) : null;
                if ($qtyItem !== null && ! in_array(strtoupper($qtyItem), ['QTY', 'QUANTITY'], true)) {
                    throw new RuntimeException('Label Item pada baris Product No bukan Qty; pasangan Qty/Cum perlu diperiksa.');
                }
                $cumRow = null;
                $cumValues = [];
                if ($row < $last && $this->text($sheet, $productColumn, $row + 1, 100, productNo: true) === null
                    && ! $this->isTotalRow($sheet, $layout, $row + 1)) {
                    $item = isset($layout['item']) ? $this->text($sheet, $layout['item'][1], $row + 1, 100) : null;
                    $hasValues = false;
                    foreach ($periodColumns as $column) {
                        $cumValues[$column] = $this->value($sheet, $column, $row + 1);
                        if ($cumValues[$column] !== null) {
                            $hasValues = true;
                            break;
                        }
                    }
                    if ($item !== null && in_array(strtoupper($item), ['CUM', 'CUMULATIVE'], true)) {
                        $cumRow = $row + 1;
                    } elseif ($item === null && $hasValues && ! isset($layout['item'])) {
                        $cumRow = $row + 1;
                    } elseif ($hasValues || $item !== null) {
                        $issues[] = $this->issue('ERROR', 'AMBIGUOUS_CUM_PAIR', $sheet->getTitle(), $row + 1,
                            $layout['item'][1] ?? $productColumn,
                            'Baris setelah Qty tidak memiliki label Cum yang valid; data tidak dipasangkan otomatis.', $product);
                    }
                }
                $opening = isset($layout['opening']) ? $this->number($this->value($sheet, $layout['opening'][1], $row)) : null;
                $source = $opening === null ? null : 'SOURCE';
                $running = $opening ?? 0;
                $chain = true;
                $details = [];
                foreach ($periodColumns as $column) {
                    $qty = $cum = null;
                    try {
                        $qty = $this->number($this->value($sheet, $column, $row));
                    } catch (RuntimeException) {
                        $issues[] = $this->issue('ERROR', 'INVALID_QTY', $sheet->getTitle(), $row, $column, 'Qty harus berupa angka dengan maksimal tiga desimal.', $product);
                    }
                    try {
                        $cumValue = $cumRow === null
                            ? null
                            : (array_key_exists($column, $cumValues) ? $cumValues[$column] : $this->value($sheet, $column, $cumRow));
                        $cum = $this->number($cumValue);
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
                    $details[$column] = [
                        $this->decimal($qty),
                        $this->decimal($cum),
                        $this->decimal($expected),
                        $status,
                    ];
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

    private function isTotalRow(Worksheet $sheet, array $layout, int $row): bool
    {
        $columns = [1];
        foreach (['car', 'family'] as $key) {
            if (isset($layout[$key])) {
                $columns[] = $layout[$key][1];
            }
        }
        foreach (array_unique($columns) as $column) {
            if (strcasecmp($this->text($sheet, $column, $row, 100) ?? '', 'TOTAL') === 0) {
                return true;
            }
        }

        return false;
    }

    private function value(Worksheet $sheet, int $column, int $row, bool $merged = false): mixed
    {
        $coordinate = Coordinate::stringFromColumnIndex($column).$row;
        $cell = null;
        if ($merged) {
            $cell = $sheet->cellExists($coordinate) ? $sheet->getCell($coordinate) : null;
            if ($cell === null || $cell->getValue() === null) {
                $coordinate = $this->mergeAnchor($sheet, $column, $row) ?? $coordinate;
                $cell = null;
            }
        }
        $cell ??= $sheet->cellExists($coordinate) ? $sheet->getCell($coordinate) : null;
        if ($cell === null) {
            return null;
        }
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

    private function text(Worksheet $sheet, int $column, int $row, int $limit, bool $merged = false, bool $productNo = false): ?string
    {
        $value = $this->value($sheet, $column, $row, $merged);
        if ($productNo) {
            $coordinate = Coordinate::stringFromColumnIndex($column).$row;
            $type = $sheet->cellExists($coordinate) ? $sheet->getCell($coordinate)->getDataType() : null;
            if (in_array($type, [DataType::TYPE_BOOL, DataType::TYPE_ERROR], true) || is_bool($value)
                || ($type === DataType::TYPE_FORMULA && is_string($value) && isset(DataType::getErrorCodes()[$value]))) {
                throw new RuntimeException('Product No tidak boleh berupa boolean atau error Excel pada '.$coordinate.'.');
            }
            if ($value instanceof RichText) {
                $value = $value->getPlainText();
            } elseif ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value)) {
                throw new RuntimeException('Tipe sel Product No tidak valid pada '.$coordinate.'.');
            }
        }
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

    private function headerInteger(mixed $value, int $minimum, int $maximum): ?int
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || (is_string($value) && trim($value) === '')
            || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;
        if (! is_finite($number) || floor($number) !== $number || $number < $minimum || $number > $maximum) {
            return null;
        }

        return (int) $number;
    }

    private function chartYearFromSourceDate(string $sourceDate, int $month): ?int
    {
        $date = new DateTimeImmutable($sourceDate);
        $year = (int) $date->format('Y');
        if ($month < (int) $date->format('n')) {
            $year++;
        }

        return $year <= 9999 ? $year : null;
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
