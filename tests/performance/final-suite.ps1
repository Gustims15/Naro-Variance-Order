$ErrorActionPreference = 'Stop'
Set-Location (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
if (Test-Path -LiteralPath 'storage/performance/Nora_ppc_perf_20261228/results/reference_v2-processes.json') {
    throw 'The full suite already ran. Read the checkpoint and run only unresolved workloads under a new label.'
}
$manifest = Get-Content 'storage/performance/Nora_ppc_perf_20261228/synthetic-manifest.json' -Raw | ConvertFrom-Json
$entries = @($manifest.PSObject.Properties.Value)
if ($entries.Count -ne 12 -or @($entries | Where-Object fixture_revision -ne 2).Count -ne 0) { throw 'Corrected fixtures are incomplete' }
# Refresh only manifests pinned to corrected active revisions; no data is seeded again.
php tests/performance/prepare.php
if ($LASTEXITCODE -ne 0) { throw 'Manifest preparation failed' }
php tests/performance/indexes.php down
if ($LASTEXITCODE -ne 0) { throw 'Reference index setup failed' }
try {
    & $PSScriptRoot/run.ps1 -Label reference_v2 -Reference -Repeats 1 -MemoryMiB 512 -Workloads 'dashboard_weekly,dashboard_monthly,summary_data,monthly_data,export_monthly'
} finally {
    php tests/performance/indexes.php up
    if ($LASTEXITCODE -ne 0) { throw 'Reporting indexes were not restored' }
}
& $PSScriptRoot/run.ps1 -Label final_v2 -Repeats 1 -MemoryMiB 512 -Workloads 'dashboard_weekly,dashboard_monthly,dashboard_endpoint,import_preview,monthly_data,summary_data,export_NEW_PRODUCT,export_NEW_ORDER,export_monthly,export_summary'
& $PSScriptRoot/run.ps1 -Label exports_v2 -Concurrency 2 -Repeats 1 -MemoryMiB 512 -Workloads 'export_ORDER,export_ORDER_VARIANCE'
& $PSScriptRoot/run.ps1 -Label mixed_v2 -Concurrency 4 -Repeats 2 -MemoryMiB 512 -Workloads 'dashboard_weekly,dashboard_monthly,import_pipeline,export_summary'
& $PSScriptRoot/run.ps1 -Label stress_v2 -Concurrency 8 -Repeats 24 -MemoryMiB 512 -Workloads 'dashboard_weekly'
