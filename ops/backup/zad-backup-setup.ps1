#Requires -Version 5.1
<#
.SYNOPSIS
  One-time setup of the ZAD Sync database backup on the owner's Windows PC.

.DESCRIPTION
  - Asks for the production connection string (Neon) and an encryption passphrase.
  - Stores both encrypted with Windows DPAPI for the current Windows user only
    (%LOCALAPPDATA%\ZadBackup\secrets). Nothing is written to GitHub or into the scripts.
  - Writes config.json (backup folder, retention).
  - Optionally registers a daily Windows Task Scheduler job.

  IMPORTANT: write the encryption passphrase down somewhere safe (password manager).
  Without it, no backup can ever be restored, and DPAPI copies die with this Windows account.

.EXAMPLE
  powershell -ExecutionPolicy Bypass -File .\zad-backup-setup.ps1
#>
[CmdletBinding()]
param(
    [string]$BackupDir = (Join-Path $env:USERPROFILE 'ZadBackups'),
    [int]$RetentionDays = 30,
    [int]$MinKeep = 7,
    [string]$DailyAt = '03:00',
    [switch]$NoSchedule
)

$ErrorActionPreference = 'Stop'
$Home_ = Join-Path $env:LOCALAPPDATA 'ZadBackup'
$Secrets = Join-Path $Home_ 'secrets'
New-Item -ItemType Directory -Force -Path $Secrets, $BackupDir | Out-Null

function Read-Twice([string]$prompt) {
    while ($true) {
        $a = Read-Host -AsSecureString $prompt
        $b = Read-Host -AsSecureString "$prompt (again)"
        $pa = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($a))
        $pb = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($b))
        if ($pa -ne $pb) { Write-Host 'They do not match. Try again.' -ForegroundColor Yellow; continue }
        if ($pa.Length -lt 16) { Write-Host 'Use at least 16 characters.' -ForegroundColor Yellow; continue }
        return $a
    }
}

Write-Host 'Paste the production connection string (postgresql://user:password@host/db?sslmode=require).'
Write-Host 'It is not shown on screen and is stored encrypted for this Windows user only.'
$conn = Read-Host -AsSecureString 'Connection string'
$conn | Export-Clixml -Path (Join-Path $Secrets 'connection.xml')

$pass = Read-Twice 'Backup encryption passphrase (16+ characters)'
$pass | Export-Clixml -Path (Join-Path $Secrets 'passphrase.xml')

@{
    backup_dir     = $BackupDir
    retention_days = $RetentionDays
    min_keep       = $MinKeep
    # Partner tables counted into each backup manifest, so a restore can be checked row by row.
    check_tables   = @('partner_accounts', 'partner_families', 'partner_sales', 'partner_sale_items',
                       'partner_settlements', 'partner_settlement_acks', 'partner_agency_signatures',
                       'orders', 'sale_receipts')
} | ConvertTo-Json | Set-Content -Encoding UTF8 -Path (Join-Path $Home_ 'config.json')

if (-not $NoSchedule) {
    $script = Join-Path $PSScriptRoot 'zad-backup.ps1'
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$script`""
    $trigger = New-ScheduledTaskTrigger -Daily -At $DailyAt
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -RunOnlyIfNetworkAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 2)
    # Runs as the current user (DPAPI secrets belong to this user) only while logged on; no password stored.
    Register-ScheduledTask -TaskName 'ZadSync Database Backup' -Action $action -Trigger $trigger -Settings $settings -Force | Out-Null
    Write-Host "Scheduled daily at $DailyAt (Task Scheduler: 'ZadSync Database Backup')."
}

Write-Host ''
Write-Host 'Done. Next: run zad-backup.ps1 once now and check the log.' -ForegroundColor Green
Write-Host 'Keep the passphrase in a password manager: it is the only way to open the backups.' -ForegroundColor Yellow
