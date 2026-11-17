#!/usr/bin/env pwsh
<#
.SYNOPSIS
    Runs the Playwright end-to-end suite (frontend/e2e) against the real backend.

.DESCRIPTION
    1. Creates and migrates an isolated test database (APP_ENV=test, TEST_TOKEN=<token>,
       database app_test<token>), dropping a leftover one first.
    2. Creates the three accounts used by the scenarios (app:developer:create --password-stdin).
    3. Builds the frontend (npm run build, into public/build).
    4. Starts the PHP built-in server on localhost:<port> with APP_ENV=test and TEST_TOKEN.
    5. Runs `npx playwright test` in frontend/ with the remaining arguments.
    6. Always (success, failure or Ctrl+C): stops the server, then drops the database and removes
       the storage and cache dirs of the token (bin/test.ps1 -Drop).
    The exit code of Playwright is propagated. See README.md, "End-to-end tests".

.PARAMETER Token
    Isolation token (default: $env:E2E_TEST_TOKEN, else "_e2e"), same format as bin/test.ps1.

.PARAMETER Port
    Port of the PHP built-in server (default: $env:E2E_PORT, else 8123).

.PARAMETER SkipBuild
    Reuses the current public/build instead of running npm run build.

.EXAMPLE
    pwsh bin/e2e.ps1
.EXAMPLE
    pwsh bin/e2e.ps1 -Token _t190 -Port 8190 --headed
#>
param(
    [string]$Token = '',
    [int]$Port = 0,
    [switch]$SkipBuild,
    [Parameter(ValueFromRemainingArguments)]
    $PlaywrightArgs
)

$ErrorActionPreference = 'Stop'

$projectDir = Split-Path -Parent $PSScriptRoot
Set-Location $projectDir

if ('' -eq $Token) {
    $Token = if ($env:E2E_TEST_TOKEN) { $env:E2E_TEST_TOKEN } else { '_e2e' }
}
if (-not $Token.StartsWith('_')) {
    $Token = "_$Token"
}
if ($Token -cnotmatch '^[A-Za-z0-9_]{1,20}$') {
    [Console]::Error.WriteLine("Invalid token '$Token': expected ^[A-Za-z0-9_]{1,20}$ (e.g. _e2e).")
    exit 2
}
if (0 -eq $Port) {
    $Port = if ($env:E2E_PORT) { [int]$env:E2E_PORT } else { 8123 }
}
if ($null -eq $PlaywrightArgs) {
    $PlaywrightArgs = @()
}

$env:APP_ENV = 'test'
$env:TEST_TOKEN = $Token

# Accounts of the scenarios: frontend/e2e/accounts.ts reads the same variables.
$password = 'e2e-password-0123456789'
$accounts = @(
    @{ Email = 'alice@e2e.test'; Name = 'Alice E2E' },
    @{ Email = 'bob@e2e.test'; Name = 'Bob E2E' },
    @{ Email = 'carol@e2e.test'; Name = 'Carol E2E' }
)
$env:E2E_PASSWORD = $password
$env:E2E_BASE_URL = "http://localhost:$Port"

function Invoke-Checked([string]$What, [scriptblock]$Command) {
    & $Command
    if (0 -ne $LASTEXITCODE) {
        throw "$What failed (exit code $LASTEXITCODE)."
    }
}

$server = $null
$exitCode = 1
try {
    Write-Host "== Database app_test$Token"
    & php bin/console doctrine:database:drop --force --if-exists --env=test | Out-Null
    Invoke-Checked 'doctrine:database:create' { php bin/console doctrine:database:create --env=test }
    Invoke-Checked 'doctrine:migrations:migrate' { php bin/console doctrine:migrations:migrate --no-interaction --env=test }

    Write-Host '== Accounts'
    foreach ($account in $accounts) {
        Invoke-Checked "app:developer:create $($account.Email)" {
            $password | php bin/console app:developer:create $account.Email $account.Name --password-stdin --env=test
        }
    }

    if (-not $SkipBuild) {
        Write-Host '== Frontend build'
        Push-Location frontend
        try {
            Invoke-Checked 'npm run build' { npm run build }
        } finally {
            Pop-Location
        }
    }

    Write-Host "== PHP server on localhost:$Port"
    # The built-in server handles one request at a time: without debug (no resource freshness
    # checks on every request), it answers several times faster. The cache is warmed up first.
    $env:APP_DEBUG = '0'
    Invoke-Checked 'cache:warmup' { php bin/console cache:warmup --env=test --no-debug }
    # Without variables_order=EGPCS the built-in server ignores APP_ENV and TEST_TOKEN (dev database).
    New-Item -ItemType Directory -Force var/log | Out-Null
    $server = Start-Process -FilePath php -ArgumentList @('-d', 'variables_order=EGPCS', '-S', "localhost:$Port", '-t', 'public') `
        -PassThru -NoNewWindow -RedirectStandardOutput "var/log/e2e$Token-server.log" -RedirectStandardError "var/log/e2e$Token-server.err.log"
    $ready = $false
    for ($i = 0; $i -lt 60 -and -not $ready; $i++) {
        Start-Sleep -Milliseconds 500
        try {
            $health = Invoke-RestMethod -Uri "$($env:E2E_BASE_URL)/api/health" -TimeoutSec 5
            $ready = 'ok' -eq $health.database
        } catch {
            $ready = $false
        }
    }
    if (-not $ready) {
        throw "The PHP server did not answer on $($env:E2E_BASE_URL)/api/health."
    }

    Write-Host '== Playwright'
    Push-Location frontend
    try {
        & npx playwright test @PlaywrightArgs
        $exitCode = $LASTEXITCODE
    } finally {
        Pop-Location
    }
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    $exitCode = 1
} finally {
    if ($null -ne $server) {
        Write-Host '== Stopping the PHP server'
        # php is a .bat wrapper on some machines: kill the whole process tree.
        & taskkill /PID $server.Id /T /F 2>&1 | Out-Null
    }
    Write-Host "== Cleanup of the token $Token"
    & pwsh -NoProfile -File (Join-Path $PSScriptRoot 'test.ps1') -Token $Token -Drop
}

exit $exitCode
