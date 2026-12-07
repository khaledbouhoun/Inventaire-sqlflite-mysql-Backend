# Rehearses the new migrations on a RESTORED COPY of the production backup,
# in a separate local database. Never run it against the production server.
#
#   .\tools\migration-rehearsal\rehearse.ps1 -Dump C:\backups\zakawatt_inventaire.sql `
#       -MysqlUser root -Database zakawatt_rehearsal
#
# Requirements: local MySQL 8 (mysql.exe on PATH or -MysqlBin), PHP >= 8.2,
# `composer install` done in this repository (branch claude/zealous-mendel-y1wava).
# The script:
#   1. refuses a dump that contains CREATE DATABASE / USE (it could target another database);
#   2. refuses a database name that already exists (nothing is overwritten);
#   3. imports the dump, records row counts + checksums + indexes/foreign keys;
#   4. runs `php artisan migrate` against that database only (environment
#      variables override .env; no .env is read or changed);
#   5. records the same values again and compares them; runs migrate a second time.
# Output files go to .\rehearsal-<timestamp>\ (git-ignored). They contain only
# counts and checksums, no data.
param(
    [Parameter(Mandatory = $true)][string]$Dump,
    [string]$Database = 'zakawatt_rehearsal',
    [string]$MysqlUser = 'root',
    [string]$MysqlHost = '127.0.0.1',
    [int]$MysqlPort = 3306,
    [string]$MysqlBin = 'mysql'
)
$ErrorActionPreference = 'Stop'
$repo = Resolve-Path (Join-Path $PSScriptRoot '..\..')
$here = $PSScriptRoot
if ($Database -match 'zakawatt_inventaire$') { throw "Use a rehearsal database name, not '$Database'." }
if (-not (Test-Path $Dump)) { throw "Dump not found: $Dump" }

$bad = Select-String -Path $Dump -Pattern '^\s*(CREATE\s+DATABASE|USE\s+`?\w)' -List
if ($bad) { throw "The dump contains '$($bad.Line.Trim())'. Remove that line from a COPY of the dump, then retry." }

$securePwd = Read-Host "MySQL password for $MysqlUser (local server)" -AsSecureString
$pwd = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePwd))
$env:MYSQL_PWD = $pwd
$my = @('-u', $MysqlUser, '-h', $MysqlHost, '-P', "$MysqlPort", '--default-character-set=utf8mb4')

$exists = & $MysqlBin @my -N -e "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$Database'"
if ("$exists".Trim() -ne '0') { throw "Database '$Database' already exists. Choose another -Database name (nothing was changed)." }

$out = Join-Path $repo ("rehearsal-" + (Get-Date -Format 'yyyyMMdd-HHmmss'))
New-Item -ItemType Directory $out | Out-Null

& $MysqlBin @my -e "CREATE DATABASE ``$Database`` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
Write-Host "Importing $Dump into $Database ..."
# cmd redirection keeps the dump's bytes unchanged (a PowerShell pipe would re-encode it).
$dumpPath = (Resolve-Path $Dump).Path
cmd /c "`"$MysqlBin`" -u $MysqlUser -h $MysqlHost -P $MysqlPort --default-character-set=utf8mb4 $Database < `"$dumpPath`""
if ($LASTEXITCODE -ne 0) { throw 'Import failed.' }

function Snap($name) {
    Get-Content (Join-Path $here 'snapshot.sql') -Raw | & $MysqlBin @my $Database > (Join-Path $out "$name-data.txt")
    Get-Content (Join-Path $here 'schema.sql') -Raw | & $MysqlBin @my $Database > (Join-Path $out "$name-schema.txt")
}
Snap 'before'

$env:DB_CONNECTION = 'mysql'; $env:DB_HOST = $MysqlHost; $env:DB_PORT = "$MysqlPort"
$env:DB_DATABASE = $Database; $env:DB_USERNAME = $MysqlUser; $env:DB_PASSWORD = $pwd
if (-not $env:APP_KEY) { $env:APP_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=' }
Push-Location $repo
try {
    php artisan migrate:status --no-ansi | Tee-Object (Join-Path $out 'status-before.txt')
    php artisan migrate --force --no-ansi | Tee-Object (Join-Path $out 'migrate.txt')
    if ($LASTEXITCODE -ne 0) { throw 'migrate failed: see migrate.txt (the rehearsal database is left as is for inspection).' }
    php artisan migrate --force --no-ansi | Tee-Object (Join-Path $out 'migrate-again.txt')
} finally { Pop-Location }

Snap 'after'
Get-Content (Join-Path $here 'verify_after.sql') -Raw | & $MysqlBin @my -t $Database | Tee-Object (Join-Path $out 'verify.txt')

$d1 = Get-Content (Join-Path $out 'before-data.txt'); $d2 = Get-Content (Join-Path $out 'after-data.txt')
if (Compare-Object $d1 $d2) { Write-Host 'DATA CHANGED: compare before-data.txt and after-data.txt' -ForegroundColor Red }
else { Write-Host 'Existing data identical before/after (row counts and checksums of every original column).' -ForegroundColor Green }
Write-Host 'Index / foreign key differences (only additions are expected):'
Compare-Object (Get-Content (Join-Path $out 'before-schema.txt')) (Get-Content (Join-Path $out 'after-schema.txt')) | Format-Table -AutoSize
Remove-Item Env:MYSQL_PWD, Env:DB_PASSWORD
Write-Host "Results: $out  (drop the rehearsal database yourself when done: DROP DATABASE ``$Database``;)"
