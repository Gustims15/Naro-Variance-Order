<?php

namespace App\Support\Monthly;

use App\Models\User;
use App\Support\Exports\ExcelReportNumbers;
use App\Support\Exports\ExportFiles;
use App\Support\Exports\ExportRejected;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class MonthlySummaryExcelReportGenerator
{
    private const string QTY_FORMAT = '#,##0.###;[Red]-#,##0.###;0';

    private const string PERCENT_FORMAT = '0%;[Red]-0%;0%';

    public function __construct(private readonly MonthlySummaryDataProvider $provider) {}

    public function generate(User $actor, array $filters, ?callable $progress = null): array
    {
        $started = hrtime(true);
        $data = $this->provider->aggregate($actor, $filters);
        $aggregateMs = (hrtime(true) - $started) / 1e6;
        if ($progress !== null) {
            $progress(1);
        }
        $name = 'monthly-summary-'.bin2hex(random_bytes(16)).'.xlsx';
        $relative = 'exports/'.$name;
        $destination = ExportFiles::path($relative);
        $directory = dirname($destination);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create private export directory.');
        }
        $temporary = $destination.'.tmp';
        $book = new Spreadsheet;
        try {
            $writeStarted = hrtime(true);
            $this->writeWorkbook($book, $data);
            $writeMs = (hrtime(true) - $writeStarted) / 1e6;
            if ($progress !== null) {
                $progress(2);
            }
            $saveStarted = hrtime(true);
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->save($temporary);
            unset($writer);
            $saveMs = (hrtime(true) - $saveStarted) / 1e6;
            $size = filesize($temporary);
            if ($size === false || $size < 1) {
                throw new RuntimeException('Monthly Summary workbook was not written.');
            }
            if ($progress !== null) {
                $progress(3);
            }
            if (! rename($temporary, $destination)) {
                throw new RuntimeException('Could not publish Monthly Summary workbook.');
            }

            Log::info('Monthly Summary workbook timing.', [
                'group_count' => count($data['groups']),
                'month_count' => count($data['months']),
                'data_rows' => array_sum(array_map(static fn (array $group): int => count($group['rows']), $data['groups'])),
                'aggregate_ms' => round($aggregateMs, 3),
                'cell_writing_styling_ms' => round($writeMs, 3),
                'save_xlsx_ms' => round($saveMs, 3),
                'total_ms' => round((hrtime(true) - $started) / 1e6, 3),
                'peak_allocated_bytes' => memory_get_peak_usage(true),
                'memory_limit' => ini_get('memory_limit'),
            ]);

            return ['FilePath' => $relative, 'FileName' => $name, 'FileSize' => $size, 'ReportType' => 'MONTHLY_SUMMARY'];
        } finally {
            $book->disconnectWorksheets();
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** Public for renderer regression tests; the source is an already aggregated contract. */
    public function writeWorkbook(Spreadsheet $book, array $data): void
    {
        $months = $data['months'];
        $dateCol = 'C';
        $moCol = 'D';
        $firstMonth = 5;
        $lastColIndex = $firstMonth + count($months) - 1;
        $rowCount = 1 + 2 * max(0, count($data['groups']) - 1);
        foreach ($data['groups'] as $group) {
            $rowCount += count($group['rows']) + 2;
        }
        // Fail explicitly instead of truncating any data or exhausting a worker.
        if ($lastColIndex > 16384 || $rowCount > 1048576 || $rowCount * $lastColIndex > 500000) {
            throw new ExportRejected('Monthly Summary terlalu besar. Persempit rentang bulan atau Family.');
        }
        $lastCol = Coordinate::stringFromColumnIndex($lastColIndex);
        $monthCol = Coordinate::stringFromColumnIndex($firstMonth);
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11)->getColor()->setRGB('000000');
        $book->getProperties()->setCreator('NORA-PPC')->setTitle('Monthly Summary Report');
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Monthly Summary');
        $sheet->setShowGridlines(false);
        $headers = ['CAR MODEL', 'FAMILY', 'SR ISSUE DATE', 'Monthly'];
        foreach ($headers as $i => $header) {
            $this->text($sheet, Coordinate::stringFromColumnIndex($i + 1).'1', $header);
        }
        $numbers = array_map(static fn (string $month): int => (int) substr($month, 5, 2), $months);
        $repeated = count(array_unique($numbers)) !== count($numbers);
        foreach ($months as $i => $month) {
            $column = Coordinate::stringFromColumnIndex($firstMonth + $i);
            if ($repeated) {
                $this->text($sheet, $column.'1', $numbers[$i].'/'.substr($month, 0, 4));
            } else {
                $sheet->setCellValueExplicit($column.'1', $numbers[$i], DataType::TYPE_NUMERIC);
            }
            $sheet->getColumnDimension($column)->setWidth($repeated ? 14 : 13);
        }
        $sheet->getColumnDimension('A')->setWidth(17);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension($dateCol)->setWidth(17);
        $sheet->getColumnDimension($moCol)->setWidth(12);
        $sheet->getRowDimension(1)->setRowHeight(25);
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '000000']]],
        ]);
        $sheet->getStyle("{$moCol}1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C8EAF5');
        $sheet->freezePane($monthCol.'2');

        $row = 2;
        foreach ($data['groups'] as $group) {
            $first = $row;
            foreach ($group['rows'] as $item) {
                $this->text($sheet, 'A'.$row, $group['model']);
                $this->text($sheet, 'B'.$row, $group['family'] ?? 'N/A');
                $sheet->setCellValueExplicit($dateCol.$row, Date::PHPToExcel(new \DateTimeImmutable($item['date'].'T00:00:00Z')), DataType::TYPE_NUMERIC);
                if ($item['mo']) {
                    $this->text($sheet, $moCol.$row, 'MO');
                }
                foreach ($months as $i => $month) {
                    $cell = Coordinate::stringFromColumnIndex($firstMonth + $i).$row;
                    ExcelReportNumbers::write($sheet, $cell, $item['qty'][$month] ?? null);
                    $coverage = $item['coverage'][$month] ?? null;
                    if ($coverage !== null && $coverage['known'] < $coverage['total']) {
                        $this->note($sheet, $cell, 'Qty tersedia: '.$coverage['known'].' dari '.$coverage['total'].' detail order.');
                    }
                }
                $sheet->getRowDimension($row)->setRowHeight(20);
                $row++;
            }
            $last = $row - 1;
            $sheet->getStyle("{$dateCol}{$first}:{$dateCol}{$last}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C8FAFA');
            $sheet->getStyle("{$dateCol}{$first}:{$dateCol}{$last}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getStyle("{$dateCol}{$first}:{$moCol}{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $this->text($sheet, $dateCol.$row, 'Diff QTY');
            $this->text($sheet, $dateCol.($row + 1), 'Diff %');
            foreach ($months as $i => $month) {
                $col = Coordinate::stringFromColumnIndex($firstMonth + $i);
                [$delta, $rate] = $group['diff'][$month];
                $partial = false;
                foreach ($group['diff_rows'][$month] as $index) {
                    $coverage = $group['rows'][$index]['coverage'][$month] ?? null;
                    $partial = $partial || ($coverage !== null && $coverage['known'] < $coverage['total']);
                }
                foreach ([[$row, $delta, false], [$row + 1, $rate, true]] as [$r, $value, $percent]) {
                    if ($value === null) {
                        $this->text($sheet, $col.$r, 'N/A');
                    } else {
                        ExcelReportNumbers::write($sheet, $col.$r, $value, $percent);
                        if ($partial) {
                            $this->note($sheet, $col.$r, 'Perbandingan Qty tersedia pada dua SR Issue Date terakhir; terdapat Qty kosong.');
                        }
                    }
                }
            }
            $sheet->getStyle("{$monthCol}{$first}:{$lastCol}{$row}")->getNumberFormat()->setFormatCode(self::QTY_FORMAT);
            $sheet->getStyle("{$monthCol}".($row + 1).":{$lastCol}".($row + 1))->getNumberFormat()->setFormatCode(self::PERCENT_FORMAT);
            $sheet->getStyle("{$monthCol}{$first}:{$lastCol}".($row + 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("A{$row}:{$lastCol}".($row + 1))->getFont()->setBold(true);
            $sheet->getStyle("A{$first}:{$lastCol}".($row + 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            foreach ($group['rows'] as $offset => $item) {
                if ($item['mo']) {
                    $moRow = $first + $offset;
                    $sheet->getStyle("A{$moRow}:{$lastCol}{$moRow}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM);
                }
            }
            // Leave two completely untouched rows between group blocks.
            $row += 4;
        }
    }

    private function note(Worksheet $sheet, string $cell, string $message): void
    {
        $comment = $sheet->getComment($cell);
        $comment->setAuthor('NORA-PPC');
        $comment->getText()->createTextRun($message);
    }

    private function text(Worksheet $sheet, string $cell, string $text): void
    {
        $sheet->setCellValueExplicit($cell, $text, DataType::TYPE_STRING);
    }
}
