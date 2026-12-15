<?php

namespace App\Support\Exports;

use Throwable;

/** Constant-size snapshots at phase boundaries; no cell scans or external processes. */
final class ExportPerformanceDiagnostics
{
    private static int $workbookSequence = 0;

    private array $initial;

    private array $previous;

    private array $phases = [];

    private string $phase = 'setup';

    private int $sequence;

    public function __construct()
    {
        $this->sequence = ++self::$workbookSequence;
        $this->initial = $this->previous = $this->snapshot();
    }

    public function phase(string $phase): void
    {
        $now = $this->snapshot();
        $this->phases[$this->phase] = $this->delta($this->previous, $now);
        $this->previous = $now;
        $this->phase = $phase;
    }

    public function finish(): array
    {
        $now = $this->snapshot();
        $this->phases[$this->phase] = $this->delta($this->previous, $now);

        return [
            'pid' => getmypid(),
            'workbook_sequence' => $this->sequence,
            'php_version' => PHP_VERSION,
            'php_binary' => PHP_BINARY,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY,
            'memory_limit' => ini_get('memory_limit'),
            'opcache_cli' => ini_get('opcache.enable_cli'),
            'jit' => ini_get('opcache.jit'),
            'xdebug_loaded' => extension_loaded('xdebug'),
            'gc_enabled' => gc_enabled(),
            'cpu_source' => $now['cpu'] === null ? null : 'getrusage',
            'total' => $this->delta($this->initial, $now),
            // Do not reset PHP's global peak: a persistent worker may have handled earlier jobs.
            'worker_peak_memory_bytes' => memory_get_peak_usage(false),
            'worker_peak_allocated_bytes' => memory_get_peak_usage(true),
            'phases' => $this->phases,
        ];
    }

    private function snapshot(): array
    {
        $usage = false;
        if (function_exists('getrusage')) {
            try {
                $usage = @getrusage();
            } catch (Throwable) {
                // Unsupported runtime counters must not interrupt the export.
            }
        }
        $cpu = null;
        if (is_array($usage) && isset($usage['ru_utime.tv_sec'], $usage['ru_utime.tv_usec'],
            $usage['ru_stime.tv_sec'], $usage['ru_stime.tv_usec'])) {
            $cpu = [
                'user_ms' => $usage['ru_utime.tv_sec'] * 1000 + $usage['ru_utime.tv_usec'] / 1000,
                'system_ms' => $usage['ru_stime.tv_sec'] * 1000 + $usage['ru_stime.tv_usec'] / 1000,
            ];
        }

        return [
            'time' => hrtime(true),
            'cpu' => $cpu,
            'gc' => gc_status(),
            'memory_bytes' => memory_get_usage(false),
            'allocated_bytes' => memory_get_usage(true),
        ];
    }

    private function delta(array $before, array $after): array
    {
        $cpu = null;
        if ($before['cpu'] !== null && $after['cpu'] !== null) {
            $cpu = [];
            foreach (['user_ms', 'system_ms'] as $key) {
                $cpu[$key] = round($after['cpu'][$key] - $before['cpu'][$key], 3);
            }
        }
        $gc = [
            'runs' => $after['gc']['runs'] - $before['gc']['runs'],
            'collected' => $after['gc']['collected'] - $before['gc']['collected'],
            'roots_end' => $after['gc']['roots'],
        ];
        if (isset($before['gc']['collector_time'], $after['gc']['collector_time'])) {
            $gc['collector_ms'] = round(($after['gc']['collector_time'] - $before['gc']['collector_time']) * 1000, 3);
        }

        return [
            'wall_ms' => round(($after['time'] - $before['time']) / 1_000_000, 3),
            'cpu' => $cpu,
            'memory_bytes_end' => $after['memory_bytes'],
            'allocated_bytes_end' => $after['allocated_bytes'],
            'gc' => $gc,
        ];
    }
}
