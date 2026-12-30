<?php

namespace App\Support\Cv;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

final class CvWorkflowStage
{
    private const int TTL_SECONDS = 1800;

    /** @param array<string, mixed> $state */
    public function create(int $owner, array $state, ?UploadedFile $upload = null): string
    {
        File::ensureDirectoryExists($this->root(), 0700, true);
        $id = (string) Str::uuid();
        $prefix = $this->prefix($id);
        if ($upload !== null) {
            $upload->move($this->root(), $id.'.workbook');
        }

        try {
            $this->save($prefix, ['owner' => $owner, 'expires' => now()->timestamp + self::TTL_SECONDS] + $state);
        } catch (\Throwable $error) {
            $this->removeWorkbook($id);

            throw $error;
        }

        return $id;
    }

    /**
     * @template TResult
     *
     * @param  Closure(array<string, mixed>&): TResult  $action
     * @return TResult
     */
    public function access(string $id, int $owner, Closure $action): mixed
    {
        $prefix = $this->prefix($id);
        abort_unless(is_file($prefix.'.json'), 404);
        $lock = $this->lock($prefix, LOCK_EX);
        try {
            abort_unless(is_file($prefix.'.json'), 404);
            $state = $this->load($prefix);
            abort_unless($state['owner'] === $owner, 404);
            abort_if($state['expires'] <= now()->timestamp, 410, 'Preview CV sudah kedaluwarsa.');

            $original = $state;
            $result = $action($state);
            if ($state !== $original) {
                $this->save($prefix, $state);
            }

            if (($state['step'] ?? null) !== 'layout' && is_file($prefix.'.workbook')) {
                $this->removeWorkbook($id);
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function workbook(string $id): string
    {
        return $this->prefix($id).'.workbook';
    }

    public function prune(): void
    {
        $cutoff = now()->timestamp - self::TTL_SECONDS;
        foreach (glob($this->root().DIRECTORY_SEPARATOR.'*.json') ?: [] as $path) {
            if (filemtime($path) > $cutoff) {
                continue;
            }
            $prefix = substr($path, 0, -5);
            $lock = $this->lock($prefix, LOCK_EX | LOCK_NB);
            if ($lock === null) {
                continue;
            }

            try {
                if (is_file($path) && $this->load($prefix)['expires'] <= now()->timestamp) {
                    File::delete([$path, $prefix.'.workbook']);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }

            if (! is_file($path) && is_file($prefix.'.lock')) {
                File::delete($prefix.'.lock');
            }
        }

        foreach (glob($this->root().DIRECTORY_SEPARATOR.'*.workbook') ?: [] as $path) {
            if (filemtime($path) <= $cutoff && ! is_file(substr($path, 0, -9).'.json')) {
                File::delete($path);
            }
        }
    }

    private function removeWorkbook(string $id): void
    {
        $path = $this->workbook($id);
        if (is_file($path)) {
            File::delete($path);
        }
    }

    private function root(): string
    {
        return storage_path('app/private/cv-staging');
    }

    private function prefix(string $id): string
    {
        abort_unless(Str::isUuid($id), 404);

        return $this->root().DIRECTORY_SEPARATOR.$id;
    }

    /** @return resource|null */
    private function lock(string $prefix, int $operation)
    {
        $handle = fopen($prefix.'.lock', 'c+b');
        if ($handle === false) {
            throw new RuntimeException('CV stage lock could not be opened.');
        }
        if (! flock($handle, $operation)) {
            fclose($handle);
            if (($operation & LOCK_NB) !== 0) {
                return null;
            }

            throw new RuntimeException('CV stage could not be locked.');
        }

        return $handle;
    }

    /** @return array<string, mixed> */
    private function load(string $prefix): array
    {
        return json_decode(File::get($prefix.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $state */
    private function save(string $prefix, array $state): void
    {
        File::replace($prefix.'.json', json_encode($state, JSON_THROW_ON_ERROR), 0600);
    }
}
