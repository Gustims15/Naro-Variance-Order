<?php

declare(strict_types=1);

namespace App\Support\CarModels;

use Illuminate\Validation\ValidationException;
use RuntimeException;

final class CarLaneIdentity
{
    /** Normalize only the master identity; original product CARNAME is preserved. */
    public static function normalize(mixed $value): string
    {
        try {
            return CarModelName::normalize(mb_strtoupper(CarModelName::normalize($value), 'UTF-8'));
        } catch (ValidationException $exception) {
            throw new RuntimeException('CARNAME/CARMODEL wajib berupa teks valid, maksimal 100 byte.', 0, $exception);
        }
    }

    /** @param iterable<mixed> $names */
    public static function fromNames(iterable $names): string
    {
        $lane = null;
        foreach ($names as $name) {
            $candidate = self::normalize($name);
            if ($lane !== null && $candidate !== $lane) {
                throw new RuntimeException('Satu worksheet order wajib memiliki tepat satu CarLane (CARNAME/CARMODEL).');
            }
            $lane = $candidate;
        }

        return $lane ?? throw new RuntimeException('Worksheet order tidak memiliki CarLane (CARNAME/CARMODEL).');
    }

    public static function fromProducts(array $products): string
    {
        return self::fromNames((static function () use ($products): iterable {
            foreach ($products as $product) {
                yield $product['car'] ?? null;
            }
        })());
    }

    /** Prevent publishing an old or inconsistent staged preview. */
    public static function validateStagedSheets(array $sheets): void
    {
        $seen = [];
        foreach ($sheets as $sheet) {
            $lane = self::fromProducts($sheet['products'] ?? []);
            if (($sheet['model'] ?? null) !== $lane || isset($seen['lane:'.$lane])) {
                throw new RuntimeException('Identitas CarLane staging tidak valid atau ganda. Silakan validasi ulang file.');
            }
            $seen['lane:'.$lane] = true;
        }
        if ($seen === []) {
            throw new RuntimeException('Tidak ditemukan CarLane yang valid pada staging.');
        }
    }
}
