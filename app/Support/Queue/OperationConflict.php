<?php

namespace App\Support\Queue;

use RuntimeException;

final class OperationConflict extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function snapshotChanged(): self
    {
        return new self('snapshot_changed', 'Versi aktif berubah. Unggah ulang untuk membuat preview.');
    }

    public static function carmakerInactive(): self
    {
        return new self('customer_inactive', 'CarMaker nonaktif.');
    }

    public static function stagingMissing(): self
    {
        return new self('staging_missing', 'Hasil staging tidak tersedia. Unggah ulang untuk membuat preview.');
    }
}
