<?php
require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

$mode=$argv[1]??'';
if(!in_array($mode,['up','down'],true))throw new InvalidArgumentException('Use up or down');
$count=(int)DB::scalar("SELECT COUNT(*) FROM sys.indexes WHERE name IN ('IX_VarianceDetails_ComparableDate','IX_SnapshotOrderDetails_PeriodProducts')");
if($count!==($mode==='up'?0:2))throw new RuntimeException('Unexpected test index state');
$migration=require base_path('database/migrations/2026_12_28_110000_add_reporting_read_indexes.php');
DB::transaction(fn()=>$migration->$mode());
echo PERF_DATABASE,' reporting indexes ', $mode,PHP_EOL;
