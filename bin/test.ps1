#!/usr/bin/env pwsh
<#
.SYNOPSIS
    Runs the PHP test suite in a test environment isolated by TEST_TOKEN.

.DESCRIPTION
    Several agents/developers can run the suite at the same time on one machine: each run
    uses its own token, which suffixes the test database (app_test<token>), the test
    storage dir (var/storage_test<token>) and the test cache dir (var/cache/test<token>).
    See README.md, "Running tests in parallel".

    Normal mode: creates the database if needed, runs the migrations, then php bin/phpunit
    with the remaining arguments; the exit code of phpunit is propagated.
    -Drop mode: drops the database and removes the storage and cache dirs of the token.

.PARAMETER Token
    Isolation token, e.g. "_a1". A leading "_" is added when missing ("a1" -> "_a1").
    Must match ^[A-Za-z0-9_]{1,20}$ (leading "_" included). Without a token, the shared
    historical environment (app_test, var/storage_test, var/cache/test) is used.

.EXAMPLE
    pwsh bin/test.ps1 -Token _a1 --fail-on-risky tests/Functional/Health
.EXAMPLE
    pwsh bin/test.ps1 -Token _a1 -Drop
#>
param(
    [string]$Token = '',
    [switch]$Drop,
    [Parameter(ValueFromRemainingArguments)]
    $PhpunitArgs
)

$ErrorActionPreference = 'Stop'

$projectDir = Split-Path -Parent $PSScriptRoot
Set-Location $projectDir

if ('' -ne $Token -and -not $Token.StartsWith('_')) {
    $Token = "_$Token"
}

if ('' -ne $Token -and $Token -cnotmatch '^[A-Za-z0-9_]{1,20}$') {
    [Console]::Error.WriteLine("Invalid token '$Token': expected ^[A-Za-z0-9_]{1,20}$ (e.g. _a1).")
    exit 2
}

$env:TEST_TOKEN = $Token

function Invoke-Console([string[]]$Arguments) {
    & php bin/console @Arguments
    if (0 -ne $LASTEXITCODE) {
        [Console]::Error.WriteLine("php bin/console $($Arguments -join ' ') failed (exit code $LASTEXITCODE).")
        exit $LASTEXITCODE
    }
}

if ($Drop) {
    if ('' -eq $Token) {
        [Console]::Error.WriteLine('-Drop requires a -Token: the shared test environment is never dropped.')
        exit 2
    }

    & php bin/console doctrine:database:drop --force --if-exists --env=test
    $dropExitCode = $LASTEXITCODE

    foreach ($dir in @("var/storage_test$Token", "var/cache/test$Token")) {
        if (Test-Path -LiteralPath $dir) {
            Remove-Item -LiteralPath $dir -Recurse -Force
        }
    }

    exit $dropExitCode
}

Invoke-Console @('doctrine:database:create', '--if-not-exists', '--env=test')
Invoke-Console @('doctrine:migrations:migrate', '--no-interaction', '--env=test')

if ($null -eq $PhpunitArgs) {
    $PhpunitArgs = @()
}

# An array passed to a native command is expanded into one argument per element.
& php bin/phpunit $PhpunitArgs
exit $LASTEXITCODE
