<?php
require __DIR__.'/bootstrap.php';
$httpRoot=$perfRoot.'/http';
foreach(['sessions','cache','views','public/build','downloads','results','chrome'] as $directory){
    if(!is_dir($httpRoot.'/'.$directory))mkdir($httpRoot.'/'.$directory,0700,true);
}
$app->usePublicPath($httpRoot.'/public');
config([
    'app.url'=>'http://127.0.0.1:18780','app.asset_url'=>null,'app.debug'=>false,
    'session.driver'=>'file','session.files'=>$httpRoot.'/sessions','session.cookie'=>'nora_http_audit',
    'session.domain'=>null,'session.secure'=>false,
    'cache.default'=>'file','cache.stores.file.path'=>$httpRoot.'/cache',
    'view.compiled'=>$httpRoot.'/views',
    'queue.connections.export.queue'=>'http-audit-v1',
]);
app(Illuminate\Foundation\Vite::class)->useHotFile($httpRoot.'/disabled-hot');
