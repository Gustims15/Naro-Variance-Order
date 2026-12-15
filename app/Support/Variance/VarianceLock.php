<?php

namespace App\Support\Variance;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class VarianceLock
{
    public static function acquire(int $customerId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Variance requires an active transaction.');
        }

        $status = DB::connection()->scalar(<<<'SQL'
            SET NOCOUNT ON;
            DECLARE @status int;
            EXEC @status = sys.sp_getapplock @Resource = ?, @LockOwner = 'Transaction',
                @LockMode = 'Exclusive', @LockTimeout = 5000;
            SELECT @status;
            SQL, ['NoraPpc.Variance.Customer.'.$customerId], false);
        if (! is_numeric($status) || (int) $status < 0) {
            throw new RuntimeException('Could not acquire the customer variance lock.');
        }
    }
}
