<?php

namespace App\Support\Cv;

use Illuminate\Database\Connection;
use LogicException;
use RuntimeException;

final class CvVersionLock
{
    public static function acquire(Connection $connection, bool $exclusive, int $timeoutMs = 5000): void
    {
        if ($connection->transactionLevel() < 1) {
            throw new LogicException('An active transaction is required for the CV version lock.');
        }

        if ($timeoutMs < 0 || $timeoutMs > 5000) {
            throw new LogicException('CV lock timeout must be between 0 and 5000 milliseconds.');
        }

        $result = $connection->scalar(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @Status int;
            EXEC @Status = sys.sp_getapplock @Resource = N'NoraPpc.CvVersions',
                @LockOwner = 'Transaction', @LockMode = ?, @LockTimeout = ?;
            SELECT @Status AS LockStatus;
            SQL, [$exclusive ? 'Exclusive' : 'Shared', $timeoutMs], false);

        if (! is_numeric($result) || (int) $result < 0) {
            throw new RuntimeException('Could not acquire the CV version transaction lock.');
        }
    }
}
