param(
    [string]$Label = 'baseline',
    [switch]$Reference,
    [int]$Concurrency = 1,
    [int]$Repeats = 2,
    [int]$MemoryMiB = 384,
    [int]$DeadlineSeconds = 300,
    [string]$Workloads = 'dashboard_weekly,dashboard_monthly,dashboard_endpoint,import_preview,monthly_data,summary_data,export_ORDER,export_ORDER_VARIANCE,export_NEW_PRODUCT,export_NEW_ORDER,export_monthly,export_summary'
)
$ErrorActionPreference = 'Stop'
if ($Label -notmatch '^[a-zA-Z0-9_-]+$' -or $Concurrency -lt 1 -or $Concurrency -gt 8) { throw 'Invalid test parameters' }
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$resultDirectory = Join-Path $root 'storage/performance/Nora_ppc_perf_20261228/results'
if (Get-ChildItem -LiteralPath $resultDirectory -Filter "$Label-*" -File | Select-Object -First 1) {
    throw "Evidence already exists for '$Label'; use a new label instead of repeating or overwriting a completed stage."
}
$php = (Get-Command php.exe).Source
$manifest = Get-Content (Join-Path $root 'storage/performance/Nora_ppc_perf_20261228/workloads.json') -Raw | ConvertFrom-Json
$sqlProcess = Get-Process -Id $manifest.sql_pid
$sqlCpuStart = $sqlProcess.TotalProcessorTime.TotalMilliseconds
$queue = [System.Collections.Generic.Queue[object]]::new()
for ($round = 1; $round -le $Repeats; $round++) {
    foreach ($workload in $Workloads.Split(',')) {
        if ($workload -notmatch '^[a-zA-Z0-9_]+$') { throw 'Invalid workload' }
        $queue.Enqueue(@{ Workload = $workload; Iteration = $round })
    }
}
$running = [System.Collections.Generic.List[object]]::new()
$records = [System.Collections.Generic.List[object]]::new()
$watch = [System.Diagnostics.Stopwatch]::StartNew()
$lastProgress = 0
$peakSqlMiB = 0.0
$peakCombinedPhpMiB = 0.0
while ($queue.Count -gt 0 -or $running.Count -gt 0) {
    while ($running.Count -lt $Concurrency -and $queue.Count -gt 0) {
        $job = $queue.Dequeue()
        $process = [System.Diagnostics.Process]::new()
        $process.StartInfo.FileName = $php
        $process.StartInfo.Arguments = "-d memory_limit=$($MemoryMiB)M -d opcache.enable_cli=1 -d opcache.jit=disable tests/performance/worker.php $($job.Workload) $Label $($job.Iteration)"
        if ($Reference) { $process.StartInfo.Arguments += ' reference' }
        $process.StartInfo.WorkingDirectory = $root
        $process.StartInfo.UseShellExecute = $false
        $process.StartInfo.CreateNoWindow = $true
        $process.StartInfo.RedirectStandardOutput = $true
        $process.StartInfo.RedirectStandardError = $true
        [void]$process.Start()
        $job.Process = $process
        $job.Output = $process.StandardOutput.ReadToEndAsync()
        $job.Error = $process.StandardError.ReadToEndAsync()
        $job.Watch = [System.Diagnostics.Stopwatch]::StartNew()
        $job.PeakMiB = 0.0
        $job.CpuMs = 0.0
        $job.Timeout = $false
        $running.Add($job)
    }
    foreach ($job in @($running.ToArray())) {
        $process = $job.Process
        $process.Refresh()
        if (-not $process.HasExited) {
            $job.PeakMiB = [Math]::Max($job.PeakMiB, $process.WorkingSet64 / 1MB)
            $job.CpuMs = $process.TotalProcessorTime.TotalMilliseconds
            if ($job.Watch.Elapsed.TotalSeconds -gt $DeadlineSeconds) { $job.Timeout = $true; $process.Kill(); $process.WaitForExit() }
        }
        if ($process.HasExited) {
            $process.WaitForExit()
            $stdout = $job.Output.Result
            $stderr = $job.Error.Result
            $prefix = Join-Path $resultDirectory "$Label-$($job.Workload)-$($job.Iteration)"
            [System.IO.File]::WriteAllText("$prefix.stdout.txt", $stdout)
            [System.IO.File]::WriteAllText("$prefix.stderr.txt", $stderr)
            $record = [ordered]@{ workload=$job.Workload; iteration=$job.Iteration; exit_code=$process.ExitCode; timeout=$job.Timeout; wall_ms=$job.Watch.Elapsed.TotalMilliseconds; php_cpu_ms=$job.CpuMs; peak_working_set_mib=$job.PeakMiB }
            $records.Add($record)
            Write-Output ("{0} #{1}: exit={2}, wall={3:N0}ms, CPU={4:N0}ms, RAM={5:N1}MiB" -f $job.Workload,$job.Iteration,$process.ExitCode,$record.wall_ms,$record.php_cpu_ms,$record.peak_working_set_mib)
            [void]$running.Remove($job)
            $process.Dispose()
        }
    }
    $sqlProcess.Refresh()
    $peakSqlMiB = [Math]::Max($peakSqlMiB, $sqlProcess.WorkingSet64 / 1MB)
    $combinedPhp = 0.0
    foreach ($job in $running) { if (-not $job.Process.HasExited) { $combinedPhp += $job.Process.WorkingSet64 / 1MB } }
    $peakCombinedPhpMiB = [Math]::Max($peakCombinedPhpMiB, $combinedPhp)
    if ($watch.Elapsed.TotalSeconds - $lastProgress -gt 30) { Write-Output "Progress: $($records.Count) finished, $($running.Count) running, $($queue.Count) queued"; $lastProgress = $watch.Elapsed.TotalSeconds }
    Start-Sleep -Milliseconds 200
}
$sqlProcess.Refresh()
$report = [ordered]@{ label=$Label; concurrency=$Concurrency; repeats=$Repeats; memory_limit_mib=$MemoryMiB; deadline_seconds=$DeadlineSeconds; logical_processors=[Environment]::ProcessorCount; wall_ms=$watch.Elapsed.TotalMilliseconds; sql_process_cpu_ms=$sqlProcess.TotalProcessorTime.TotalMilliseconds-$sqlCpuStart; peak_sql_working_set_mib=$peakSqlMiB; peak_combined_php_working_set_mib=$peakCombinedPhpMiB; records=$records.ToArray() }
$report | ConvertTo-Json -Depth 8 | Set-Content (Join-Path $resultDirectory "$Label-processes.json")
