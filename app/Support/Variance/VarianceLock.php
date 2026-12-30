<?php

namespace App\Support\Variance;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class VarianceLock
{
    // A report reader may legitimately hold its shared lock longer than five seconds.
    // Keep writers exclusive, with a bounded wait inside the existing job deadline.
    private const int WAIT_MILLISECONDS = 30000;

    public static function acquire(int $carmakerId, bool $exclusive = true): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Variance requires an active transaction.');
        }

        $status = DB::connection()->scalar(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @status int;
            EXEC @status = sys.sp_getapplock @Resource = ?, @LockOwner = 'Transaction',
                @LockMode = ?, @LockTimeout = ?;
            SELECT @status;
            SQL, ['NoraPpc.Variance.Customer.'.$carmakerId, $exclusive ? 'Exclusive' : 'Shared', self::WAIT_MILLISECONDS], false);
        if (! is_numeric($status) || (int) $status < 0) {
            throw new RuntimeException('Could not acquire the carmaker variance lock.');
        }
    }
}
