<?php

namespace App\Support\Monthly;

use DateInterval;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\IgnoredErrors;
use Psr\SimpleCache\CacheInterface;
use ReflectionReference;
use RuntimeException;
use Throwable;

final class MonthlySpreadsheetCellCache implements CacheInterface
{
    private mixed $handle;

    private mixed $reader = null;

    private int $fileBytes = 0;

    private bool $pendingWrites = false;

    // The XLSX writer scans cells several times. Cache small file pages rather
    // than re-reading a header and payload through the stream on every hit.
    private const int PAGE_BYTES = 32 * 1024;

    private const int PAGE_LIMIT = 64;

    private const int PAGE_SAMPLE_RECORDS = 4096;

    /** @var array<int, string> Bounded FIFO of immutable append-only file pages. */
    private array $pages = [];

    private bool $pagingDisabled = false;

    private int $pageSampleRecords = 0;

    private int $pageSampleLoads = 0;

    private int $pageHits = 0;

    private int $pageLoads = 0;

    private int $readerSeeks = 0;

    private int $readerBytes = 0;

    // Exact serialized-byte interning. Shared offsets always point to a real
    // immutable record on disk, so dropping these indexes cannot lose a cell.
    private const int CANDIDATE_LIMIT = 4 * 1024 * 1024;

    private const int SHARED_LIMIT = 4 * 1024 * 1024;

    private const int MAX_INTERN_BYTES = 8192;

    /** @var array<string, int> Recent first-occurrence bytes -> disk offset. */
    private array $candidates = [];

    private int $candidateBytes = 0;

    /** @var array<string, int> Confirmed repeated bytes -> disk offset. */
    private array $sharedLookup = [];

    /** @var array<int, string> Confirmed repeated offset -> bytes. */
    private array $sharedRecords = [];

    private int $sharedBytes = 0;

    private int $sharedReads = 0;

    private int $deduplicatedWrites = 0;

    private int $internAttempts = 0;

    private bool $interningDisabled = false;

    // Only detached Cells whose state (including IgnoredErrors) is checked
    // and round-trips exactly can use the fast clone path. Never share a live Cell.
    private const int TEMPLATE_LIMIT = 2 * 1024 * 1024;

    /** @var array<int, Cell> */
    private array $cellTemplates = [];

    /** @var array<int, true> */
    private array $templateRejected = [];

    private int $templateBytes = 0;

    private int $templateClones = 0;

    private int $unserializeReads = 0;

    /** @var array<string, int> */
    private array $offsets = [];

    private readonly ?CompactCellOffsetIndex $compactIndex;

    // Bound the buffer including an allowance for PHP array/key overhead.
    private const int ENTRY_OVERHEAD = 128;

    private const int MEMORY_RESERVE = 96 * 1024 * 1024;

    /** @var array<string, string> Serialized cells, with the same isolation as disk cells. */
    private array $buffer = [];

    private int $bufferBytes = 0;

    private bool $diskOnly = false;

    // The XLSX writer makes repeated full-sheet scans; promotion during those scans
    // replaces the whole bounded cache without improving locality.
    private bool $sequentialSave = false;

    private ?string $lastDiskKey = null;

    private ?string $lastDiskSerialized = null;

    private int $memoryReads = 0;

    private int $diskReads = 0;

    private int $diskWrites = 0;

    private int $evictions = 0;

    private int $unchangedWrites = 0;

    private readonly int $memoryLimit;

