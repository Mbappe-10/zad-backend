#Requires -Version 5.1
<#
.SYNOPSIS
  Restores a ZAD Sync backup into a SEPARATE, EMPTY test database. Refuses production.

.DESCRIPTION
  - Checks the .sha256 file and the HMAC (wrong passphrase or changed file = stop).
  - Refuses when the target host+database equal the production connection saved by setup,
    or when the target database already has tables.
  - Restores with pg_restore, then compares row counts with the backup manifest.

.EXAMPLE
  # Target: a local PostgreSQL test database you created, e.g. createdb zad_restore_test
  powershell -ExecutionPolicy Bypass -File .\zad-restore.ps1 -Backup C:\Users\me\ZadBackups\zadsync-db-2026-12-05_030000.zbk
  (it then asks for the TARGET connection string, e.g. postgresql://postgres:pw@localhost:5432/zad_restore_test)
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$Backup
)

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'ZadBackup.psm1') -Force
Assert-PgTools @('pg_restore', 'psql')

if (-not (Test-Path $Backup)) { throw "Backup file not found: $Backup" }
$shaFile = "$Backup.sha256"
if (Test-Path $shaFile) {
    $expected = ((Get-Content $shaFile -Raw).Trim() -split '\s+')[0]
    if ((Get-FileSha256 $Backup) -ne $expected) { throw 'SHA-256 does not match the .sha256 file: the backup was changed or damaged.' }
    Write-Host 'SHA-256 OK'
}
$manifestPath = [IO.Path]::ChangeExtension($Backup, '.json')
$manifest = if (Test-Path $manifestPath) { Get-Content -Raw $manifestPath | ConvertFrom-Json } else { $null }

# Production as saved by setup (only host and database name are compared; nothing is printed).
$prod = Set-PgEnvironment (Get-ZadSecret 'connection'); Clear-PgEnvironment

Write-Host 'Connection string of the EMPTY TEST database to restore into (never production):'
$targetConn = Read-Host -AsSecureString 'Target connection string'
$target = Set-PgEnvironment $targetConn
$plain = Join-Path $env:TEMP ("zad-restore-" + [Guid]::NewGuid().ToString('N') + '.dump')
try {
    if ($target.Host -eq $prod.Host -and $target.Database -eq $prod.Database) { throw 'Refused: the target is the production database.' }
    if ($target.Host -like '*neon.tech' -and $target.Host -eq $prod.Host) { throw 'Refused: the target is on the production Neon endpoint.' }
    $existing = (& psql -X -A -t -c "select count(*) from information_schema.tables where table_schema='public'" 2>&1)
    if ($LASTEXITCODE -ne 0) { throw "Cannot connect to the target: $existing" }
    if ([int]"$existing".Trim() -gt 0) { throw 'Refused: the target database is not empty. Create a new empty database for the test.' }

    Unprotect-ZadFile $Backup $plain (Get-ZadSecret 'passphrase')
    if ($manifest -and (Get-FileSha256 $plain) -ne $manifest.dump_sha256) { throw 'Decrypted dump does not match the manifest.' }

    & pg_restore --no-owner --no-privileges --exit-on-error --dbname=$env:PGDATABASE "$plain"
    if ($LASTEXITCODE -ne 0) { throw "pg_restore failed (exit $LASTEXITCODE)" }

    $bad = 0
    if ($manifest -and $manifest.row_counts) {
        foreach ($p in $manifest.row_counts.PSObject.Properties) {
            $n = [long]"$(& psql -X -A -t -c "select count(*) from public.$($p.Name)")".Trim()
            $ok = $n -eq [long]$p.Value
            if (-not $ok) { $bad++ }
            Write-Host ("{0,-32} backup={1,10} restored={2,10} {3}" -f $p.Name, $p.Value, $n, ($(if ($ok) { 'OK' } else { 'MISMATCH' })))
        }
    }
    if ($bad -gt 0) { throw "$bad table(s) differ from the backup manifest." }
    Write-Host "RESTORE OK into $($target.Database) on $($target.Host)" -ForegroundColor Green
} finally {
    Remove-Item $plain -Force -ErrorAction SilentlyContinue
    Clear-PgEnvironment
}
