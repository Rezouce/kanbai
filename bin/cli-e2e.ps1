#!/usr/bin/env pwsh
<#
.SYNOPSIS
    Runs the integration suite of the kanbai CLI (cli/test-e2e) against the real backend.

.DESCRIPTION
    1. Creates and migrates an isolated test database (APP_ENV=test, TEST_TOKEN=<token>,
       database app_test<token>), dropping a leftover one first.
    2. Creates the developer of the scenario (app:developer:create --password-stdin).
    3. Starts the PHP built-in server on localhost:<port> with APP_ENV=test, TEST_TOKEN and
       MCP_ALLOWED_HOSTS=localhost.
    4. Prepares the data through the JSON API, as the developer (session login): a team the
       developer is a member of, a project, a task type associated with the team (no approval, no
       story points required), and an active sprint holding one To do task. Reads the MCP token of
       the developer (GET /api/me/settings); it is never printed.
    5. Builds the CLI (npm run build in cli/) and runs `npm run e2e` (vitest, cli/test-e2e) with
       KANBAI_URL, KANBAI_TOKEN and the IDs of the prepared data (KANBAI_E2E_*).
    6. Always (success, failure or Ctrl+C): stops the server, then drops the database and removes
       the storage and cache dirs of the token (bin/test.ps1 -Drop).
    The exit code of vitest is propagated. See README.md, "CLI".

.PARAMETER Token
    Isolation token (default: $env:CLI_E2E_TEST_TOKEN, else "_cli"), same format as bin/test.ps1.

.PARAMETER Port
    Port of the PHP built-in server (default: $env:CLI_E2E_PORT, else 8124).

.PARAMETER SkipBuild
    Reuses the current cli/dist instead of running npm run build.

.EXAMPLE
    pwsh bin/cli-e2e.ps1
.EXAMPLE
    pwsh bin/cli-e2e.ps1 -Token _t206 -Port 8206 --reporter=verbose
#>
param(
    [string]$Token = '',
    [int]$Port = 0,
    [switch]$SkipBuild,
    [Parameter(ValueFromRemainingArguments)]
    $VitestArgs
)

$ErrorActionPreference = 'Stop'

$projectDir = Split-Path -Parent $PSScriptRoot
Set-Location $projectDir

if ('' -eq $Token) {
    $Token = if ($env:CLI_E2E_TEST_TOKEN) { $env:CLI_E2E_TEST_TOKEN } else { '_cli' }
}
if (-not $Token.StartsWith('_')) {
    $Token = "_$Token"
}
if ($Token -cnotmatch '^[A-Za-z0-9_]{1,20}$') {
    [Console]::Error.WriteLine("Invalid token '$Token': expected ^[A-Za-z0-9_]{1,20}$ (e.g. _cli).")
    exit 2
}
if (0 -eq $Port) {
    $Port = if ($env:CLI_E2E_PORT) { [int]$env:CLI_E2E_PORT } else { 8124 }
}
if ($null -eq $VitestArgs) {
    $VitestArgs = @()
}

$env:APP_ENV = 'test'
$env:TEST_TOKEN = $Token
$env:MCP_ALLOWED_HOSTS = 'localhost'

$email = 'agent@cli-e2e.test'
$name = 'Agent CLI E2E'
$password = 'cli-e2e-password-0123456789'
$baseUrl = "http://localhost:$Port"

function Invoke-Checked([string]$What, [scriptblock]$Command) {
    & $Command
    if (0 -ne $LASTEXITCODE) {
        throw "$What failed (exit code $LASTEXITCODE)."
    }
}

# JSON API call with the session of the developer; throws on any non-2xx status.
function Invoke-Api([string]$Method, [string]$Path, $Body = $null) {
    $parameters = @{
        Method = $Method
        Uri = "$baseUrl$Path"
        WebSession = $script:session
        ContentType = 'application/json'
        TimeoutSec = 30
    }
    if ($null -ne $Body) {
        $parameters.Body = ConvertTo-Json -InputObject $Body -Depth 20 -Compress
    }
    try {
        return Invoke-RestMethod @parameters
    } catch {
        throw "$Method $Path failed: $($_.Exception.Message) $($_.ErrorDetails.Message)"
    }
}

