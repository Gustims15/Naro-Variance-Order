<?php

namespace App\Support\Auth;

use Closure;

final class UserAccountInput
{
    public const int PASSWORD_MAX_BYTES = 72;

    public const string PASSWORD_PATTERN = '(?=[\s\S]*\p{Lu})(?=[\s\S]*\p{Ll})(?=[\s\S]*\p{Nd})(?=[\s\S]*[\p{P}\p{S}])[\s\S]{8,}';

    public const string PASSWORD_MESSAGE = 'Password minimal 8 karakter dengan kombinasi huruf kapital, huruf kecil, angka, dan simbol.';

    public const string PASSWORD_CONFIRMATION_MESSAGE = 'Konfirmasi password tidak cocok.';

    public const string PASSWORD_REQUIRED_MESSAGE = 'Password wajib diisi.';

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
        $rules = ['bail', 'required', 'string', self::byteLimit(self::PASSWORD_MAX_BYTES)];

        if ($newPassword) {
            $rules[] = static function (string $attribute, mixed $value, Closure $fail): void {
                if (preg_match('/\A'.self::PASSWORD_PATTERN.'\z/u', $value) !== 1) {
                    $fail(self::PASSWORD_MESSAGE);
                }
            };
            $rules[] = 'confirmed';
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function passwordMessages(): array
    {
        return [
            'password.required' => self::PASSWORD_REQUIRED_MESSAGE,
            'password.string' => 'Password harus berupa teks.',
            'password.confirmed' => self::PASSWORD_CONFIRMATION_MESSAGE,
        ];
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
