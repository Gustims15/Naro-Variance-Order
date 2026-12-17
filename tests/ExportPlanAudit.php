<?php

// Opt-in actual-plan collection on an existing manifest; session settings and temporary tables only.
use App\Support\Exports\ExportDataProvider;
use App\Support\Exports\ExportFilter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection();
if ($db->getDatabaseName() !== 'Nora_ppc' || (int) $db->getConfig('port') !== 14333
    || $db->table('dbo.jobs')->where('queue', 'export')->whereNotNull('reserved_at')->where('reserved_at', '>', time() - 420)->exists()) {
    throw new RuntimeException('Wrong target or active export.');
}
$request = $db->table('dbo.ExportRequests')->where('Id', (int) ($argv[1] ?? 1))->first();
$manifest = json_decode($request->SourceReferences, true, flags: JSON_THROW_ON_ERROR);
$filter = ExportFilter::fromArray(json_decode($request->FilterParameters, true, flags: JSON_THROW_ON_ERROR));
$bindings = [json_encode($manifest['Snapshots']), (int) $request->CarMakerId,
    json_encode($filter->values['model_ids']), json_encode($filter->values['product_nos'] ?? []),
    $filter->values['mode'], json_encode($filter->values['cv_ids'] ?? []), json_encode($filter->values['families'] ?? [])];
$provider = new ExportDataProvider;
$sql = (new ReflectionMethod($provider, 'sql'))->invoke($provider);
$pdo = $db->getPdo();
$statement = $pdo->prepare('SET STATISTICS XML ON; '.$sql.' SET STATISTICS XML OFF;');
foreach ($bindings as $index => $value) {
    $statement->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$plans = [];
try {
    $statement->execute();
    do {
        if ($statement->columnCount() === 0) {
            continue;
        }
        while ($row = $statement->fetch(PDO::FETCH_NUM)) {
            if (! is_string($row[0]) || ! str_contains(substr($row[0], 0, 500), 'ShowPlanXML')) {
                continue;
            }
            $xml = simplexml_load_string($row[0]);
            $xml->registerXPathNamespace('p', 'http://schemas.microsoft.com/sqlserver/2004/07/showplan');
            foreach ($xml->xpath('//p:StmtSimple') as $node) {
                $node->registerXPathNamespace('p', 'http://schemas.microsoft.com/sqlserver/2004/07/showplan');
                $time = $node->xpath('.//p:QueryTimeStats')[0] ?? null;
                $operators = [];
                foreach ($node->xpath('.//p:RelOp') as $op) {
                    $op->registerXPathNamespace('p', 'http://schemas.microsoft.com/sqlserver/2004/07/showplan');
                    $object = $op->xpath('./*/p:Object')[0] ?? null;
                    if ($object === null) {
                        continue;
                    }
                    $reads = $executions = 0;
                    foreach ($op->xpath('./p:RunTimeInformation/p:RunTimeCountersPerThread') as $runtime) {
                        $reads += (int) $runtime['ActualLogicalReads'];
                        $executions += (int) $runtime['ActualExecutions'];
                    }
                    $operators[] = ['op' => (string) $op['PhysicalOp'], 'table' => (string) $object['Table'],
                        'reads' => $reads, 'executions' => $executions];
                }
                usort($operators, fn ($a, $b) => $b['reads'] <=> $a['reads']);
                $plans[] = ['statement' => substr((string) $node['StatementText'], 0, 100),
                    'cpu_ms' => $time === null ? null : (int) $time['CpuTime'],
                    'elapsed_ms' => $time === null ? null : (int) $time['ElapsedTime'],
                    'operators' => array_slice($operators, 0, 8)];
            }
        }
    } while ($statement->nextRowset());
} finally {
    $statement->closeCursor();
    $pdo->exec('SET STATISTICS XML OFF; DROP TABLE IF EXISTS #ExportResult, #ExportEventResults, #ExportActual, #ExportRows,
        #ExportSelected, #ExportIdentities, #ExportCvs, #ExportProducts, #ExportModels, #ExportManifest');
}
file_put_contents(dirname(__DIR__).'/storage/app/private/export-benchmark/after-plan.json', json_encode($plans, JSON_PRETTY_PRINT));
echo json_encode($plans), PHP_EOL;
