<?php
require __DIR__.'/bootstrap.php';

use App\Support\Variance\VarianceLock;
use Illuminate\Support\Facades\DB;

$primary = DB::connection();
config(['database.connections.perf_peer' => config('database.connections.sqlsrv')]);
$peer = DB::connection('perf_peer');
if ($peer->scalar('SELECT DB_NAME()') !== PERF_DATABASE) throw new RuntimeException('Isolation failed');
$resource = 'NoraPpc.Variance.Customer.'.PERF_MAKER;
$probe = static fn ($mode) => (int) $peer->scalar("DECLARE @status int; EXEC @status = sys.sp_getapplock @Resource=?, @LockOwner='Transaction', @LockMode=?, @LockTimeout=0; SELECT @status", [$resource, $mode], false);
$checks = [];
try {
    $primary->beginTransaction();
    VarianceLock::acquire(PERF_MAKER, exclusive: false);
    $peer->beginTransaction();
    $checks['parallel_readers'] = $probe('Shared') >= 0;
    $checks['writer_excluded_while_reading'] = $probe('Exclusive') < 0;
    $peer->rollBack();
    $primary->rollBack();
    $primary->beginTransaction();
    VarianceLock::acquire(PERF_MAKER);
    $peer->beginTransaction();
    $checks['reader_excluded_while_writing'] = $probe('Shared') < 0;
    $checks['second_writer_excluded'] = $probe('Exclusive') < 0;
    $peer->rollBack();
    $primary->rollBack();
    $peer->beginTransaction();
    $checks['writer_available_after_release'] = $probe('Exclusive') >= 0;
} finally {
    while ($peer->transactionLevel()) $peer->rollBack();
    while ($primary->transactionLevel()) $primary->rollBack();
}
$result = ['status'=>in_array(false, $checks, true) ? 'FAIL' : 'PASS', 'checks'=>$checks];
file_put_contents($perfRoot.'/results/locks.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result), PHP_EOL;
exit($result['status'] === 'PASS' ? 0 : 1);
