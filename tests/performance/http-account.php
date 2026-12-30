<?php
require __DIR__.'/http-bootstrap.php';
// Change only the cloned actor's password; original account and authorization remain untouched.
$actor=perfActor();$password=bin2hex(random_bytes(24));
$path=$httpRoot.'/credentials.json';
if(is_file($path))throw new RuntimeException('HTTP credentials already provisioned; reuse existing isolated fixture');
file_put_contents($httpRoot.'/original-password.json',json_encode(['id'=>$actor->Id,'hash'=>$actor->getAuthPassword()]));
app(App\Support\Audit\AuditService::class)->runWithContext(new App\Support\Audit\AuditContext($actor->User),function()use($actor,$password){$actor->forceFill(['Password'=>$password])->saveOrFail();});
file_put_contents($path,json_encode(['nik'=>$actor->Nik,'password'=>$password]));
echo 'Isolated HTTP actor provisioned; credentials stored locally, not printed.',PHP_EOL;
