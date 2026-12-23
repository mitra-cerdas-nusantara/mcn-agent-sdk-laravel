# Serve the Testbench workbench with the MCN_* variables of this window.
# `testbench serve` is not used: with the usual variables_order=GPCS, env() is empty
# inside HTTP requests, and the default database is SQLite :memory:.
param(
    [int]$Port = 8099,
    # Keep the existing database instead of running migrate:fresh + seed.
    [switch]$NoSeed
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$db = Join-Path $root 'storage\workbench.sqlite'
$skeleton = 'vendor/orchestra/testbench-core/laravel'

# Restored on exit so nothing leaks into the caller's window.
$saved = @{}
foreach ($name in 'DB_CONNECTION', 'DB_DATABASE', 'TESTBENCH_WORKING_PATH', 'MCN_ENDPOINT_URL', 'APP_DEBUG', 'APP_KEY') {
    $saved[$name] = [Environment]::GetEnvironmentVariable($name)
}

Push-Location $root
try {
    $env:DB_CONNECTION = 'sqlite'
    $env:DB_DATABASE = $db
    $env:TESTBENCH_WORKING_PATH = $root
    if (-not $env:MCN_ENDPOINT_URL) { $env:MCN_ENDPOINT_URL = "http://127.0.0.1:$Port/mcn/mcp" }
    if (-not $env:APP_DEBUG) { $env:APP_DEBUG = 'true' }
    # The skeleton has no .env, so an unset key makes every request fail.
    if (-not $env:APP_KEY) {
        $bytes = [byte[]]::new(32)
        [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
        $env:APP_KEY = 'base64:' + [Convert]::ToBase64String($bytes)
    }

    $isNew = -not (Test-Path $db)
    if ($isNew) {
        New-Item -ItemType Directory -Force (Split-Path -Parent $db) | Out-Null
        New-Item -ItemType File $db | Out-Null
    }
    if ($isNew -or -not $NoSeed) {
        php -d variables_order=EGPCS vendor/bin/testbench migrate:fresh --seeder="Workbench\Database\Seeders\DatabaseSeeder"
        if ($LASTEXITCODE -ne 0) { throw "migrate:fresh failed (exit $LASTEXITCODE)" }
    }

    $mcnUrl = if ($env:MCN_URL) { $env:MCN_URL } else { '(empty: conformance defaults)' }
    Write-Host "Workbench : http://127.0.0.1:$Port/  (effective config shown there)"
    Write-Host "Database  : $db"
    Write-Host "MCN_URL   : $mcnUrl"
    Write-Host "Endpoint  : $env:MCN_ENDPOINT_URL"

    php -d variables_order=EGPCS -S "127.0.0.1:$Port" -t "$skeleton/public" "$skeleton/server.php"
}
finally {
    foreach ($name in $saved.Keys) { [Environment]::SetEnvironmentVariable($name, $saved[$name]) }
    Pop-Location
}
