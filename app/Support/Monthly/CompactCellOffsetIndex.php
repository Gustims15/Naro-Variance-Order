<?php

namespace App\Support\Monthly;

use InvalidArgumentException;

/**
 * Same cache key -> file offset mapping, with compact storage for dense
 * PhpSpreadsheet 5.12 worksheet coordinates. Unrecognized keys stay exact.
 */
final class CompactCellOffsetIndex
{
    private const int SIDE = 16;

    private const int SLOT_BYTES = 8;

    private const int PAGE_BYTES = self::SIDE * self::SIDE * self::SLOT_BYTES;

    private const int PROMOTE_AT = 32;

    /** @var array<string, array<int, array<int, int>|string>> */
    private array $sheets = [];

    /** @var array<string, int> */
    private array $fallback = [];

    private ?string $lastKey = null;

    /** @var null|array{string, int, int} */
    private ?array $lastAddress = null;

    /** @return null|array{string, int, int} */
    private function address(string $key): ?array
    {
        if ($key === $this->lastKey) {
            return $this->lastAddress;
        }
        $this->lastKey = $key;
        $this->lastAddress = null;

        // The non-memory cache prefix is uniqid('phpspreadsheet.', true).'.'.
        // Do not normalize arbitrary PSR cache keys or invalid coordinates.
        if (! preg_match('/\A(phpspreadsheet\.[0-9a-f]{13}[0-9]?\.[0-9]{8}\.)([A-Z]{1,3})([1-9][0-9]{0,6})\z/D', $key, $parts)) {
            return null;
        }
        $row = (int) $parts[3];
        $column = 0;
        for ($i = 0, $length = strlen($parts[2]); $i < $length; $i++) {
            $column = $column * 26 + ord($parts[2][$i]) - 64;
        }
        if ($row > 1_048_576 || $column > 16_384) {
            return null;
        }
        --$row;
        --$column;
        $page = intdiv($row, self::SIDE) * intdiv(16_384, self::SIDE) + intdiv($column, self::SIDE);
        $slot = ($row % self::SIDE) * self::SIDE + ($column % self::SIDE);

        return $this->lastAddress = [$parts[1], $page, $slot];
    }

    public function get(string $key): ?int
    {
        $address = $this->address($key);
        if ($address === null) {
            return $this->fallback[$key] ?? null;
        }
        [$sheet, $page, $slot] = $address;
        if (! isset($this->sheets[$sheet][$page])) {
            return null;
        }
        $data = $this->sheets[$sheet][$page];
        if (is_array($data)) {
            return $data[$slot] ?? null;
        }
        $encoded = unpack('Poffset', $data, $slot * self::SLOT_BYTES)['offset'];

        return $encoded === 0 ? null : $encoded - 1;
    }

    public function set(string $key, int $offset): void
    {
        if ($offset < 0 || $offset === PHP_INT_MAX) {
            throw new InvalidArgumentException('Invalid private cell cache offset.');
        }
        $address = $this->address($key);
        if ($address === null) {
            $this->fallback[$key] = $offset;

            return;
        }
        [$sheet, $page, $slot] = $address;
        $data = &$this->sheets[$sheet][$page];
        if ($data === null) {
            $data = [];
        }
        if (is_array($data)) {
            $data[$slot] = $offset;
            // Sparse pages keep small arrays, avoiding large empty allocations.
            if (count($data) < self::PROMOTE_AT) {
                return;
            }
            $packed = str_repeat("\0", self::PAGE_BYTES);
            foreach ($data as $position => $value) {
                self::writeSlot($packed, $position, $value + 1);
            }
            $data = $packed;

            return;
        }
        self::writeSlot($data, $slot, $offset + 1);
    }

    public function delete(string $key): void
    {
        $address = $this->address($key);
        if ($address === null) {
            unset($this->fallback[$key]);

            return;
        }
        [$sheet, $page, $slot] = $address;
        if (! isset($this->sheets[$sheet][$page])) {
            return;
        }
        $data = &$this->sheets[$sheet][$page];
        if (is_array($data)) {
            unset($data[$slot]);
            if ($data === []) {
                unset($this->sheets[$sheet][$page]);
            }

            return;
        }
        // Zero means absent; file offset 0 is encoded as 1.
        self::writeSlot($data, $slot, 0);
    }

    private static function writeSlot(string &$data, int $slot, int $encoded): void
    {
        $bytes = pack('P', $encoded);
        $start = $slot * self::SLOT_BYTES;
        // Update in-place; substr_replace would copy the entire page per cell.
        for ($i = 0; $i < self::SLOT_BYTES; $i++) {
            $data[$start + $i] = $bytes[$i];
        }
    }

    public function clear(): void
    {
        $this->sheets = $this->fallback = [];
        $this->lastKey = null;
        $this->lastAddress = null;
    }

    public function statistics(): array
    {
        $packed = $sparse = $sparseEntries = 0;
        foreach ($this->sheets as $pages) {
            foreach ($pages as $data) {
                if (is_string($data)) {
                    $packed++;
                } else {
                    $sparse++;
                    $sparseEntries += count($data);
                }
            }
        }

        return [
            'mode' => 'compact',
            'packed_pages' => $packed,
            'packed_payload_bytes' => $packed * self::PAGE_BYTES,
            'sparse_pages' => $sparse,
            'sparse_entries' => $sparseEntries,
            'fallback_entries' => count($this->fallback),
        ];
    }
}
