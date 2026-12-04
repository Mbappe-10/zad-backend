# ZAD SYNC PARTNERS — RELEASE STATUS (ZAD-PARTNER-FINANCE-003-FINAL)

Updated: 2026-12-04 (closure). Nothing is merged or deployed. Production stays untouched until section 4 is done.

## 1. Phases

| Phase | State | PR |
|---|---|---|
| P0 record protection + backup/restore scripts | Built, CI green. PowerShell **not run yet** | backend #60 |
| P1 returns + settlement workflow | Built, CI green | backend #61, app #76 |
| P1.5 online store (frozen 6%, publishing, one stock, holds, per-family invoices, wallet) | Built, CI green | backend #62 |
| P1.5 decisions (ZAD reversal on returns, partner coupons, 15-min hold, flag) | Built, CI green | backend #63 |
| P2 tax calculator (actual / manual / per family / PDF / XLSX) | Built, CI green | backend #63, app #77 |
| P3 reconciliation, day / month / **cashier-shift (by shift id)** close, lock, adjustments, statement import | Built, CI green | backend #63, app #77 |
| P4 archive on request (ZIP with XLSX, contracts, invoices, credit notes, settlements + proofs) | Built, CI green | backend #63, app #77 |
| P5 owner settings section `partners` | Built; typecheck + build OK; no new lint findings | dashboard #33 |
| Accountant / financial-reviewer members (backend-enforced) | Built, CI green | backend #63, app #77 |
| P6 tests | backend sqlite 225 passed / 2 skipped / 0 failed; pgsql 131 passed / 0 failed. Flutter + dashboard: see PR checks | — |

Still not done: image cleanup (disabled on purpose until storage + backup are verified); user journey on staging (needs staging);
production dry-run report of old orders (read-only command ready); PowerShell backup/restore drill (owner).

## 2. Feature flag `partners.financeV2Enabled`

Off in production by default (env `ZAD_PARTNER_FINANCE_V2`; the control-center value wins once saved).
Off blocks only new commercial features: publishing family products online, partner coupons on orders, returns / credit notes,
tax calculator, closings, archive. It does **not** block what partners already had: cashier sales of family goods, settlements
with families (create, family approval, payout, receipt), finance reports. Orders already placed keep their reservations,
coupon holds and invoices whatever the flag (tested: `test_finance_v2_flag_off_blocks_the_new_features`).

## 3. Rollback points (production heads today)

- backend `main` c3fa0a3d8c83a1cee361b0ebddab29e4d48979bb
- app `master` 3f0158070316ad0cf252ae67b9533cdcc6abcafa
- dashboard `main` 177295bef7ac60df9d43e99c792369ebbec8efb6

## 4. Before production (owner)

1. Render: Settings → Build & Deploy → Auto-Deploy, for backend, dashboard, PWA. Record On/Off.
2. Backup with `ops/backup`, then restore into a separate empty database. Keep the output.
3. Staging: deploy the PR branches to a staging service on a Neon branch, `migrate`, turn the flag on there, walk the journey.
4. Merge in order: backend #60 → #61 → #62 → #63, dashboard #33, app #76 → #77. Then deploy backend → dashboard → PWA.

All of it is in `ops/release/zad-release.ps1` (stages: check, backup, restore, test, pretend, merge, deploy, verify, rollback).
That script has **not been run**.

## 5. Merge notes

- App PRs: the CI bot commits `build/web` on every branch, so stacked PRs conflict only on generated files. Resolved on
  #77 by merging #76's branch and keeping #77's build (CI rebuilds it). If it recurs after #76 merges: merge `master` into
  `partner-final-ui`, keep ours for `build/web`, push (no force).
- Backend #63 is clean on top of #62.

## 6. Protected files

No Moyasar, Apple Pay, payment controller or payment key file changed in any branch:
`git diff --name-only origin/main...HEAD | grep -iE "moyasar|apple|payment|checkout"` → no match (all three repos).
