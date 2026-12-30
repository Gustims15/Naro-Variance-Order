<?php

namespace App\Support\Audit;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

final readonly class AuditContext
{
    public const string TIMEZONE = 'Asia/Jakarta';

    public DateTimeImmutable $timestamp;

    private bool $fixedTimestamp;

    public function __construct(
        public string $verifiedActor,
        public ?string $verifiedDevice = null,
        ?DateTimeInterface $timestamp = null,
    ) {
        self::validateIdentity($verifiedActor, 128, 'actor');
        if ($verifiedDevice !== null) {
            self::validateIdentity($verifiedDevice, 253, 'device');
        }

        $this->fixedTimestamp = $timestamp !== null;
        $timezone = new DateTimeZone(self::TIMEZONE);
        $this->timestamp = $timestamp === null
            ? CarbonImmutable::now($timezone)
            : DateTimeImmutable::createFromInterface($timestamp)->setTimezone($timezone);
    }

    public function writeTimestamp(): DateTimeImmutable
    {
        // Long-running requests/jobs retain their actor, but use the time of each write.
        // An explicit timestamp remains available for deterministic callers/tests.
        return $this->fixedTimestamp ? $this->timestamp : CarbonImmutable::now(self::TIMEZONE);
    }

    private static function validateIdentity(string $identity, int $maxBytes, string $field): void
    {
        if (trim($identity) === '' || strlen($identity) > $maxBytes || preg_match('//u', $identity) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $identity) === 1) {
            throw new InvalidArgumentException("Invalid audit {$field} identity.");
        }
    }
}
