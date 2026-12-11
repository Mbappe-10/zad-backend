# HANDOFF.md — ZAD Sync (read this first)

Written 2026-12-05 for the next coding agent (OpenWork / OpenCode). Rules: `AGENTS.md`. Details: the other `*.md` files here.

## 1. What ZAD Sync is
A Saudi marketplace + operations platform for home businesses (الأسر المنتجة):
- Customers order from family stores; drivers deliver (first driver to accept the offer gets the task); scheduling, OTP, push notifications, Moyasar / Apple Pay payments.
- Families get a storefront, subscriptions/plans, a full cashier (POS) with staff, inventory, expiry, menu screens, self-order, loyalty, VAT/ZATCA invoices.
- **Partners** (الشركاء): independent businesses that run their own branded store and sell their own families' products by agency (وكالة بالعمولة), with e-signed agency contracts, supply/stock, agency invoices, an online store (ZAD takes 6% of online sales only), returns, settlements, family withdrawals (partial/full, cash/bank, temporary IBAN certificate, signed acknowledgements), finance closings, archive, tax calculator, staff.
- Owner: one person (the user) approves every release. Talk to them in Arabic (Saudi dialect), short and clear; they cannot type long shell commands easily (Render shell has no paste) — prefer code fixes over manual commands.

## 2. Tech
- Backend Laravel + PostgreSQL (Neon) on Render; Flutter app (Android + PWA) on Render static; React/Vite admin on Render (Lovable-linked). See `ARCHITECTURE.md`.

## 3. Final approved decisions
See `DECISIONS.md` and `BUSINESS-RULES.md`. Most important: no payment changes, direct families untouched, 6% online only, no VAT without registration, one-QR invoice layout, never delete/retro-edit financial documents, no merge/deploy without owner approval, no destructive migrations.

## 4. State of each repo (2026-12-05)
- backend `main` efbf797, app `master` bbd0a5f, dashboard `main` edf0c46. All CI green.
- Today's merged PRs: backend #67–#71, app #81–#83. Yesterday: backend #60–#66, app #76–#80, dashboard #33.
- Old open PRs (leave alone unless asked): backend #41, #16; app #50.
- No uncommitted local work in the agent workspace.
Full table: `PROJECT-STATUS.md`.

## 5. Last task
Partner staff (supply / online / menu jobs on the cashier staff system), family goods pictures at the cashier, family-goods sales in the staff report — backend #71, app #83. Production not yet verified for these two.

## 6. Next step
1. Verify #71/#83 on production; owner retests support page, staff, themes.
2. Owner runs the backup + restore drill (`ops/backup`).
3. Physical tests (printer, QR scan, real withdrawal).
4. Wait for the owner's next request; propose, don't expand scope.

## 7. Current risks
- Backups / restore never verified by the agent.
- `partners.financeV2Enabled` state after today's deploys not re-checked.
- Only production exists (no staging); every merge is a live deploy.
- PostgreSQL-only behaviour (JSON text comparisons) can pass SQLite tests: keep the pgsql test list complete.
- Render auto-migrations depend on `ZAD_RUN_MIGRATIONS`; the boot diagnostic hides December migrations by design.

## 8. Required tests before any merge
Backend CI (SQLite + PostgreSQL), app CI (tests + web build), dashboard `npm run check`, plus screenshots/PDF previews for UI or document changes. See `TESTING.md`.

## 9. Permanent constraints
Listed in `AGENTS.md` (working rules) and `BUSINESS-RULES.md`.

## 10. Reference files
- backend root: `AGENTS.md`, `CLAUDE.md`, `ARCHITECTURE.md`, `BUSINESS-RULES.md`, `PROJECT-STATUS.md`, `DECISIONS.md`, `DEPLOYMENT.md`, `TESTING.md`, `HANDOFF.md`, `TOOLS.md`, `RELEASE-STATUS.md`, `APP_API_README.md`
- `ops/backup/README.md`, `ops/release/zad-release.ps1`
- app and dashboard: `AGENTS.md` + `CLAUDE.md` pointing here.
