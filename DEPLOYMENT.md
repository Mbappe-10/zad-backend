# DEPLOYMENT.md

## Environments
- Production only (no confirmed staging). Hosting: Render. Database: Neon PostgreSQL.
- Backend: `https://zad-backend-w2a2.onrender.com` — Docker (`Dockerfile`). On boot: `optimize:clear`, `migrate --force` when `ZAD_RUN_MIGRATIONS=true`, config/route/event cache, `zad:db-diagnose` (prints `ZAD-DIAG` lines; it lists only `2026_11_2*` migrations by design), scheduler, `artisan serve`.
- PWA: `https://zad-sync-sa.onrender.com` — static site from `build/web` committed by the app CI.
- Dashboard: `https://zad-admin-dashboard.onrender.com`.

## Release flow
1. Branch → PR → CI green → report to owner with evidence (screenshots / PDFs from CI).
2. Owner approves in the conversation.
3. Merge (merge commit, no squash/force). Render auto-deploys.
4. Verify on production:
   - backend: a new authenticated route answers 401 (not 404); public pages answer 200/404 as expected.
   - PWA: `main.dart.js` contains the new Arabic strings (they are stored as `\uXXXX` escapes; search escaped words, not phrases with spaces).
5. Owner checks migrations if any: Render → zad-backend → Shell → `php artisan migrate:status | grep -i pending` (empty = good).

## Rollback
- Revert the merge commit on GitHub (new PR, merge) → Render redeploys the previous code.
- Migrations add nullable/default columns only, so old code keeps working with them; `migrate:rollback --step=1` only with owner approval and only for the migration just added.
- Never `migrate:fresh/reset` on production.

## Backup / restore (owner, PowerShell)
- `ops/backup/zad-backup-setup.ps1`, `zad-backup.ps1`, `zad-restore.ps1`, module `ZadBackup.psm1`; read `ops/backup/README.md`.
- Restore into a **separate empty** database to test; never over production.
- `ops/release/zad-release.ps1`: release helper.

## Secrets
- Live in Render environment variables (DB URL, Moyasar keys, FCM, ZATCA, `ZAD_SUPPORT_WHATSAPP`, `ZAD_PARTNER_FINANCE_V2`, `ZAD_RUN_MIGRATIONS`). Never copy them into the repo, docs or chat.
