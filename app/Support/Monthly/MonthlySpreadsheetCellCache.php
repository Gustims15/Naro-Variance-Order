<?php

namespace App\Support\Monthly;

use DateInterval;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class MonthlySpreadsheetCellCache implements CacheInterface
{
    private mixed $handle;

    /** @var array<string, int> */
    private array $offsets = [];

    public function __construct(private readonly string $path)
    {
        $this->handle = fopen($path, 'x+b');
        if ($this->handle === false) {
            throw new RuntimeException('Could not create private Monthly cell cache file.');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! array_key_exists($key, $this->offsets)) {
            return $default;
        }

        if (fseek($this->handle, $this->offsets[$key]) !== 0) {
            throw new RuntimeException('Could not seek in private Monthly cell cache.');
        }
        $header = $this->read(4);
        $length = unpack('Nlength', $header)['length'] ?? null;
        if (! is_int($length) || $length < 1) {
            throw new RuntimeException('Private Monthly cell cache contains an invalid entry.');
        }
        $value = unserialize($this->read($length), ['allowed_classes' => true]);
        if ($value === false) {
            throw new RuntimeException('Private Monthly cell cache entry could not be decoded.');
        }

        return $value;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $serialized = serialize($value);
        if (fseek($this->handle, 0, SEEK_END) !== 0) {
            throw new RuntimeException('Could not append to private Monthly cell cache.');
        }
        $offset = ftell($this->handle);
        if ($offset === false) {
            throw new RuntimeException('Could not locate private Monthly cell cache entry.');
        }
        $this->write(pack('N', strlen($serialized)).$serialized);
        $this->offsets[$key] = $offset;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->offsets[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->offsets = [];
        if (! is_resource($this->handle)) {
            return ! is_file($this->path) || unlink($this->path);
        }
        $flushed = fflush($this->handle);
        $closed = fclose($this->handle);
        $this->handle = null;
        if (! $flushed || ! $closed) {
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
        return array_key_exists($key, $this->offsets);
    }

    private function read(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($this->handle, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Could not read private Monthly cell cache entry.');
            }
            $data .= $chunk;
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
