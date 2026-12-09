<?php

namespace App\Enums;

enum ProcessingStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';

    public static function fromStored(string $status): ?self
    {
        return match ($status) {
            'QUEUED', 'PENDING' => self::Pending,
            'PROCESSING' => self::Processing,
            'COMPLETED' => self::Completed,
            'FAILED' => self::Failed,
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu',
            self::Processing => 'Sedang diproses',
            self::Completed => 'Berhasil',
            self::Failed => 'Gagal',
        };
    }
}