    public function __construct(
        private readonly string $path,
        private readonly int $bufferLimit = 32 * 1024 * 1024,
        bool $compactOffsets = false,
    )
    {
        $this->memoryLimit = ini_parse_quantity((string) ini_get('memory_limit'));
        $this->compactIndex = $compactOffsets && PHP_INT_SIZE === 8 ? new CompactCellOffsetIndex : null;
        $this->handle = fopen($path, 'x+b');
        if ($this->handle === false) {
            throw new RuntimeException('Could not create private Monthly cell cache file.');
        }
        // One append stream and one read stream eliminate back-and-forth seeks
        // while retaining the same offset index and serialized cell format.
        $this->reader = fopen($path, 'rb');
        if ($this->reader === false) {
            fclose($this->handle);
            $this->handle = null;
            unlink($path);
            throw new RuntimeException('Could not open private Monthly cell cache for reading.');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (isset($this->buffer[$key])) {
            $this->memoryReads++;

            $serialized = $this->buffer[$key];
            // Move to the end: the most recently accessed cell stays in memory.
            if (! $this->sequentialSave) {
                unset($this->buffer[$key]);
                $this->buffer[$key] = $serialized;
            }

            return $this->decode($serialized);
        }
        $offset = $this->offset($key);
        if ($offset === null) {
            return $default;
        }

        if (isset($this->sharedRecords[$offset])) {
            // Return an independent cell, never the shared template itself.
            $serialized = $this->sharedRecords[$offset];
            $this->sharedReads++;
            $this->lastDiskKey = $key;
            $this->lastDiskSerialized = $serialized;
            $this->releaseIfLowMemory();

            return $this->decodeShared($offset, $serialized);
        }
        $paged = $this->sequentialSave && ! $this->diskOnly && ! $this->pagingDisabled;
        if ($paged) {
            $header = $this->readPaged($offset, 4);
        } else {
            $this->seekReader($offset);
            $header = $this->read(4);
        }
        $length = unpack('Nlength', $header)['length'] ?? null;
        if (! is_int($length) || $length < 1) {
            throw new RuntimeException('Private Monthly cell cache contains an invalid entry.');
        }
        $this->diskReads++;

        $serialized = $paged ? $this->readPaged($offset + 4, $length) : $this->read($length);
        if ($paged) {
            $this->checkPageLocality();
        }
        $this->lastDiskKey = $key;
        $this->lastDiskSerialized = $serialized;
        $this->releaseIfLowMemory();
        // The disk offset is still valid; this read-through entry is clean.
        if (! $this->sequentialSave) {
            $this->remember($key, $serialized);
        }

        return $this->decode($serialized);
    }

    private function decodeShared(int $offset, string $serialized): mixed
    {
        if (isset($this->cellTemplates[$offset])) {
            $this->templateClones++;

            return clone $this->cellTemplates[$offset];
        }
        $value = $this->decode($serialized);
        if ($this->diskOnly || isset($this->templateRejected[$offset])) {
            return $value;
        }

        $cost = 2 * strlen($serialized) + 512;
        if ($this->templateBytes + $cost > self::TEMPLATE_LIMIT
            || ! $value instanceof Cell || $value::class !== Cell::class) {
            $this->templateRejected[$offset] = true;

            return $value;
        }

        // Cell 5.12 always owns IgnoredErrors. Its __clone deep-clones that
        // object and all other non-parent objects. Permit only that one known
        // nested object, with scalar/reference-free state and no live parent.
        if (! $this->safeCellState($value)) {
            $this->templateRejected[$offset] = true;

            return $value;
        }
        try {
            $template = clone $value;
            if (serialize($template) !== $serialized || serialize($value) !== $serialized
                || ! $this->safeCellState($template)
                || $template->getIgnoredErrors() === $value->getIgnoredErrors()) {
                $this->templateRejected[$offset] = true;

                return $this->decode($serialized);
            }
            // Do not expose the template itself; the caller may attach or
            // modify the returned Cell immediately.
            $this->cellTemplates[$offset] = $template;
            $this->templateBytes += $cost;
        } catch (Throwable) {
            $this->templateRejected[$offset] = true;

            return $this->decode($serialized);
        }

        return $value;
    }

    private function safeCellState(Cell $cell): bool
    {
        $properties = (array) $cell;
        $parentKey = "\0".Cell::class."\0parent";
        $ignoredKey = "\0".Cell::class."\0ignoredErrors";
        if (! array_key_exists($parentKey, $properties) || $properties[$parentKey] !== null
            || ! isset($properties[$ignoredKey])
            || ! ($properties[$ignoredKey] instanceof IgnoredErrors)
            || $properties[$ignoredKey]::class !== IgnoredErrors::class
            || ReflectionReference::fromArrayElement($properties, $ignoredKey) !== null
            || ! $this->scalarState((array) $properties[$ignoredKey])) {
            return false;
        }
        unset($properties[$ignoredKey]);

        return $this->scalarState($properties);
    }

    private function scalarState(array $properties, int $depth = 0): bool
    {
        if ($depth > 4) {
            return false;
        }
        foreach ($properties as $key => $value) {
            if (ReflectionReference::fromArrayElement($properties, $key) !== null) {
                return false;
            }
            if (is_array($value)) {
                if (! $this->scalarState($value, $depth + 1)) {
                    return false;
                }
            } elseif ($value !== null && ! is_scalar($value)) {
                return false;
            }
        }

        return true;
    }

    private function decode(string $serialized): mixed
    {
        $this->unserializeReads++;
        $value = unserialize($serialized, ['allowed_classes' => true]);
        if ($value === false) {
            throw new RuntimeException('Private Monthly cell cache entry could not be decoded.');
        }

        return $value;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->releaseIfLowMemory();
        $serialized = serialize($value);
        if (isset($this->buffer[$key]) && $this->buffer[$key] === $serialized) {
            if (! $this->sequentialSave) {
                unset($this->buffer[$key]);
                $this->buffer[$key] = $serialized;
            }
            $this->unchangedWrites++;

            return true;
        }

        if (! isset($this->buffer[$key]) && $this->lastDiskKey === $key
            && $this->lastDiskSerialized === $serialized && $this->offset($key) !== null) {
            $this->unchangedWrites++;

            return true;
        }
        // Invalidate the last-read snapshot before changing the corresponding cell.
        $this->forgetLastDiskRead($key);
        if ($this->reuseDiskRecord($key, $serialized)) {
            $this->removeBuffered($key);

            return true;
        }

        // Only the newest representation is valid. If it fits in RAM, defer disk IO
        // until it is evicted. A missing offset denotes a dirty buffered entry.
        if ($this->remember($key, $serialized)) {
            $this->forgetOffset($key);
        } else {
            $this->append($key, $serialized);
            $this->removeBuffered($key);
        }

        return true;
    }

    private function remember(string $key, string $serialized): bool
    {
        $cost = $this->entryCost($key, $serialized);
        if ($this->diskOnly || $cost > $this->bufferLimit) {
            return false;
        }

        if ($this->sequentialSave) {
            // Keep the resident hot entries, but do not evict them to admit a scan miss.
            $oldCost = isset($this->buffer[$key]) ? $this->entryCost($key, $this->buffer[$key]) : 0;
            if ($oldCost === 0 || $this->bufferBytes - $oldCost + $cost > $this->bufferLimit) {
                return false;
            }
        }
        $this->removeBuffered($key);
        if ($this->bufferBytes + $cost > $this->bufferLimit) {
            // Evict a batch to avoid a full key scan for every individual cell.
            $target = min($this->bufferLimit - $cost, (int) ($this->bufferLimit * 0.90));
            foreach (array_keys($this->buffer) as $oldest) {
                if ($this->bufferBytes <= $target) {
                    break;
                }
                $this->evict($oldest);
            }
        }
        $this->buffer[$key] = $serialized;
        $this->bufferBytes += $cost;

        return true;
    }

    private function evict(string $key): void
    {
        // Clean entries already have a valid disk copy. Dirty ones must be stored first.
        if ($this->offset($key) === null) {
            $this->append($key, $this->buffer[$key]);
        }
        $this->removeBuffered($key);
        $this->evictions++;
    }

    private function entryCost(string $key, string $serialized): int
    {
        return strlen($key) + strlen($serialized) + self::ENTRY_OVERHEAD;
    }

    private function removeBuffered(string $key): void
    {
        if (isset($this->buffer[$key])) {
            $this->bufferBytes -= $this->entryCost($key, $this->buffer[$key]);
            unset($this->buffer[$key]);
        }
    }

    public function releaseIfLowMemory(): void
    {
        if ($this->diskOnly || $this->memoryLimit < 0
            || $this->memoryLimit - memory_get_usage(true) >= self::MEMORY_RESERVE) {
            return;
        }
        // One-way fallback for this workbook. No cell is removed before its disk write succeeds.
        $this->diskOnly = true;
        $this->pages = [];
        $this->clearInterning();
        foreach (array_keys($this->buffer) as $key) {
            $this->evict($key);
        }
        $this->buffer = [];
        gc_mem_caches();
    }

    public function beginSequentialSave(): void
    {
        $this->releaseIfLowMemory();
        $this->sequentialSave = true;
    }

    private function forgetLastDiskRead(string $key): void
    {
        if ($this->lastDiskKey === $key) {
            $this->lastDiskKey = null;
            $this->lastDiskSerialized = null;
        }
    }

    public function statistics(): array
    {
        return [
            'offset_index' => $this->compactIndex?->statistics() ?? ['mode' => 'array', 'entries' => count($this->offsets)],
            'buffer_entries' => count($this->buffer),
            'buffer_estimated_bytes' => $this->bufferBytes,
            'memory_reads' => $this->memoryReads,
            'disk_reads' => $this->diskReads,
            'disk_writes' => $this->diskWrites,
            'evictions' => $this->evictions,
            'unchanged_writes' => $this->unchangedWrites,
            'pressure_fallback' => $this->diskOnly,
            'sequential_save' => $this->sequentialSave,
            'page_cache_entries' => count($this->pages),
            'page_cache_hits' => $this->pageHits,
            'page_cache_loads' => $this->pageLoads,
            'page_cache_fallback' => $this->pagingDisabled,
            'stream_read_seeks' => $this->readerSeeks,
            'stream_read_bytes' => $this->readerBytes,
            'shared_cache_reads' => $this->sharedReads,
            'deduplicated_writes' => $this->deduplicatedWrites,
            'intern_attempts' => $this->internAttempts,
            'interning_fallback' => $this->interningDisabled,
            'shared_cache_entries' => count($this->sharedRecords),
            'shared_cache_estimated_bytes' => $this->sharedBytes,
            'candidate_estimated_bytes' => $this->candidateBytes,
            'template_clones' => $this->templateClones,
            'template_entries' => count($this->cellTemplates),
            'template_rejected' => count($this->templateRejected),
            'template_estimated_bytes' => $this->templateBytes,
            'unserialize_reads' => $this->unserializeReads,
        ];
    }

    private function reuseDiskRecord(string $key, string $serialized): bool
    {
        if ($this->diskOnly || $this->interningDisabled || strlen($serialized) > self::MAX_INTERN_BYTES) {
            return false;
        }
        $this->internAttempts++;
        if ($this->diskWrites >= 8192 && $this->deduplicatedWrites === 0) {
            $this->interningDisabled = true;
            $this->clearInterning();

            return false;
        }
        // PHP string keys compare the entire binary serialization, not just a
        // digest. Different style, value, type or any other byte cannot alias.
        $offset = $this->sharedLookup[$serialized] ?? null;
        if ($offset === null && isset($this->candidates[$serialized])) {
            $offset = $this->candidates[$serialized];
            $cost = 2 * strlen($serialized) + 256;
            if ($this->sharedBytes + $cost <= self::SHARED_LIMIT) {
                unset($this->candidates[$serialized]);
                $this->candidateBytes -= strlen($serialized) + self::ENTRY_OVERHEAD;
                $this->sharedLookup[$serialized] = $offset;
                $this->sharedRecords[$offset] = $serialized;
                $this->sharedBytes += $cost;
            }
        }
        if ($offset === null) {
            return false;
        }

        $this->forgetLastDiskRead($key);
        $this->setOffset($key, $offset);
        $this->deduplicatedWrites++;

        return true;
    }

    private function rememberCandidate(string $serialized, int $offset): void
    {
        if ($this->diskOnly || $this->interningDisabled || strlen($serialized) > self::MAX_INTERN_BYTES) {
            return;
        }
        $cost = strlen($serialized) + self::ENTRY_OVERHEAD;
        if ($this->candidateBytes + $cost > self::CANDIDATE_LIMIT) {
            $target = min(self::CANDIDATE_LIMIT - $cost, (int) (self::CANDIDATE_LIMIT * 0.90));
            while ($this->candidateBytes > $target && $this->candidates !== []) {
                $old = array_key_first($this->candidates);
                $this->candidateBytes -= strlen($old) + self::ENTRY_OVERHEAD;
                unset($this->candidates[$old]);
            }
        }
        $this->candidates[$serialized] = $offset;
        $this->candidateBytes += $cost;
    }

    private function clearInterning(): void
    {
        $this->candidates = [];
        $this->candidateBytes = 0;
        $this->sharedLookup = [];
        $this->sharedRecords = [];
        $this->sharedBytes = 0;
        $this->cellTemplates = [];
        $this->templateRejected = [];
        $this->templateBytes = 0;
    }

    private function append(string $key, string $serialized): void
    {
        if ($this->reuseDiskRecord($key, $serialized)) {
            return;
        }

        // No other method seeks or reads on the append handle.
        $offset = $this->fileBytes;
        $record = pack('N', strlen($serialized)).$serialized;
        $this->write($record);
        $this->fileBytes += strlen($record);
        $this->pendingWrites = true;
        $this->forgetLastDiskRead($key);
        $this->setOffset($key, $offset);
        $this->diskWrites++;
        $this->rememberCandidate($serialized, $offset);
    }

    public function delete(string $key): bool
    {
        $this->forgetLastDiskRead($key);
        $this->removeBuffered($key);
        $this->forgetOffset($key);

        return true;
    }

    public function clear(): bool
    {
        $this->buffer = [];
        $this->bufferBytes = 0;
        $this->offsets = [];
        $this->compactIndex?->clear();
        $this->pages = [];
        $this->clearInterning();
        $this->lastDiskKey = null;
        $this->lastDiskSerialized = null;
        $readerClosed = true;
        if (is_resource($this->reader)) {
            $readerClosed = fclose($this->reader);
        }
        $this->reader = null;
        if (! is_resource($this->handle)) {
            return $readerClosed && (! is_file($this->path) || unlink($this->path));
        }
        $flushed = fflush($this->handle);
        $closed = fclose($this->handle);
        $this->handle = null;
        if (! $readerClosed || ! $flushed || ! $closed) {
            return false;
        }

        return ! is_file($this->path) || unlink($this->path);
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $success = true;
        foreach ($values as $key => $value) {
            $success = $this->set((string) $key, $value, $ttl) && $success;
        }

        return $success;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->buffer[$key]) || $this->offset($key) !== null;
    }

