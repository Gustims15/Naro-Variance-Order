<?php

namespace App\Support\Exports;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;
use ZipArchive;

final class WeeklyQuantityStream
{
    private array $paths = [];
    private array $sheets = [];
    private mixed $handle = null;
    private array $hashes = [];
    private array $used = [];
    private array $remap = [];
    private int $active = 0;
    private int $lastRow = 0;
    private int $cells = 0;
    private int $completeRows = 0;
    private string $buffer = '';

    public function __construct(private readonly string $directory) {}

    public function count(): int
    {
        return $this->cells;
    }

    private function path(): string
    {
        $path = $this->directory.DIRECTORY_SEPARATOR.'xlsx-'.bin2hex(random_bytes(16)).'.tmp';
        $this->paths[] = $path;

        return $path;
    }

    private function finish(): void
    {
        if (is_resource($this->handle)) {
            $this->flushBuffer();
            $ok = fflush($this->handle);
            if (! fclose($this->handle) || ! $ok) {
                throw new RuntimeException('Could not flush Excel XML.');
            }
        }
        $this->handle = null;
    }

    private function write(string $bytes): void
    {
        $this->buffer .= $bytes;
        if (strlen($this->buffer) >= 262144) {
            $this->flushBuffer();
        }
    }

    private function flushBuffer(): void
    {
        if ($this->buffer === '') {
            return;
        }
        if (fwrite($this->handle, $this->buffer) !== strlen($this->buffer)) {
            throw new RuntimeException('Incomplete Excel XML write.');
        }
        $this->buffer = '';
    }

    public function append(int $sheet, int $row, string $xml, int $count, string $prefix = ''): void
    {
        if ($sheet !== $this->active) {
            if ($sheet <= $this->active) {
                throw new RuntimeException('Unexpected Excel worksheet sequence.');
            }
            $this->finish();
            $path = $this->path();
            $this->handle = fopen($path, 'xb');
            if (! $this->handle) {
                throw new RuntimeException('Cannot open Excel quantity stream.');
            }
            $this->sheets[$sheet] = [$path, 0];
            $this->active = $sheet;
            $this->lastRow = 0;
        }
        if ($row <= $this->lastRow || $row < 6 || $count < 1) {
            throw new RuntimeException('Unexpected Excel quantity row.');
        }
        $this->write($row."\t".$prefix."\t".$xml."\n");
        $this->lastRow = $row;
        $this->sheets[$sheet][1]++;
        $this->cells += $count;
    }

    public function completeRow(int $sheet, int $row, string $xml, int $count): void
    {
        $this->append($sheet, $row, $xml, $count, '!');
        $this->completeRows++;
    }

    public function completeRowCount(): int
    {
        return $this->completeRows;
    }

    public function useStyle(int $index): void
    {
        $this->used[$index] = true;
    }

    public function rememberStyles(Spreadsheet $book): void
    {
        foreach ($book->getCellXfCollection() as $index => $style) {
            $this->hashes[$index] = $style->getHashCode();
        }
    }

