<?php

namespace App\Support\Audit;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AuditContext
{
    public DateTimeImmutable $timestamp;

    public function __construct(
        public string $verifiedActor,
        public ?string $verifiedDevice = null,
        ?DateTimeInterface $timestamp = null,
    ) {
        self::validateIdentity($verifiedActor, 128, 'actor');
        if ($verifiedDevice !== null) {
            self::validateIdentity($verifiedDevice, 253, 'device');
        }

        $utc = new DateTimeZone('UTC');
        $this->timestamp = $timestamp === null
            ? new DateTimeImmutable('now', $utc)
            : DateTimeImmutable::createFromInterface($timestamp)->setTimezone($utc);
    }

    private static function validateIdentity(string $identity, int $maxBytes, string $field): void
    {
        if (trim($identity) === '' || strlen($identity) > $maxBytes || preg_match('//u', $identity) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $identity) === 1) {
            throw new InvalidArgumentException("Invalid audit {$field} identity.");
        }
    }
}