    private function offset(string $key): ?int
    {
        return $this->compactIndex === null
            ? ($this->offsets[$key] ?? null)
            : $this->compactIndex->get($key);
    }

    private function setOffset(string $key, int $offset): void
    {
        if ($this->compactIndex === null) {
            $this->offsets[$key] = $offset;
        } else {
            $this->compactIndex->set($key, $offset);
        }
    }

    private function forgetOffset(string $key): void
    {
        if ($this->compactIndex === null) {
            unset($this->offsets[$key]);
        } else {
            $this->compactIndex->delete($key);
        }
    }

    private function seekReader(int $offset): void
    {
        // Flush before a read miss so the independent reader sees all appended
        // records. Page hits need no flush because existing bytes never change.
        if ($this->pendingWrites) {
            if (! fflush($this->handle)) {
                throw new RuntimeException('Could not flush private Monthly cell cache.');
            }
            $this->pendingWrites = false;
        }
        if (fseek($this->reader, $offset) !== 0) {
            throw new RuntimeException('Could not seek in private Monthly cell cache.');
        }
        $this->readerSeeks++;
    }

    private function checkPageLocality(): void
    {
        if (++$this->pageSampleRecords < self::PAGE_SAMPLE_RECORDS) {
            return;
        }
        // Avoid read amplification if this particular workbook is not scanned
        // with useful locality. Continue with direct record reads in that case.
        if (($this->pageLoads - $this->pageSampleLoads) * 3 > $this->pageSampleRecords) {
            $this->pagingDisabled = true;
            $this->pages = [];
        }
        $this->pageSampleRecords = 0;
        $this->pageSampleLoads = $this->pageLoads;
    }

