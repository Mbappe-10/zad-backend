# ZAD Sync — database backup on the owner's PC

Production database: PostgreSQL on **Neon** (`config/database.php`, CI comment). Neon's own restore window is short
(6 hours on Free, up to 7 days on Launch, up to 30 days on Scale), so these scripts keep encrypted daily copies on
the owner's Windows PC. No new paid service.

## Files

| File | What it does |
| --- | --- |
| `zad-backup-setup.ps1` | One time: asks for the Neon connection string and an encryption passphrase, stores both with Windows DPAPI (this Windows user only), writes `config.json`, registers the daily task. |
| `zad-backup.ps1` | Daily: `pg_dump -Fc` → checks it opens → encrypts (AES-256 + HMAC-SHA256) → decrypts again and compares SHA-256 → manifest + `.sha256` + log → retention. Read-only on production. |
| `zad-restore.ps1` | Restores a backup into an **empty test database**. Refuses production and non-empty targets, checks SHA-256 and HMAC, compares row counts with the manifest. |
| `ZadBackup.psm1` | Shared encryption and connection helpers. |

Nothing secret is stored in the repository or in the scripts. Secrets live in `%LOCALAPPDATA%\ZadBackup\secrets`.

## First run

1. Install the PostgreSQL client tools with the **same major version as Neon or newer**
   (EDB installer, "Command Line Tools" only), and add its `bin` folder to `PATH`.
2. `powershell -ExecutionPolicy Bypass -File .\zad-backup-setup.ps1`
3. Save the passphrase in a password manager. Without it no backup can be opened.
4. `powershell -ExecutionPolicy Bypass -File .\zad-backup.ps1` and check `backup.log` ends with `OK`.
5. Restore drill (do this once now, then monthly):
   - Create an empty local database, for example `createdb -U postgres zad_restore_test`.
   - `powershell -ExecutionPolicy Bypass -File .\zad-restore.ps1 -Backup <path to .zbk>`
   - Every table line must say `OK`, and the last line `RESTORE OK`.

The daily task runs while you are logged in (no Windows password stored). A day the PC is off is skipped and runs
at the next start (`StartWhenAvailable`).

## What is covered

- The whole database: every table, including all partner records (invoices, contracts, logos, stamps and signatures
  are stored inside the database today).
- **Not covered:** files on the R2/public disk (cashier packaging photos, order journey media). Those are temporary
  by design (30-day purge). If permanent documents move to object storage later (P4), this plan must add them.

## Rules

- Never run `zad-restore.ps1` against production; it refuses, but do not try.
- A daily backup protects the day's transactions only if it runs daily; a monthly copy alone is not enough.
- Keep at least one copy off the PC (external disk or your own cloud drive) for fire/theft.