    public function merge(string $file, Spreadsheet $book): void
    {
        $this->finish();
        if ($this->sheets === []) {
            return;
        }
        $positions = [];
        foreach ($book->getCellXfCollection() as $index => $style) {
            $positions[$style->getHashCode()] = $index;
        }
        foreach ($this->used as $index => $_) {
            $hash = $this->hashes[$index] ?? null;
            if (! isset($positions[$hash])) {
                throw new RuntimeException('Missing Excel quantity style.');
            }
            if ($positions[$hash] !== $index) {
                $this->remap[' s="'.$index.'"'] = ' s="'.$positions[$hash].'"';
            }
        }
        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Cannot open Excel workbook.');
        }
        try {
            foreach ($this->sheets as $number => [$path, $rows]) {
                $entry = 'xl/worksheets/sheet'.$number.'.xml';
                $size = $zip->statName($entry)['size'] ?? null;
                $input = $zip->getStream($entry);
                $data = fopen($path, 'rb');
                $output = $this->path();
                try {
                    $this->handle = fopen($output, 'xb');
                    if (! $input || ! $data || ! $this->handle || ! is_int($size)) {
                        throw new RuntimeException('Cannot read Excel worksheet.');
                    }
                    $width = $book->getSheet($number - 1)->getHighestColumn();
                    $this->combine($input, $data, $rows, $size, $width);
                    $this->finish();
                } finally {
                    if (is_resource($input)) {
                        fclose($input);
                    }
                    if (is_resource($data)) {
                        fclose($data);
                    }
                }
                if (! $zip->addFile($output, $entry, 0, 0, ZipArchive::FL_OVERWRITE)
                    || ! $zip->setCompressionName($entry, ZipArchive::CM_DEFLATE, 2)) {
                    throw new RuntimeException('Cannot replace Excel worksheet.');
                }
            }
        } catch (\Throwable $error) {
            $zip->unchangeAll();
            $zip->close();
            throw $error;
        }
        if (! $zip->close()) {
            throw new RuntimeException('Cannot complete Excel workbook.');
        }
    }

    private function combine($input, $data, int $expected, int $size, string $width): void
    {
        $columns = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($width);
        $buffer = '';
        $read = $written = $last = 0;
        $next = fgets($data);
        while (! feof($input)) {
            $chunk = fread($input, 131072);
            if ($chunk === false || ($chunk === '' && ! feof($input))) {
                throw new RuntimeException('Incomplete Excel worksheet read.');
            }
            $read += strlen($chunk);
            $buffer .= $chunk;
            $start = 0;
            while ($next !== false && ($end = strpos($buffer, '</row>', $start)) !== false) {
                $part = substr($buffer, $start, $end - $start);
                $start = $end + 6;
                $offset = strrpos($part, '<row ');
                if ($offset === false || ! preg_match('/^<row\b[^>]*\br="(\d+)"[^>]*>/', substr($part, $offset), $match)) {
                    throw new RuntimeException('Unexpected Excel row markup.');
                }
                $row = (int) $match[1];
                while ($next !== false && (int) $next < $row) {
                    $missing = (int) $next;
                    $marker = $missing."\t!\t";
                    if ($missing <= $last || ! str_starts_with($next, $marker) || ! str_ends_with($next, "\n")) {
                        throw new RuntimeException('Missing Excel row or invalid sequence.');
                    }
                    $cells = substr($next, strlen($marker), -1);
                    if ($this->remap !== []) {
                        $cells = strtr($cells, $this->remap);
                    }
                    if ($offset > 0) {
                        $this->write(substr($part, 0, $offset));
                        $part = substr($part, $offset);
                        $offset = 0;
                    }
                    $this->write('<row r="'.$missing.'" spans="1:'.$columns.'">'.$cells.'</row>');
                    $last = $missing;
                    $written++;
                    $next = fgets($data);
                }
                $last = $row;
                if ($next !== false && $row === (int) $next) {
                    if (str_starts_with($next, $row."\t!\t")) {
                        if (! str_ends_with($next, "\n") || trim(substr($part, $offset + strlen($match[0]))) !== '') {
                            throw new RuntimeException('Conflicting Excel row content.');
                        }
                        $cells = substr($next, strlen((string) $row) + 3, -1);
                        $part .= $this->remap === [] ? $cells : strtr($cells, $this->remap);
                        $this->write($part.'</row>');
                        $written++;
                        $next = fgets($data);
                        continue;
                    }
                    if (! str_starts_with($next, $row."\t") || ! str_ends_with($next, "\n")
                        || ! str_contains($part, 'r="G'.$row.'"')) {
                        throw new RuntimeException('Excel quantity row is incomplete.');
                    }
                    $tag = preg_replace('/ spans="[^"]*"/', ' spans="1:'.$columns.'"', $match[0]);
                    $part = substr_replace($part, $tag, $offset, strlen($match[0]));
                    $values = substr($next, strlen((string) $row) + 1, -1);
                    if ($this->remap !== []) {
                        $values = strtr($values, $this->remap);
                    }
                    [$prefix, $values] = explode("\t", $values, 2);
                    $anchor = strpos($part, 'r="G'.$row.'"', $offset);
                    $close = $anchor === false ? false : strpos($part, '</c>', $anchor);
                    if ($close === false) {
                        throw new RuntimeException('Missing column G in export template.');
                    }
                    $part = substr_replace($part, $values, $close + 4, 0);
                    if ($prefix !== '') {
                        $beforeG = strrpos(substr($part, 0, $anchor), '<c ');
                        if ($beforeG === false || $beforeG <= $offset) {
                            throw new RuntimeException('Missing Excel identity anchor.');
                        }
                        $part = substr_replace($part, $prefix, $beforeG, 0);
                    }
                    $written++;
                    $next = fgets($data);
                }
                $this->write($part.'</row>');
            }
            $buffer = substr($buffer, $start);
            if ($next === false) {
                $this->write($buffer);
                $buffer = '';
            } elseif (strlen($buffer) > 16777216) {
                throw new RuntimeException('Excel template row exceeds the streaming limit.');
            }
        }
        if ($read !== $size || $written !== $expected || $next !== false || ! feof($data)) {
            throw new RuntimeException('Excel worksheet integrity check failed.');
        }
    }

    public function clear(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->buffer = '';
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}