$server = $null
$exitCode = 1
try {
    Write-Host "== Database app_test$Token"
    & php bin/console doctrine:database:drop --force --if-exists --env=test | Out-Null
    Invoke-Checked 'doctrine:database:create' { php bin/console doctrine:database:create --env=test }
    Invoke-Checked 'doctrine:migrations:migrate' { php bin/console doctrine:migrations:migrate --no-interaction --env=test }

    Write-Host '== Account'
    Invoke-Checked "app:developer:create $email" {
        $password | php bin/console app:developer:create $email $name --password-stdin --env=test
    }

    Write-Host "== PHP server on localhost:$Port"
    # Same settings as bin/e2e.ps1: no debug (faster single-threaded server), cache warmed up first,
    # variables_order=EGPCS so that the server sees APP_ENV, TEST_TOKEN and MCP_ALLOWED_HOSTS.
    $env:APP_DEBUG = '0'
    Invoke-Checked 'cache:warmup' { php bin/console cache:warmup --env=test --no-debug }
    New-Item -ItemType Directory -Force var/log | Out-Null
    $server = Start-Process -FilePath php -ArgumentList @('-d', 'variables_order=EGPCS', '-S', "localhost:$Port", '-t', 'public') `
        -PassThru -NoNewWindow -RedirectStandardOutput "var/log/cli-e2e$Token-server.log" -RedirectStandardError "var/log/cli-e2e$Token-server.err.log"
    $ready = $false
    for ($i = 0; $i -lt 60 -and -not $ready; $i++) {
        Start-Sleep -Milliseconds 500
        try {
            $health = Invoke-RestMethod -Uri "$baseUrl/api/health" -TimeoutSec 5
            $ready = 'ok' -eq $health.database
        } catch {
            $ready = $false
        }
    }
    if (-not $ready) {
        throw "The PHP server did not answer on $baseUrl/api/health."
    }

    Write-Host '== Data (JSON API)'
    $script:session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $me = Invoke-Api POST '/api/login' @{ email = $email; password = $password }
    $team = Invoke-Api POST '/api/teams' @{ name = 'CLI team' }
    Invoke-Api PUT "/api/teams/$($team.id)/members/$($me.id)" | Out-Null
    $project = Invoke-Api POST '/api/projects' @{ name = 'CLI project' }
    $type = Invoke-Api POST '/api/task-types' @{ name = 'CLI type' }
    Invoke-Api PUT "/api/teams/$($team.id)/task-types/$($type.id)" | Out-Null
    Invoke-Api PATCH "/api/teams/$($team.id)/task-types/$($type.id)" @{ requiredApprovals = 0; storyPointsRequired = $false } | Out-Null
    $dod = @{ type = 'doc'; content = @(@{ type = 'paragraph'; content = @(@{ type = 'text'; text = 'Done when the agent finishes it.' }) }) }
    $sprintTask = Invoke-Api POST '/api/tasks' @{ title = 'Ready for the agent'; teamId = $team.id; typeId = $type.id; projectId = $project.id; dod = $dod }
    Invoke-Api POST "/api/teams/$($team.id)/sprints" @{ tasks = @(@{ taskId = $sprintTask.id; storyPoints = $null }); confirmMissingStoryPoints = $true } | Out-Null
    $settings = Invoke-Api GET '/api/me/settings'
    if ([string]::IsNullOrEmpty($settings.mcpToken)) {
        throw 'GET /api/me/settings returned no MCP token.'
    }

    $env:KANBAI_URL = $baseUrl
    $env:KANBAI_TOKEN = $settings.mcpToken
    $env:KANBAI_E2E_DEVELOPER_ID = [string]$me.id
    $env:KANBAI_E2E_TEAM_ID = [string]$team.id
    $env:KANBAI_E2E_PROJECT_ID = [string]$project.id
    $env:KANBAI_E2E_TYPE_ID = [string]$type.id
    $env:KANBAI_E2E_TASK_ID = [string]$sprintTask.id

    Push-Location cli
    try {
        if (-not $SkipBuild) {
            Write-Host '== CLI build'
            Invoke-Checked 'npm run build' { npm run build }
        }

        Write-Host '== CLI scenario (vitest)'
        # Quoted: PowerShell swallows a bare -- instead of passing it to npm.
        & npm run e2e '--' @VitestArgs
        $exitCode = $LASTEXITCODE
    } finally {
        Pop-Location
    }
} catch {
    [Console]::Error.WriteLine($_.Exception.Message)
    $exitCode = 1
} finally {
    Remove-Item Env:KANBAI_TOKEN -ErrorAction SilentlyContinue
    if ($null -ne $server) {
        Write-Host '== Stopping the PHP server'
        # php is a .bat wrapper on some machines: kill the whole process tree.
        & taskkill /PID $server.Id /T /F 2>&1 | Out-Null
    }
    Write-Host "== Cleanup of the token $Token"
    & pwsh -NoProfile -File (Join-Path $PSScriptRoot 'test.ps1') -Token $Token -Drop
}

exit $exitCode
