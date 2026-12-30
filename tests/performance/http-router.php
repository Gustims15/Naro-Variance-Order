<?php
define('LARAVEL_START',microtime(true));
if(!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)){http_response_code(403);exit;}
$uri=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$public=dirname(__DIR__,2).'/public';
$audit=dirname(__DIR__,2).'/storage/performance/Nora_ppc_perf_20261228/http/public';
if(preg_match('~^/(build|images|fonts|favicon\.ico)(/|$)~',$uri)&&!str_contains(rawurldecode($uri),'..')){
    foreach([$audit,$public] as $root){
        $file=realpath($root.$uri);
        if($file&&str_starts_with(strtolower($file),strtolower(realpath($root).DIRECTORY_SEPARATOR))&&is_file($file)){
            $ext=strtolower(pathinfo($file,PATHINFO_EXTENSION));
            $types=['js'=>'text/javascript','css'=>'text/css','svg'=>'image/svg+xml','png'=>'image/png','woff2'=>'font/woff2','ico'=>'image/x-icon'];
            if(!isset($types[$ext])){http_response_code(404);exit;}
            header('Content-Type: '.$types[$ext]);readfile($file);return;
        }
    }
    http_response_code(404);return;
}
require __DIR__.'/http-bootstrap.php';
$sql=0;$queries=0;
Illuminate\Support\Facades\DB::listen(function($event)use(&$sql,&$queries){$sql+=$event->time;$queries++;});
register_shutdown_function(function()use($httpRoot,$uri,&$sql,&$queries){
    file_put_contents($httpRoot.'/results/http-requests.jsonl',json_encode(['at'=>date('c'),'pid'=>getmypid(),'method'=>$_SERVER['REQUEST_METHOD'],'path'=>$uri,'status'=>http_response_code(),'ms'=>(microtime(true)-LARAVEL_START)*1000,'php_peak_mib'=>memory_get_peak_usage(true)/1048576,'sql_event_ms'=>$sql,'query_events'=>$queries]).PHP_EOL,FILE_APPEND|LOCK_EX);
});
$app->handleRequest(Illuminate\Http\Request::capture());
