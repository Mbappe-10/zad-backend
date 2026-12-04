# Shared helpers for the ZAD Sync backup scripts (Windows PowerShell 5.1+ / .NET Framework 4.7.2+).
# File format (.zbk): "ZADBK1" | salt(16) | iv(16) | AES-256-CBC ciphertext | HMAC-SHA256(32) over everything before it.
# Key: PBKDF2-SHA256, 200,000 iterations, 64 bytes -> 32 for AES, 32 for HMAC (encrypt-then-MAC).

Set-StrictMode -Version Latest
$Magic = [Text.Encoding]::ASCII.GetBytes('ZADBK1')
$Iterations = 200000

function Get-ZadHome { Join-Path $env:LOCALAPPDATA 'ZadBackup' }

function Get-ZadConfig {
    $path = Join-Path (Get-ZadHome) 'config.json'
    if (-not (Test-Path $path)) { throw 'Run zad-backup-setup.ps1 first (config.json missing).' }
    Get-Content -Raw $path | ConvertFrom-Json
}

function ConvertTo-Plain([Security.SecureString]$s) {
    $b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($b) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
}

function Get-ZadSecret([string]$name) {
    $path = Join-Path (Join-Path (Get-ZadHome) 'secrets') "$name.xml"
    if (-not (Test-Path $path)) { throw "Secret '$name' missing. Run zad-backup-setup.ps1." }
    Import-Clixml $path   # SecureString, DPAPI-protected for this Windows user
}

# Puts a postgresql:// URI into PG* environment variables for this process only, so the password never
# appears on a command line or in the log. Returns the host and database name (safe to log).
function Set-PgEnvironment([Security.SecureString]$connection) {
    $uri = [Uri](ConvertTo-Plain $connection)
    if ($uri.Scheme -notin @('postgres', 'postgresql')) { throw 'Connection string must start with postgresql://' }
    $user, $pw = $uri.UserInfo.Split(':', 2)
    $env:PGHOST = $uri.Host
    $env:PGPORT = if ($uri.Port -gt 0) { "$($uri.Port)" } else { '5432' }
    $env:PGDATABASE = $uri.AbsolutePath.TrimStart('/')
    $env:PGUSER = [Uri]::UnescapeDataString($user)
    $env:PGPASSWORD = [Uri]::UnescapeDataString($pw)
    $env:PGSSLMODE = 'require'
    $env:PGCONNECT_TIMEOUT = '20'
    if ($uri.Query -match 'options=([^&]+)') { $env:PGOPTIONS = [Uri]::UnescapeDataString($Matches[1]) }
    [pscustomobject]@{ Host = $uri.Host; Database = $env:PGDATABASE }
}

function Clear-PgEnvironment {
    foreach ($v in 'PGHOST', 'PGPORT', 'PGDATABASE', 'PGUSER', 'PGPASSWORD', 'PGSSLMODE', 'PGOPTIONS', 'PGCONNECT_TIMEOUT') {
        Remove-Item "Env:$v" -ErrorAction SilentlyContinue
    }
}

function Get-FileSha256([string]$path) { (Get-FileHash -Algorithm SHA256 -Path $path).Hash.ToLowerInvariant() }

function New-Keys([Security.SecureString]$passphrase, [byte[]]$salt) {
    $kdf = New-Object Security.Cryptography.Rfc2898DeriveBytes((ConvertTo-Plain $passphrase), $salt, $Iterations, [Security.Cryptography.HashAlgorithmName]::SHA256)
    try { , $kdf.GetBytes(64) } finally { $kdf.Dispose() }
}

