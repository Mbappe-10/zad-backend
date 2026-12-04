# ZAD SYNC PARTNERS — RELEASE STATUS (ZAD-PARTNER-FINANCE-003-FINAL)

Updated: 2026-12-04. Nothing below is merged or deployed. Merge and deploy wait for the owner's safety checks (section 4).

## 1. Phases

| Phase | State | Where |
|---|---|---|
| P0 protection of financial records + backup scripts | Built, CI green. PowerShell scripts **not run yet** | backend PR #60 |
| P1 returns, settlements workflow (backend) | Built, CI green | backend PR #61 |
| P1 UI (Flutter) | Built, CI green | app PR #76 |
| P1.5 online store: frozen 6% commission, publishing, one stock, holds, per-family invoices, wallet | Built, CI green | backend PR #62 |
| P1.5 decisions: ZAD reversal on online returns, partner coupons on orders, 15-min configurable hold, feature flag | Built, CI green | backend `partner-final-release` |
| P1.5 UI: online products, wallet | Built, widget tests | app `partner-final-ui` |
| P2 tax calculator (actual / manual / thresholds / per family / PDF + CSV) | Built, tested | backend + app final branches |
| P3 reconciliation, day/month/shift close, lock, adjustments, statement import | Built, tested | backend + app final branches |
| P4 archive on request (ZIP: contracts, invoices, credit notes, sales CSV, settlements + proofs, reports) | Built, tested. Image cleanup **disabled** (no permanent storage verified) | backend + app final branches |
| P5 owner settings (section `partners`) | Built (typecheck + build OK) | dashboard PR #33 |
| P6 full tests | Backend sqlite 222 passed / 2 skipped, pgsql 128 passed. Flutter: see app CI | — |

Not built: accountant / financial-reviewer roles for partner staff; cashier-shift link (closing by shift uses a time window + cashier name);
real XLSX (reports are UTF-8 CSV that Excel opens); moving data-URL images to storage.

## 2. Feature flag

`partners.financeV2Enabled` (owner control center → «حسابات الشركاء»). Default: **off in production**, on in local/testing/staging
(env `ZAD_PARTNER_FINANCE_V2`). Once the control-center section is saved its stored value wins, so in staging turn it on there.
Off blocks: publishing online, returns, new settlement steps, partner coupons on orders, tax calculator, closings, archive.
The frozen per-order commission terms (correctness fix) are always on.

## 3. Rollback points (current production heads)

- backend `main` c3fa0a3d8c83a1cee361b0ebddab29e4d48979bb
- app `master` 3f0158070316ad0cf252ae67b9533cdcc6abcafa
- dashboard `main` 177295bef7ac60df9d43e99c792369ebbec8efb6

## 4. Safety checks before merge (owner)

1. Render: each service → Settings → Build & Deploy → Auto-Deploy. Note On/Off.
2. Neon: plan's restore window, and run `ops/backup/zad-backup-setup.ps1` then `zad-backup.ps1`, then `zad-restore.ps1` into an
   **empty separate** database (never production). Keep the output.
3. Staging: deploy the branches to a staging service + Neon branch, run migrations, test with the flag on.
4. Only then merge, in order: backend #60 → #61 → #62 → final; dashboard #33; app #76 → final.

## 5. Commands (PowerShell, owner's machine)

```powershell
# Backup + restore drill (secrets stay in DPAPI, never in GitHub)
cd zad-backend\ops\backup
.\zad-backup-setup.ps1
.\zad-backup.ps1
.\zad-restore.ps1 -Backup <path-of-the-backup-file>   # restores into the separate empty database set in setup

# Read-only report of old partner-store orders (no writes)
php artisan partners:online-commission-dry-run --json > dry-run.json

# Migrations on staging / production (after merge, after backup)
php artisan migrate --pretend   # review SQL first
php artisan migrate --force
```

Rollback (no history rewrite, no deletion of financial records):

```powershell
git revert -m 1 <merge-commit>   # per merged PR, newest first, then push to main
# Database: the new migrations refuse to roll back while they hold financial rows. Prefer turning
# partners.financeV2Enabled off; restore from the verified backup only into a separate database.
```

## 6. Protected files

No file under Moyasar, Apple Pay, payment controllers or payment keys changed in any branch
(`git diff --name-only origin/main...HEAD | grep -iE "moyasar|apple|payment|checkout"` → no match in all three repos).
Partner coupons hook into `OrderCouponController` (coupon endpoint) and the order observer, not into payment code.
