#Requires -Version 5.1
<#
.SYNOPSIS
  Daily encrypted backup of the ZAD Sync production database (read-only on production).

.DESCRIPTION
  1. Checks pg_dump / pg_restore / psql exist and that the server answers (no secret is printed).
  2. pg_dump in custom format (-Fc): a full, compressed, restorable dump.
  3. Checks the dump is readable (pg_restore --list) and counts key tables.
  4. Encrypts it (AES-256 + HMAC, see ZadBackup.psm1), deletes the plain dump.
  5. Decrypts the new file to a temp copy and compares SHA-256: the backup on disk is proven readable.
  6. Writes <name>.zbk, <name>.zbk.sha256, <name>.json (manifest) and appends to backup.log.
  7. Retention: deletes backups older than retention_days, but always keeps the newest verified backup
     and at least min_keep backups.

  Never writes to production. Exit code 0 = verified backup made; 1 = failed (see backup.log).
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'ZadBackup.psm1') -Force

$cfg = Get-ZadConfig
$dir = $cfg.backup_dir
New-Item -ItemType Directory -Force -Path $dir | Out-Null
$log = Join-Path $dir 'backup.log'
function Log([string]$m) { $line = "$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss') $m"; Add-Content -Path $log -Value $line -Encoding UTF8; Write-Host $line }

$stamp = Get-Date -Format 'yyyy-MM-dd_HHmmss'
$name = "zadsync-db-$stamp"
$plain = Join-Path $env:TEMP "$name.dump"
$check = Join-Path $env:TEMP "$name.check.dump"
$enc = Join-Path $dir "$name.zbk"
$exit = 1

try {
    Assert-PgTools @('pg_dump', 'pg_restore', 'psql')
    $target = Set-PgEnvironment (Get-ZadSecret 'connection')
    $pass = Get-ZadSecret 'passphrase'
    Log "START $name host=$($target.Host) db=$($target.Database)"

    $server = (& psql -X -A -t -c 'show server_version_num' 2>&1)
    if ($LASTEXITCODE -ne 0) { throw "Cannot connect: $server" }
    $serverMajor = [int]([int]"$server".Trim() / 10000)
    $dumpVersion = (& pg_dump --version)
    $clientMajor = [int](([regex]'(\d+)\.').Match($dumpVersion).Groups[1].Value)
    if ($clientMajor -lt $serverMajor) { throw "pg_dump $clientMajor is older than the server ($serverMajor). Install PostgreSQL $serverMajor client tools." }

    $counts = [ordered]@{}
    foreach ($t in $cfg.check_tables) {
        if ($t -notmatch '^[a-z_][a-z0-9_]*$') { continue }
        $c = (& psql -X -A -t -c "select count(*) from public.$t" 2>$null)
        if ($LASTEXITCODE -eq 0) { $counts[$t] = [long]"$c".Trim() }
    }

    & pg_dump --format=custom --compress=6 --no-owner --no-privileges --file="$plain"
    if ($LASTEXITCODE -ne 0) { throw "pg_dump failed (exit $LASTEXITCODE)" }
    $list = & pg_restore --list "$plain"
    if ($LASTEXITCODE -ne 0 -or -not $list) { throw 'pg_restore cannot read the dump.' }
    $tablesInDump = @($list | Where-Object { $_ -match ' TABLE DATA public ' }).Count
    $plainSha = Get-FileSha256 $plain
    $plainSize = (Get-Item $plain).Length

    Protect-ZadFile $plain $enc $pass
    Remove-Item $plain -Force

    # Prove the file on disk opens: decrypt again and compare to the dump we made.
    Unprotect-ZadFile $enc $check $pass
    if ((Get-FileSha256 $check) -ne $plainSha) { throw 'Verification failed: decrypted copy differs from the dump.' }
    & pg_restore --list "$check" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Verification failed: decrypted copy is not a readable dump.' }
    Remove-Item $check -Force

    $encSha = Get-FileSha256 $enc
    "$encSha  $name.zbk" | Set-Content -Encoding ASCII -Path "$enc.sha256"
    [ordered]@{
        name = $name; created_at = (Get-Date).ToString('o'); host = $target.Host; database = $target.Database
        server_version = "$server".Trim(); pg_dump = $dumpVersion
        dump_sha256 = $plainSha; dump_bytes = $plainSize
        file = "$name.zbk"; file_sha256 = $encSha; file_bytes = (Get-Item $enc).Length
        tables_in_dump = $tablesInDump; row_counts = $counts; verified = $true
    } | ConvertTo-Json -Depth 4 | Set-Content -Encoding UTF8 -Path (Join-Path $dir "$name.json")
    Log "OK $name size=$((Get-Item $enc).Length) tables=$tablesInDump sha256=$encSha"
    $exit = 0

    # Retention: only verified backups count; the newest verified one and min_keep backups always stay.
    $verified = Get-ChildItem $dir -Filter 'zadsync-db-*.json' | Sort-Object Name -Descending | Where-Object {
        try { (Get-Content -Raw $_.FullName | ConvertFrom-Json).verified -eq $true } catch { $false }
    }
    $keep = @($verified | Select-Object -First ([Math]::Max(1, [int]$cfg.min_keep)) | ForEach-Object { $_.BaseName })
    $cutoff = (Get-Date).AddDays(-[int]$cfg.retention_days)
    foreach ($m in $verified) {
        if ($keep -contains $m.BaseName -or $m.LastWriteTime -ge $cutoff) { continue }
        foreach ($f in @("$($m.BaseName).zbk", "$($m.BaseName).zbk.sha256", "$($m.BaseName).json")) {
            Remove-Item (Join-Path $dir $f) -Force -ErrorAction SilentlyContinue
        }
        Log "RETENTION removed $($m.BaseName)"
    }
} catch {
    Log "FAIL $name $($_.Exception.Message)"
    Remove-Item $enc, "$enc.sha256" -Force -ErrorAction SilentlyContinue
} finally {
    Remove-Item $plain, $check -Force -ErrorAction SilentlyContinue
    Clear-PgEnvironment
}
exit $exit