function Protect-ZadFile([string]$in, [string]$out, [Security.SecureString]$passphrase) {
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    $salt = New-Object byte[] 16; $iv = New-Object byte[] 16
    $rng.GetBytes($salt); $rng.GetBytes($iv); $rng.Dispose()
    $keys = New-Keys $passphrase $salt
    $aes = [Security.Cryptography.Aes]::Create()
    $aes.KeySize = 256; $aes.Mode = 'CBC'; $aes.Padding = 'PKCS7'
    $aes.Key = $keys[0..31]; $aes.IV = $iv
    $fsOut = [IO.File]::Create($out)
    try {
        $fsOut.Write($Magic, 0, $Magic.Length); $fsOut.Write($salt, 0, 16); $fsOut.Write($iv, 0, 16)
        $crypto = New-Object Security.Cryptography.CryptoStream($fsOut, $aes.CreateEncryptor(), 'Write')
        $fsIn = [IO.File]::OpenRead($in)
        try { $fsIn.CopyTo($crypto, 1MB) } finally { $fsIn.Dispose() }
        $crypto.FlushFinalBlock()
        $crypto.Dispose()   # also closes $fsOut
    } catch { $fsOut.Dispose(); throw } finally { $aes.Dispose() }
    # Encrypt-then-MAC over header + ciphertext.
    $hmac = New-Object Security.Cryptography.HMACSHA256(, [byte[]]$keys[32..63])
    $fs = [IO.File]::Open($out, 'Open', 'ReadWrite')
    try {
        $tag = $hmac.ComputeHash($fs)
        $fs.Seek(0, 'End') | Out-Null
        $fs.Write($tag, 0, $tag.Length)
    } finally { $fs.Dispose(); $hmac.Dispose() }
}

function Unprotect-ZadFile([string]$in, [string]$out, [Security.SecureString]$passphrase) {
    $fs = [IO.File]::OpenRead($in)
    try {
        $len = $fs.Length
        if ($len -lt 6 + 32 + 16 + 32) { throw 'Backup file too short or damaged.' }
        $head = New-Object byte[] 38
        [void]$fs.Read($head, 0, 38)
        if ([Text.Encoding]::ASCII.GetString($head, 0, 6) -ne 'ZADBK1') { throw 'Not a ZAD backup file.' }
        $salt = $head[6..21]; $iv = $head[22..37]
        $keys = New-Keys $passphrase ([byte[]]$salt)

        # Check the HMAC before decrypting anything.
        $fs.Seek($len - 32, 'Begin') | Out-Null
        $tag = New-Object byte[] 32; [void]$fs.Read($tag, 0, 32)
        $fs.Seek(0, 'Begin') | Out-Null
        $hmac = New-Object Security.Cryptography.HMACSHA256(, [byte[]]$keys[32..63])
        $buf = New-Object byte[] 1MB; $left = $len - 32
        while ($left -gt 0) {
            $n = $fs.Read($buf, 0, [Math]::Min($buf.Length, $left))
            [void]$hmac.TransformBlock($buf, 0, $n, $null, 0); $left -= $n
        }
        [void]$hmac.TransformFinalBlock((New-Object byte[] 0), 0, 0)
        $ok = $true
        for ($i = 0; $i -lt 32; $i++) { if ($hmac.Hash[$i] -ne $tag[$i]) { $ok = $false } }
        $hmac.Dispose()
        if (-not $ok) { throw 'Wrong passphrase, or the backup file was changed or damaged (HMAC mismatch).' }

        $aes = [Security.Cryptography.Aes]::Create()
        $aes.KeySize = 256; $aes.Mode = 'CBC'; $aes.Padding = 'PKCS7'
        $aes.Key = $keys[0..31]; $aes.IV = [byte[]]$iv
        $fs.Seek(38, 'Begin') | Out-Null
        $fsOut = [IO.File]::Create($out)
        $dec = New-Object Security.Cryptography.CryptoStream($fsOut, $aes.CreateDecryptor(), 'Write')
        try {
            $left = $len - 38 - 32
            while ($left -gt 0) {
                $n = $fs.Read($buf, 0, [Math]::Min($buf.Length, $left))
                $dec.Write($buf, 0, $n); $left -= $n
            }
            $dec.FlushFinalBlock()
        } finally { $dec.Dispose(); $aes.Dispose() }
    } finally { $fs.Dispose() }
}

function Assert-PgTools([string[]]$tools) {
    foreach ($t in $tools) {
        if (-not (Get-Command $t -ErrorAction SilentlyContinue)) {
            throw "$t not found. Install PostgreSQL client tools (same major version as Neon or newer) and add its bin folder to PATH."
        }
    }
}

Export-ModuleMember -Function *
