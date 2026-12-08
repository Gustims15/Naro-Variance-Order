<?php

namespace App\Support\Auth;

use Closure;

final class UserAccountInput
{
    /** @return array<string, list<string|Closure>> */
    public static function identityRules(): array
    {
        return [
            'username' => ['bail', 'required', 'string', 'regex:/\A[^\s\x00-\x1F\x7F]+\z/u', self::byteLimit(50)],
            'nik' => ['bail', 'required', 'string', self::byteLimit(50)],
            'full_name' => ['bail', 'required', 'string', self::byteLimit(150)],
        ];
    }

    /** @return list<string|Closure> */
    public static function passwordRules(bool $newPassword = true): array
    {
        $rules = ['bail', 'required', 'string', self::byteLimit(72)];

        if ($newPassword) {
            $rules[] = 'min:12';
            $rules[] = 'confirmed';
        }

        return $rules;
    }

    private static function byteLimit(int $max): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($max): void {
            if (strlen($value) > $max || str_contains($value, "\0") || preg_match('//u', $value) !== 1) {
                $fail("Nilai :attribute harus berupa teks UTF-8 yang valid dan maksimal {$max} byte.");
            }
        };
    }
}