    private function readPaged(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 1 || $offset > $this->fileBytes - $length) {
            throw new RuntimeException('Invalid private Monthly cell cache record range.');
        }
        // Most serialized cells fit within one page. The loop also handles
        // headers/payloads crossing a boundary and large individual cells.
        $result = '';
        while ($length > 0) {
            $pageIndex = intdiv($offset, self::PAGE_BYTES);
            $pageStart = $pageIndex * self::PAGE_BYTES;
            $local = $offset - $pageStart;
            $take = min($length, self::PAGE_BYTES - $local);
            $page = $this->pages[$pageIndex] ?? null;
            if ($page === null || strlen($page) < $local + $take) {
                // An earlier partial tail page may have grown since it was read.
                // Full pages never change, even while the writer appends.
                $this->seekReader($pageStart);
                $page = $this->read(min(self::PAGE_BYTES, $this->fileBytes - $pageStart));
                if (! isset($this->pages[$pageIndex]) && count($this->pages) >= self::PAGE_LIMIT) {
                    unset($this->pages[array_key_first($this->pages)]);
                }
                $this->pages[$pageIndex] = $page;
                $this->pageLoads++;
            } else {
                $this->pageHits++;
            }
            $result .= substr($page, $local, $take);
            $offset += $take;
            $length -= $take;
        }

        return $result;
    }

    private function read(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->reader, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Could not read private Monthly cell cache entry.');
            }
            $data .= $chunk;
            $this->readerBytes += strlen($chunk);
        }

        return $data;
    }

    private function write(string $data): void
    {
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $result = fwrite($this->handle, substr($data, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Could not write private Monthly cell cache entry.');
            }
            $written += $result;
        }
    }
}
