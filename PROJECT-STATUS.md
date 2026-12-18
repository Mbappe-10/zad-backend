# PROJECT-STATUS.md — live state (checked 2026-12-05 ~15:30 Riyadh)

Evidence sources: GitHub API (branches, PRs, CI runs), production HTTP checks done during the session, owner's own Render shell output.
“Live” below means it was merged to the default branch **and** checked on production (route answers 401 instead of 404, or the served `main.dart.js` contains the new screen). Items not checked are marked.

## Heads of default branches (production)

| Repo | Branch | Head | Note |
|---|---|---|---|
| zad-backend | main | `efbf797` (Merge #71) | CI green |
| zad_app | master | `bbd0a5f` (web build of `a7558b3`, Merge #83) | CI green |
| zad-admin-dashboard | main | `edf0c46` (Merge #33) | last change 2026-12-04 |

## Open PRs (old, not part of the current work — do not merge without the owner)
- backend #41 `ads-show-all`, #16 `verify-cashier-catalog`
- app #50 `self-order-alert-clean`
- dashboard: none

Branch counts: backend 87, app 100, dashboard 37 (most are merged feature branches; none deleted).

## Partner system — merged today and earlier

| Feature | PRs | Production evidence |
|---|---|---|
| Partner finance phases P0–P6 (returns, online store, tax calculator, closings, archive, members) | backend #60–#64, app #76–#78, dashboard #33 | merged 2026-12-04; routes answered 401 |
| Agency invoice 80 mm (one QR), invoice settings, family tax status, cases A–D, withdrawals + receipts | backend #65 #66, app #79 #80 | routes `partner/finance/invoice-settings`, `families/{id}/tax-status` → 401; PWA contains the new screens |
| Old migration made idempotent | backend #67 | owner ran `migrate:status`: nothing pending |
| Support WhatsApp for partner + ticket test | backend #68, app #81 | merged |
| Partner dashboard themes (8) | backend #69 (adds `partner_accounts.dashboard_theme`), app #82 | route `partner/dashboard-theme` → 401; PWA contains the theme names |
| Support tickets 500 on PostgreSQL fixed | backend #70 | merged; owner to retest the page |
| Partner staff jobs (supply / online / menu), family goods pictures at the cashier, family-goods sales per employee, «الموظفين» group | backend #71, app #83 | merged, CI green; **production not verified** (browser check timed out) |

## Feature flag
- `partners.financeV2Enabled`: was **off** in production at last check (2026-12-04). Not re-checked after today's deploys. Off blocks new commercial features (online publishing, partner coupons, returns, tax calculator, closings, archive) — see `RELEASE-STATUS.md` §2.

## Not verified / open
- Render dashboard state (auto-deploy on/off per service, last deploy status): not visible to the agent (not signed in).
- Neon backups / restore drill: **not verified**. `ops/backup` scripts exist; the owner has not reported running a restore test.
- Physical tests not done: 80 mm thermal printer, QR scan with a phone, real cash/bank withdrawal with acknowledgement.
- Staging environment: none confirmed.
- Image cleanup job intentionally disabled until storage + backup are verified.

## Last task done
Partner staff + cashier pictures (backend #71, app #83), 2026-12-05 ~15:10.

## Next step (agreed with the owner)
1. Owner retests: support page, staff management, themes, cashier family goods with pictures.
2. Verify production for #71/#83 (served JS + route statuses).
3. Owner backup + restore drill (`ops/backup/README.md`).
4. Then any new request from the owner.
