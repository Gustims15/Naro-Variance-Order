<?php

namespace App\Support\Exports;

use PDO;
use PDOStatement;
use RuntimeException;

final class WeeklyRowReader
{
    private const array FIELDS = [
        'CarModelId', 'CarModelName', 'ProductNo', 'SnapshotVersionId', 'ProductId',
        'SourceCarName', 'CvCode', 'Family', 'SnapshotDate', 'Classification', 'ReviewReason', 'ActualUntilDate',
    ];

    private mixed $file;
    private array $offsets = [];
    private int $lastKey = 0;
    private array $header = [];

    public function __construct()
    {
        $this->file = fopen('php://temp/maxmemory:16777216', 'w+b');
        if (! $this->file) {
            throw new RuntimeException('Weekly identity storage unavailable.');
        }
    }

    public function load(PDOStatement $statement): void
    {
        if ($statement->columnCount() !== 13) {
            throw new RuntimeException('Unexpected Weekly identity projection.');
        }
        while (($record = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            $this->add($record);
        }
        do {
            if (! $statement->nextRowset()) {
                throw new RuntimeException('Missing Weekly details.');
            }
        } while ($statement->columnCount() === 0);
        if ($statement->columnCount() !== 1) {
            throw new RuntimeException('Unexpected Weekly detail projection.');
        }
    }

    public function add(array $record): void
    {
        $id = (int) array_shift($record);
        if ($id !== count($this->offsets) + 1 || count($record) !== count(self::FIELDS)) {
            throw new RuntimeException('Invalid Weekly identity sequence.');
        }
        $offset = ftell($this->file);
        $encoded = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n";
        if ($offset === false || fwrite($this->file, $encoded) !== strlen($encoded)) {
            throw new RuntimeException('Could not store Weekly identity.');
        }
        $this->offsets[] = $offset;
    }

    public function key(): int
    {
        return $this->lastKey;
    }

    public function expand(string $record): array
    {
        $fields = explode('|', $record, 10);
        if (count($fields) !== 10 || ! in_array($fields[1], ['0', '1', '2'], true)
            || ($fields[9] !== '0' && ! str_starts_with($fields[9], '1'))) {
            throw new RuntimeException('Invalid Weekly detail fields.');
        }
        [$id, $kind, $order, $etd, $qty, $cum, $issue, $actual, $actualEtd, $sr] = $fields;
        $key = (int) $id;
        if ($key < 1 || ! isset($this->offsets[$key - 1])) {
            throw new RuntimeException('Unknown Weekly identity.');
        }
        if ($key !== $this->lastKey) {
            if (fseek($this->file, $this->offsets[$key - 1]) !== 0 || ($line = fgets($this->file)) === false) {
                throw new RuntimeException('Cannot read Weekly identity.');
            }
            $this->header = array_combine(self::FIELDS, json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            $this->lastKey = $key;
        }
        return $this->header + [
            'EntryKind' => (int) $kind,
            'OrderDetailId' => $order === '' ? null : (int) $order,
            'SrNumber' => $sr === '0' ? null : substr($sr, 1),
            'EtdPort' => $etd === '' ? null : $etd,
            'OriginalQty' => $qty === '' ? null : $qty,
            'OriginalCum' => $cum === '' ? null : $cum,
            'SrIssueDate' => $issue === '' ? null : $issue,
            'ActualVarianceDetailId' => $actual === '' ? null : (int) $actual,
            'ActualEtdPort' => $actualEtd === '' ? null : $actualEtd,
        ];
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        $this->offsets = [];
    }
}
