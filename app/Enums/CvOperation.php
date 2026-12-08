<?php

namespace App\Enums;

enum CvOperation: string
{
    case Import = 'IMPORT';
    case Create = 'create';
    case Update = 'update';
    case Reactivate = 'reactivate';
    case Correction = 'CORRECTION';
    case Deactivation = 'DEACTIVATION';

    public function sourceType(): string
    {
        return match ($this) {
            self::Import, self::Correction, self::Deactivation => $this->value,
            self::Create, self::Update, self::Reactivate => 'MANUAL',
        };
    }
}
