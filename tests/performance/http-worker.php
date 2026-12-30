<?php
require __DIR__.'/http-bootstrap.php';
// A real Laravel queue worker restricted to the test-only queue; never consumes copied jobs.
$app->make(Illuminate\Contracts\Console\Kernel::class)->call('queue:work',[
    'connection'=>'export','--queue'=>'http-audit-v1','--once'=>true,'--stop-when-empty'=>true,
    '--sleep'=>1,'--memory'=>96,'--timeout'=>0,'--tries'=>3,'--no-interaction'=>true,
]);
echo $app->make(Illuminate\Contracts\Console\Kernel::class)->output();
