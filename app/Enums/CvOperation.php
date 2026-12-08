<?php

namespace App\Enums;

enum CvOperation: string
{
    case Import = 'IMPORT';
    case Create = 'create';
    case Update = 'update';
    case Reactivate = 'reactivate';
    case Correction = 'CORRECTION';
    case ProductCorrection = 'correct-product';
    case Deactivation = 'DEACTIVATION';
    case Delete = 'delete';

    public function sourceType(): string
    {
        return match ($this) {
            self::Import, self::Correction, self::Deactivation => $this->value,
            self::ProductCorrection => self::Correction->value,
            self::Create, self::Update, self::Reactivate, self::Delete => 'MANUAL',
        };
    }
}
