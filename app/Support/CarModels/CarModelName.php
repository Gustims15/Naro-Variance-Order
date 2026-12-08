<?php

declare(strict_types=1);

namespace App\Support\CarModels;

use Illuminate\Validation\ValidationException;

final class CarModelName
{
    public const int MAX_BYTES = 100;

    public static function normalize(mixed $value): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages([
                'car_model' => 'Nama Car Model harus berupa teks.',
            ]);
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            throw ValidationException::withMessages([
                'car_model' => 'Nama Car Model memiliki encoding yang tidak valid.',
            ]);
        }

        if (preg_match('/\p{Cc}/u', $value) !== 0) {
            throw ValidationException::withMessages([
                'car_model' => 'Nama Car Model mengandung karakter kontrol yang tidak valid.',
            ]);
        }

        $name = preg_replace(
            '/^\p{Z}+|\p{Z}+$/u',
            '',
            $value,
        );

        if ($name === null || $name === '') {
            throw ValidationException::withMessages([
                'car_model' => 'Nama Car Model wajib diisi.',
            ]);
        }

        if (strlen($name) > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                'car_model' => 'Nama Car Model maksimal 100 byte.',
            ]);
        }

        return $name;
    }
}
