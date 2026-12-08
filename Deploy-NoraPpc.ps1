#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [ValidateSet('Stage', 'Smoke', 'Cutover', 'Rollback')] [string] $Mode,
    [Parameter(Mandatory)] [string] $ReleaseRoot,
    [Parameter(Mandatory)] [ValidatePattern('^[A-Za-z0-9][A-Za-z0-9._-]+$')] [string] $ReleaseName,
    [string] $SourceRoot = $PSScriptRoot,
    [string] $RuntimeEnv,
    [string] $PhpPath = (Get-Command php.exe).Source,
    [ValidatePattern('^tcp:\[::1\],14333$')] [string] $SqlServer = 'tcp:[::1],14333',
    [Parameter(Mandatory)] [ValidatePattern('^[A-Za-z0-9_]+$')] [string] $Database,
    [ValidateRange(1, 65535)] [int] $Port = 8000,
    [ValidateRange(8002, 65535)] [int] $SmokePort = 8019,
    [ValidatePattern('^[A-Za-z0-9][A-Za-z0-9._-]+$')] [string] $CurrentReleaseName,
    [int] $LegacyDevelopmentPid,
    [string] $StoragePath,
    [switch] $Isolated,
    [switch] $RestrictedRehearsal,
    [switch] $AuthorizeCutover
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$releaseBase = [IO.Path]::GetFullPath($ReleaseRoot).TrimEnd('\')
$source = [IO.Path]::GetFullPath($SourceRoot).TrimEnd('\')
$php = (Resolve-Path -LiteralPath $PhpPath).Path
$identity = if ($Isolated) { [Security.Principal.WindowsIdentity]::GetCurrent().Name } else { "$env:COMPUTERNAME\NoraPpcRuntime" }

if ($releaseBase.Equals($source, [StringComparison]::OrdinalIgnoreCase) -or
    $releaseBase.StartsWith($source + '\', [StringComparison]::OrdinalIgnoreCase) -or
    $source.StartsWith($releaseBase + '\', [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Development and runtime directories must be separate.'
}
if ($RestrictedRehearsal) {
    if ($Isolated -or $AuthorizeCutover -or $Database -ne 'Nora_ppc_BF0820_Rehearsal' -or
        $Mode -notin @('Stage', 'Smoke') -or $Port -lt 8002 -or $SmokePort -eq $Port) {
        throw 'Restricted rehearsal allows only Stage and Smoke against the verified rehearsal clone on alternate ports.'
    }
} elseif ($Isolated) {
    if ($Database -notmatch '^Nora_ppc_.*(Test|Preview|Rehearsal|Http)$' -or $Port -lt 8002 -or $SmokePort -eq $Port) {
        throw 'An isolated run requires an isolated database and distinct ports at or above 8002.'
    }
} elseif ($Database -ne 'Nora_ppc') {
    throw 'Live mode requires the explicitly named Nora_ppc database.'
}
if ($Mode -in @('Cutover', 'Rollback') -and (!$AuthorizeCutover -or !$CurrentReleaseName -or $CurrentReleaseName -eq $ReleaseName -or $SmokePort -eq $Port)) {
    throw 'Cutover and rollback require explicit authorization, distinct releases and a separate smoke port.'
}
if ($LegacyDevelopmentPid -and ($Mode -ne 'Cutover' -or $Isolated -or $RestrictedRehearsal -or $Port -ne 8000 -or
    $CurrentReleaseName -ne 'NoraPpc-Runtime-BF0813')) {
    throw 'Legacy transition is limited to an authorized live cutover with the BF0813 rollback release.'
}

function Get-ReleasePath([string] $Name) {
    $path = Join-Path $releaseBase $Name
    if ((Test-Path -LiteralPath $path) -and ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw "Release root cannot be a junction or symlink: $path"
    }
    return $path
}

function Copy-ReleaseDirectory([string] $From, [string] $To) {
    & robocopy.exe $From $To /E /COPY:DAT /DCOPY:DAT /XJ /SL /R:1 /W:1 /NFL /NDL /NJH /NJS /NP | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Robocopy failed for $From with exit code $LASTEXITCODE." }
}

function Assert-Bundle([string] $Release) {
    foreach ($file in @('.env', 'artisan', 'vendor/autoload.php', 'vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php',
        'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php', 'vendor/phpoffice/phpspreadsheet/src/PhpSpreadsheet/Spreadsheet.php',
        'bootstrap/app.php', 'bootstrap/cache/packages.php', 'public/index.php', 'public/build/manifest.json')) {
        if (!(Test-Path -LiteralPath (Join-Path $Release $file) -PathType Leaf)) {
            throw "Incomplete artifact: $file"
        }
    }
    if (Test-Path -LiteralPath (Join-Path $Release 'public/hot')) { throw 'Remove the Vite hot marker before staging.' }
    $manifest = Get-Content -Raw -LiteralPath (Join-Path $Release 'public/build/manifest.json') | ConvertFrom-Json
    $chunks = @($manifest.PSObject.Properties)
    if ($chunks.Count -eq 0) { throw 'Vite manifest is empty.' }
    foreach ($entry in $chunks) {
        $assets = @($entry.Value.file)
        foreach ($attribute in @('css', 'assets')) {
            if ($entry.Value.PSObject.Properties[$attribute]) { $assets += @($entry.Value.$attribute) }
        }
        foreach ($asset in $assets) {
            if (!$asset -or $asset -notmatch '^[A-Za-z0-9_./-]+$' -or $asset -match '(^|/)\.\.(/|$)' -or $asset.StartsWith('/') -or
                !(Test-Path -LiteralPath (Join-Path $Release ('public/build/' + $asset)) -PathType Leaf)) {
                throw "Missing or invalid Vite asset: $asset"
            }
        }
    }
}

function Get-Listener([int] $ListenPort) {
    $listeners = @(Get-NetTCPConnection -LocalPort $ListenPort -State Listen -ErrorAction SilentlyContinue)
    if ($listeners.Count -eq 0) { return $null }
    if ($listeners.Count -ne 1 -or $listeners[0].LocalAddress -ne '127.0.0.1') {
        throw "Unexpected listener binding on port $ListenPort."
    }
    return $listeners[0]
}

function Assert-Listener([string] $Release, [int] $ListenPort) {
    $listener = Get-Listener $ListenPort
    if (!$listener) { throw "No listener on port $ListenPort." }
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$($listener.OwningProcess)"
    $owner = Invoke-CimMethod -InputObject $process -MethodName GetOwner
    $router = Join-Path $Release 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
    if ($owner.ReturnValue -ne 0 -or "$($owner.Domain)\$($owner.User)" -ne $identity -or
        $process.ExecutablePath -ne $php -or !$process.CommandLine.Contains($router)) {
        throw "Port $ListenPort does not belong to the expected PHP identity and release."
    }
    return $process
}

function Assert-CurrentListener([string] $Release) {
    if (!$LegacyDevelopmentPid) { return (Assert-Listener $Release $Port) }
    $listener = Get-Listener $Port
    if (!$listener -or $listener.OwningProcess -ne $LegacyDevelopmentPid) { throw 'The approved development listener is no longer active.' }
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$LegacyDevelopmentPid"
    $owner = Invoke-CimMethod -InputObject $process -MethodName GetOwner
    $operator = [Security.Principal.WindowsIdentity]::GetCurrent().Name
    $routerRoot = Join-Path $source 'vendor\laravel\framework\src\Illuminate\Foundation'
    if ($owner.ReturnValue -ne 0 -or "$($owner.Domain)\$($owner.User)" -ne $operator -or
        $process.ExecutablePath -ne $php -or !$process.CommandLine.Contains($routerRoot) -or
        $process.CommandLine -notmatch '(?:^|\s)-S\s+127\.0\.0\.1:8000(?:\s|$)') {
        throw 'The legacy listener does not match the approved development checkout and operator.'
    }
    return $process
}

function Quote-PowerShell([string] $Value) {
    return "'" + $Value.Replace("'", "''") + "'"
}

$probe = @'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app['db']->connection();
$config = $db->getConfig();
if ($db->getDriverName() !== 'sqlsrv' || $config['database'] !== getenv('NORA_DEPLOY_DATABASE')
    || $config['host'] !== 'tcp:[::1]' || (int) $config['port'] !== 14333
    || $config['encrypt'] !== 'yes' || $config['trust_server_certificate'] !== 'no'
    || !empty($config['url']) || !empty($config['username']) || !empty($config['password'])
    || !empty($config['read']) || !empty($config['write'])) {
    throw new RuntimeException('Unexpected runtime database configuration.');
}
$identity = $db->selectOne("
    SELECT DB_NAME() AS db, ORIGINAL_LOGIN() AS actor,
        CONVERT(varchar(30), SERVERPROPERTY('InstanceName')) AS instance,
        CONVERT(int, SERVERPROPERTY('ProductMajorVersion')) AS major,
        CONVERT(int, CONNECTIONPROPERTY('local_tcp_port')) AS port,
        CONVERT(varchar(20), CONNECTIONPROPERTY('auth_scheme')) AS scheme,
        IS_SRVROLEMEMBER('sysadmin') AS is_admin,
        IS_ROLEMEMBER('db_owner') AS is_owner,
        HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','CREATE TABLE') AS create_tables,
        HAS_PERMS_BY_NAME('dbo','SCHEMA','ALTER') AS alter_schema,
        HAS_PERMS_BY_NAME('dbo.Users','OBJECT','SELECT') AS read_users,
        HAS_PERMS_BY_NAME('dbo.CvMappingDeletions','OBJECT','SELECT') AS read_events,
        HAS_PERMS_BY_NAME('dbo.CvMappingDeletions','OBJECT','INSERT') AS insert_events,
        HAS_PERMS_BY_NAME('dbo.CvMappingDeletions','OBJECT','UPDATE') AS update_events,
        HAS_PERMS_BY_NAME('dbo.CvMappingDeletions','OBJECT','DELETE') AS delete_events
    ", [], false);
if ($identity->db !== $config['database'] || $identity->instance !== 'SQL2022' || (int) $identity->major !== 16
    || (int) $identity->port !== 14333 || !in_array(trim($identity->scheme), ['KERBEROS','NTLM'], true)
    || strcasecmp($identity->actor, getenv('NORA_DEPLOY_ACTOR')) !== 0 || (int) $identity->read_users !== 1) {
    throw new RuntimeException('Unexpected SQL Server identity or Windows authentication.');
}
$restricted = getenv('NORA_DEPLOY_ISOLATED') !== '1';
$isDenied = static fn (mixed $value): bool => in_array($value, [0, '0'], true);
if ($restricted && (!$isDenied($identity->is_admin) || !$isDenied($identity->is_owner)
    || !$isDenied($identity->create_tables) || !$isDenied($identity->alter_schema))) {
    throw new RuntimeException('Unexpected runtime SQL permissions [sysadmin, db_owner, CREATE TABLE, ALTER schema]: '
        .json_encode([$identity->is_admin, $identity->is_owner, $identity->create_tables, $identity->alter_schema]));
}
if (getenv('NORA_DEPLOY_CHECK_EVENTS') === '1' && ((int)$identity->read_events !== 1
    || (int)$identity->insert_events !== 1 || ($restricted
        && (!$isDenied($identity->update_events) || !$isDenied($identity->delete_events))))) {
    throw new RuntimeException('Unexpected CV deletion-event permissions.');
}
echo "Windows authentication, verified TLS configuration and database preflight passed.\n";
'@

function Start-Release([string] $Release, [int] $ListenPort, [string] $Storage, [bool] $CheckEvents) {
    if (Get-Listener $ListenPort) { throw "Port $ListenPort is already occupied." }
    $router = Join-Path $Release 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
    $launchId = [Guid]::NewGuid().ToString('N')
    $log = Join-Path $Storage "deploy-$launchId.log"
    $launcher = Join-Path $Release ".nora-launch-$launchId.ps1"
    $settings = @{
        NORA_DEPLOY_DATABASE = $Database
        NORA_DEPLOY_ACTOR = $identity
        NORA_DEPLOY_ISOLATED = if ($Isolated) { '1' } else { '0' }
        NORA_DEPLOY_CHECK_EVENTS = if ($CheckEvents) { '1' } else { '0' }
        LARAVEL_STORAGE_PATH = $Storage
    }
    $probeCommand = 'cd /d "' + $Release + '" && "' + $php + '" -d memory_limit=128M -d variables_order=EGPCS'
    $serverCommand = 'cd /d "' + (Join-Path $Release 'public') + '" && "' + $php +
        '" -d memory_limit=128M -d variables_order=EGPCS -S 127.0.0.1:' + $ListenPort + ' "' + $router + '"'
    $launch = @(
        '$ErrorActionPreference = "Stop"'
        '$log = ' + (Quote-PowerShell $log)
        'try {'
        'Get-ChildItem Env: | Where-Object Name -Match "^(DB_|APP_|MASTER_CV_|SESSION_|CACHE_|VIEW_|QUEUE_|LARAVEL_STORAGE_PATH$)" | Remove-Item'
        foreach ($entry in $settings.GetEnumerator()) { '$env:' + $entry.Key + ' = ' + (Quote-PowerShell $entry.Value) }
        '$env:NORA_DEPLOY_COMMAND = ' + (Quote-PowerShell $probeCommand)
        '$probe = @''' + [Environment]::NewLine + $probe + [Environment]::NewLine + "'@"
        '$probe | & $env:ComSpec /d /c ''%NORA_DEPLOY_COMMAND%'' *> $log'
        'if ($LASTEXITCODE -ne 0 -or !(Select-String -LiteralPath $log -SimpleMatch -Quiet "Windows authentication, verified TLS configuration and database preflight passed.") -or !(Test-Path -LiteralPath $PSCommandPath)) { exit 1 }'
        '$env:NORA_DEPLOY_COMMAND = ' + (Quote-PowerShell $serverCommand)
        '$ErrorActionPreference = "Continue"'
        '& $env:ComSpec /d /c ''%NORA_DEPLOY_COMMAND%'' *>> $log'
        '} catch { $_ | Out-File -LiteralPath $log -Append; exit 1 }'
    ) -join [Environment]::NewLine
    $shell = (Get-Command powershell.exe).Source
    $workerArgs = '-NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -WindowStyle Hidden -File "' + $launcher + '"'
    $worker = $null
    Set-Content -LiteralPath $launcher -Value $launch -Encoding UTF8
    try {
        if ($Isolated) {
            $worker = Start-Process -FilePath $shell -ArgumentList $workerArgs -WorkingDirectory $Release -WindowStyle Hidden -PassThru
        } else {
            if ((Get-Service seclogon).Status -ne 'Running') { throw 'Secondary Logon must be running.' }
            $executable = if ($shell -match '\s') { '"' + $shell + '"' } else { $shell }
            $command = $executable + ' ' + $workerArgs
            if ($command.Length -ge 1024) { throw 'Use a shorter release path for the Windows runtime launcher.' }
            $runAs = [Diagnostics.ProcessStartInfo]::new()
            $runAs.FileName = (Get-Command runas.exe).Source
            $runAs.Arguments = '/profile /user:' + $identity + ' "' + $command.Replace('"', '\"') + '"'
            $runAs.WorkingDirectory = [Environment]::SystemDirectory
            $runAs.UseShellExecute = $false
            Write-Host "Enter the password for $identity in the runas prompt (port $ListenPort)."
            $prompt = [Diagnostics.Process]::Start($runAs)
            $prompt.WaitForExit()
            if ($prompt.ExitCode -ne 0) { throw "runas failed with exit code $($prompt.ExitCode)." }
        }
        for ($attempt = 0; $attempt -lt 40; $attempt++) {
            if ($worker -and $worker.HasExited) { throw "Release exited during startup. See $log" }
            if (Get-Listener $ListenPort) {
                $null = Assert-Listener $Release $ListenPort
                $health = Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$ListenPort/up" -TimeoutSec 5
                $login = Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$ListenPort/login" -TimeoutSec 5
                if ($health.StatusCode -ne 200 -or $login.StatusCode -ne 200 -or $login.Content -notmatch 'name="nik"') {
                    throw 'Health or login smoke check failed.'
                }
                foreach ($asset in [regex]::Matches($login.Content, '/build/assets/[^"''\s]+')) {
                    $response = Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$ListenPort$($asset.Value)" -TimeoutSec 5
                    if ($response.StatusCode -ne 200) { throw 'A built login asset is unavailable.' }
                }
                Write-Host "Smoke passed: $Release on port $ListenPort as $identity"
                return
            }
            Start-Sleep -Milliseconds 250
        }
        throw "Timed out waiting for port $ListenPort. See $log"
    } catch {
        if (Get-Listener $ListenPort) {
            $failed = Assert-Listener $Release $ListenPort
            Stop-Process -Id $failed.ProcessId -Force
        }
        if ($worker -and !$worker.HasExited) { Stop-Process -Id $worker.Id -Force }
        throw
    } finally {
        Remove-Item -LiteralPath $launcher
    }
}

function Backup-Database {
    $backupName = "$($Database)_$([Guid]::NewGuid().ToString('N')).bak"
    $sql = @"
SET NOCOUNT ON;
IF DB_NAME() <> N'$Database' OR CONVERT(varchar(20), SERVERPROPERTY('InstanceName')) <> 'SQL2022' THROW 50000, 'Unexpected backup target', 1;
IF CONVERT(int, CONNECTIONPROPERTY('local_tcp_port')) <> 14333 OR CONVERT(varchar(20), CONNECTIONPROPERTY('auth_scheme')) NOT IN ('KERBEROS','NTLM') THROW 50001, 'Unexpected backup transport', 1;
DECLARE @path nvarchar(512) = CONCAT(CONVERT(nvarchar(400), SERVERPROPERTY('InstanceDefaultBackupPath')), N'\$backupName');
BACKUP DATABASE [$Database] TO DISK = @path WITH COPY_ONLY, CHECKSUM;
RESTORE VERIFYONLY FROM DISK = @path WITH CHECKSUM;
SELECT @path AS verified_backup;
"@
    & sqlcmd.exe -S $SqlServer -d $Database -E -N -b -Q $sql
    if ($LASTEXITCODE -ne 0) { throw 'Checksum backup verification failed.' }
}

$release = Get-ReleasePath $ReleaseName
if ($Mode -eq 'Stage') {
    if (!$RuntimeEnv -or (Test-Path -LiteralPath $release)) { throw 'Stage requires an existing runtime .env and a new release name.' }
    $envFile = (Resolve-Path -LiteralPath $RuntimeEnv).Path
    if ($envFile.StartsWith($source + '\', [StringComparison]::OrdinalIgnoreCase)) { throw 'Use the runtime .env outside development.' }
    if (Test-Path -LiteralPath (Join-Path $source 'public/hot')) { throw 'Remove the development hot marker and build Vite before staging.' }
    $null = New-Item -Path $release -ItemType Directory
    if (!$Isolated) {
        $operator = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
        & icacls.exe $release /inheritance:r /grant:r "*$($operator):(OI)(CI)(F)" '*S-1-5-18:(OI)(CI)(F)' '*S-1-5-32-544:(OI)(CI)(F)' "$($identity):(OI)(CI)(RX)" | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Could not apply release permissions.' }
    }
    foreach ($folder in @('app', 'config', 'database', 'public', 'resources', 'routes', 'vendor')) {
        Copy-ReleaseDirectory (Join-Path $source $folder) (Join-Path $release $folder)
    }
    $cache = Join-Path $release 'bootstrap/cache'
    $null = New-Item -Path $cache -ItemType Directory
    Get-ChildItem -LiteralPath (Join-Path $source 'bootstrap') -File | Copy-Item -Destination (Join-Path $release 'bootstrap')
    foreach ($generated in @('packages.php', 'services.php')) {
        Copy-Item -LiteralPath (Join-Path $source "bootstrap/cache/$generated") -Destination $cache
    }
    foreach ($file in @('artisan', 'composer.json', 'composer.lock')) {
        Copy-Item -LiteralPath (Join-Path $source $file) -Destination $release
    }
    Copy-Item -LiteralPath $envFile -Destination (Join-Path $release '.env')
    $storage = Join-Path $release 'storage'
    foreach ($folder in @('app/private', 'app/public', 'framework/views', 'framework/sessions', 'framework/cache/data', 'logs')) {
        $null = New-Item -Path (Join-Path $storage $folder) -ItemType Directory -Force
    }
    if (!$Isolated) {
        & icacls.exe $storage /grant:r "$($identity):(OI)(CI)(M)" | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Could not grant runtime storage access.' }
    }
    Assert-Bundle $release
    if ((Get-FileHash -LiteralPath $envFile).Hash -ne (Get-FileHash -LiteralPath (Join-Path $release '.env')).Hash) {
        throw 'Runtime .env copy differs from the source.'
    }
    Write-Host "Staged $release. Build and vendor contents are copied from development."
    return
}

Assert-Bundle $release
$active = $null
if ($Mode -in @('Cutover', 'Rollback')) {
    $current = Get-ReleasePath $CurrentReleaseName
    $active = Assert-CurrentListener $current
}
if ($Mode -eq 'Smoke') {
    $storage = Join-Path $release 'storage'
    Start-Release $release $SmokePort $storage $true
    $listener = Assert-Listener $release $SmokePort
    Stop-Process -Id $listener.ProcessId -Force
    return
}

if (!$StoragePath) {
    throw 'Specify the existing shared runtime storage path when switching releases.'
}
$storage = (Resolve-Path -LiteralPath $StoragePath).Path
if (!$storage.StartsWith($releaseBase + '\', [StringComparison]::OrdinalIgnoreCase)) {
    throw 'Shared runtime storage must be under the runtime release root.'
}
Assert-Bundle $current
if ((Get-FileHash -LiteralPath (Join-Path $current '.env')).Hash -ne (Get-FileHash -LiteralPath (Join-Path $release '.env')).Hash) {
    throw 'Both releases must use the same runtime .env.'
}
if ($LegacyDevelopmentPid) {
    Start-Release $current $SmokePort $storage $false
    $rollbackSmoke = Assert-Listener $current $SmokePort
    Stop-Process -Id $rollbackSmoke.ProcessId -Force
}
Start-Release $release $SmokePort (Join-Path $release 'storage') ($Mode -eq 'Cutover')
$smoke = Assert-Listener $release $SmokePort
Stop-Process -Id $smoke.ProcessId -Force
if ($Mode -eq 'Cutover') { Backup-Database }
$verified = Assert-CurrentListener $current
if ($active.ProcessId -ne $verified.ProcessId -or $active.CreationDate -ne $verified.CreationDate) { throw 'The current listener changed after preflight.' }
Stop-Process -Id $verified.ProcessId -Force
try {
    Start-Release $release $Port $storage ($Mode -eq 'Cutover')
} catch {
    Write-Warning 'Switch failed. Restarting the previous release with the same storage.'
    Start-Release $current $Port $storage ($Mode -eq 'Rollback')
    throw
}
