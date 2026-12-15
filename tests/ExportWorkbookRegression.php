<?php

// Verify all Qty/Cum values in the generated XLSX against the captured, lossless SQL oracle.
use PhpOffice\PhpSpreadsheet\Shared\Date;

require dirname(__DIR__).'/vendor/autoload.php';
$directory = dirname(__DIR__).'/storage/app/private/export-benchmark';
$expected = [];
$last = null;
$file = fopen($directory.'/reference.jsonl', 'rb');
while (($line = fgets($file)) !== false) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if ($row['DuplicateOfProductId'] !== null) {
        continue;
    }
    $model = $row['CarModelId'];
    $pair = $model.':'.$row['ProductId'].':'.$row['SnapshotVersionId'];
    if ($pair !== $last) {
        $last = $pair;
        $expected[$model][] = ['product' => $row['ProductNo'], 'cv' => $row['CvCode'], 'date' => $row['SnapshotDate'], 'cells' => []];
        $occurrences = [];
    }
    if ($row['SrIssueDate'] !== null) {
        $base = json_encode([$row['SrIssueDate'], $row['EtdPort'], $row['SrNumber']]);
        $ordinal = $occurrences[$base] ?? 0;
        $occurrences[$base] = $ordinal + 1;
        $expected[$model][array_key_last($expected[$model])]['cells'][$base.':'.$ordinal] = [$row['OriginalQty'], $row['OriginalCum']];
    }
}
fclose($file);
$zip = new ZipArchive;
if ($zip->open($directory.'/after.xlsx', ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('Invalid XLSX archive.');
}
$strings = [];
$reader = new XMLReader;
$reader->XML($zip->getFromName('xl/sharedStrings.xml'));
while ($reader->read()) {
    if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
        $node = simplexml_load_string($reader->readOuterXml());
        $strings[] = isset($node->t) ? (string) $node->t : implode('', array_map(fn ($run) => (string) $run->t, iterator_to_array($node->r)));
    }
}
$reader->close();
$date = static fn ($value) => $value === null ? null : Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
$decimal = static function ($value): ?string {
    if ($value === null) {
        return null;
    }
    $negative = str_starts_with($value, '-');
    [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-')), 2, '');
    $whole = ltrim($whole, '0') ?: '0';
    $fraction = rtrim($fraction, '0');
    $normalized = $whole.($fraction === '' ? '' : '.'.$fraction);

    return $negative && $normalized !== '0' ? '-'.$normalized : $normalized;
};
$pairs = $values = 0;
$sheetIndex = 0;
foreach ($expected as $model => $products) {
    $sheetIndex++;
    $xml = $zip->getFromName('xl/worksheets/sheet'.$sheetIndex.'.xml');
    if ($xml === false) {
        throw new RuntimeException('Missing model worksheet.');
    }
    $reader->XML($xml);
    $headers = $columns = $seenColumns = [];
    $position = 0;
    $current = null;
    while ($reader->read()) {
        if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
            continue;
        }
        $node = simplexml_load_string($reader->readOuterXml());
        $rowNumber = (int) $node['r'];
        $cells = $types = [];
        foreach ($node->c as $cell) {
            if (isset($cell->f)) {
                throw new RuntimeException('Unexpected Excel formula.');
            }
            $column = preg_replace('/\d+/', '', (string) $cell['r']);
            $types[$column] = (string) $cell['t'];
            $cells[$column] = isset($cell->v) ? ($types[$column] === 's' ? $strings[(int) $cell->v] : (string) $cell->v) : null;
        }
        if ($rowNumber >= 3 && $rowNumber <= 5) {
            $headers[$rowNumber] = $cells;
            if ($rowNumber === 5) {
                foreach ($headers[3] as $column => $value) {
                    if ($column === 'G' || $value === null) {
                        continue;
                    }
                    $base = json_encode([$date($value), $date($headers[5][$column] ?? null), $headers[4][$column] ?? null]);
                    $ordinal = $seenColumns[$base] ?? 0;
                    $seenColumns[$base] = $ordinal + 1;
                    $columns[$column] = $base.':'.$ordinal;
                }
            }

            continue;
        }
        if (($cells['G'] ?? null) === 'Qty') {
            $current = $products[$position++] ?? throw new RuntimeException('Unexpected product pair.');
            if (($cells['B'] ?? null) !== $current['product'] || ($cells['C'] ?? null) !== $current['cv']
                || $date($cells['E'] ?? null) !== $current['date'] || ($types['B'] ?? null) !== 's') {
                throw new RuntimeException('Product identity, CV, snapshot date or explicit string type changed.');
            }
            $pairs++;
        }
        $item = $cells['G'] ?? '';
        if ($item !== 'Qty' && $item !== 'Cum') {
            continue;
        }
        $offset = $item === 'Qty' ? 0 : 1;
        foreach ($columns as $column => $key) {
            $expectedValue = $current['cells'][$key][$offset] ?? null;
            if ($decimal($cells[$column] ?? null) !== $decimal($expectedValue)) {
                throw new RuntimeException("Qty/Cum mismatch at sheet {$sheetIndex} {$column}{$rowNumber}.");
            }
            if ($expectedValue !== null) {
                $values++;
            }
        }
    }
    $reader->close();
    if ($position !== count($products)) {
        throw new RuntimeException('Product pairs are missing.');
    }
}
$zip->close();
$result = ['status' => 'PASS', 'worksheets' => $sheetIndex, 'product_snapshot_pairs' => $pairs, 'qty_cum_values' => $values];
file_put_contents($directory.'/workbook-regression.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result), PHP_EOL;
