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

    public function generate(User $actor, array $filters, ?callable $progress = null, ?string $sheetTitle = null): array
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
            if ($sheetTitle !== null) {
                $book->getActiveSheet()->setTitle($sheetTitle);
            }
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
                'summary_writer' => 'v6',
                'with_cv' => $data['with_cv'] ?? false,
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

    public function writeWorkbook(Spreadsheet $book, array $data): void
    {
        $months = $data['months'];
        $withCv = $data['with_cv'] ?? false;
        $dateCol = $withCv ? 'D' : 'C';
        $moCol = $withCv ? 'E' : 'D';
        $firstMonth = $withCv ? 6 : 5;
        $lastColIndex = $firstMonth + count($months) - 1;
        $rowCount = count($data['groups']) + 4 * max(0, count($data['groups']) - 1);
        foreach ($data['groups'] as $group) {
            $rowCount += count($group['rows']) + 2;
        }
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
        $headers = ['CAR MODEL', 'FAMILY', ...($withCv ? ['CV'] : []), 'SR ISSUE DATE', 'CUST'];
        $numbers = array_map(static fn (string $month): int => (int) substr($month, 5, 2), $months);
        $repeated = count(array_unique($numbers)) !== count($numbers);
        $monthColumns = [];
        foreach ($months as $i => $month) {
            $column = $monthColumns[$i] = Coordinate::stringFromColumnIndex($firstMonth + $i);
            $sheet->getColumnDimension($column)->setWidth($repeated ? 14 : 13);
        }
        $sheet->getColumnDimension('A')->setWidth(17);
        $sheet->getColumnDimension('B')->setWidth(18);
        if ($withCv) {
            $sheet->getColumnDimension('C')->setWidth(24);
        }
        $sheet->getColumnDimension($dateCol)->setWidth(17);
        $sheet->getColumnDimension($moCol)->setWidth(12);

        $row = 1;
        $dates = $template = [];
        $lastLayout = null;
        $letters = array_map(Coordinate::stringFromColumnIndex(...), range(1, $lastColIndex));
        foreach ($data['groups'] as $group) {
            $headerRow = $row;
            $layout = array_column($group['rows'], 'mo');
            $reuse = $template !== [] && $lastLayout === $layout;
            foreach ($headers as $i => $header) {
                $this->text($sheet, Coordinate::stringFromColumnIndex($i + 1).$row, $header);
            }
            foreach ($months as $i => $month) {
                $column = $monthColumns[$i];
                if ($repeated) {
                    $this->text($sheet, $column.$row, $numbers[$i].'/'.substr($month, 0, 4));
                } else {
                    $sheet->setCellValueExplicit($column.$row, $numbers[$i], DataType::TYPE_NUMERIC);
                }
            }
            $sheet->getRowDimension($row)->setRowHeight(25);
            if (! $reuse) {
                $sheet->getStyle("A{$row}:{$lastCol}{$row}")->applyFromArray([
                    'font' => ['bold' => true],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '000000']]],
                ]);
                $sheet->getStyle("{$moCol}{$row}:{$lastCol}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C8EAF5');
            }
            $row++;
            $first = $row;
            foreach ($group['rows'] as $item) {
                $this->text($sheet, 'A'.$row, $group['model']);
                $this->text($sheet, 'B'.$row, $group['family'] ?? 'N/A');
                if ($withCv) {
                    $this->text($sheet, 'C'.$row, match ($group['cv_state']) {
                        1 => $group['cv'], 2 => 'N/A (CV ganda)', default => 'N/A (tanpa CV)',
                    });
                }
                $sheet->setCellValueExplicit($dateCol.$row, ($dates[$item['date']] ??= Date::PHPToExcel(new \DateTimeImmutable($item['date'].'T00:00:00Z'))), DataType::TYPE_NUMERIC);
                if ($item['mo']) {
                    $this->text($sheet, $moCol.$row, 'MO');
                }
                foreach ($months as $i => $month) {
                    $cell = $monthColumns[$i].$row;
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
            if (! $reuse) {
                $sheet->getStyle("{$dateCol}{$first}:{$dateCol}{$last}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C8FAFA');
                $sheet->getStyle("{$dateCol}{$first}:{$dateCol}{$last}")->getNumberFormat()->setFormatCode('m/d');
                $sheet->getStyle("{$dateCol}{$first}:{$moCol}{$last}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
            $this->text($sheet, $dateCol.$row, 'Diff QTY');
            $this->text($sheet, $dateCol.($row + 1), 'Diff %');
            foreach ($months as $i => $month) {
                $col = $monthColumns[$i];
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
            if ($reuse) {
                foreach ($template as $offset => $styles) {
                    $line = $headerRow + $offset;
                    foreach ($styles as $letter => $index) {
                        $sheet->getCell($letter.$line)->setXfIndex($index);
                    }
                }
            } else {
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
                $lastLayout = $layout;
                $template = [];
                if (($row + 2 - $headerRow) * $lastColIndex <= 16384) {
                    for ($line = $headerRow; $line <= $row + 1; $line++) {
                        foreach ($letters as $letter) {
                            $address = $letter.$line;
                            if ($sheet->cellExists($address)) {
                                $template[$line - $headerRow][$letter] = $sheet->getCell($address)->getXfIndex();
                            }
                        }
                    }
                }
            }
            $row += 6;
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
