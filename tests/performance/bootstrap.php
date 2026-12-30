<?php

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
restore_exception_handler();

const PERF_DATABASE = 'Nora_ppc_perf_20261228';
const PERF_MAKER = 4;
$perfRoot = base_path('storage/performance/'.PERF_DATABASE);
foreach (['app/private', 'logs', 'framework/cache/data', 'framework/views', 'results', 'fixtures'] as $directory) {
    if (! is_dir($perfRoot.'/'.$directory)) mkdir($perfRoot.'/'.$directory, 0700, true);
}
$app->useStoragePath($perfRoot);
$connection = config('database.connections.sqlsrv');
$connection['database'] = PERF_DATABASE;
$connection['url'] = null;
config([
    'database.default' => 'sqlsrv', 'database.connections.sqlsrv' => $connection,
    'filesystems.disks.local.root' => $perfRoot.'/app/private',
    'cache.default' => 'array', 'session.driver' => 'array',
    'cache.stores.file.path' => $perfRoot.'/framework/cache/data',
    'cache.stores.file.lock_path' => $perfRoot.'/framework/cache/locks',
    'cache.stores.dashboard.path' => $perfRoot.'/framework/cache/dashboard/data',
    'cache.stores.dashboard.lock_path' => $perfRoot.'/framework/cache/dashboard/locks',
    'logging.default' => 'single', 'logging.channels.single.path' => $perfRoot.'/logs/laravel.log',
    'queue.default' => 'database', 'queue.connections.database.connection' => 'sqlsrv',
    'view.compiled' => $perfRoot.'/framework/views',
]);
Illuminate\Support\Facades\DB::purge('sqlsrv');
Illuminate\Support\Facades\Storage::forgetDisk('local');
if (Illuminate\Support\Facades\DB::selectOne('SELECT DB_NAME() AS name')->name !== PERF_DATABASE) {
    throw new RuntimeException('Isolation check failed');
}
function perfActor(): App\Models\User
{
    return App\Models\User::query()->where('Role', 'SuperAdmin')->where('IsActive', true)->firstOrFail();
}
