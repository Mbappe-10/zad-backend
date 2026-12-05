# TOOLS.md — commands and agent setup (moving from Claude Code to OpenCode/OpenWork)

## Git / GitHub CLI
```powershell
gh repo clone Mbappe-10/zad-backend; gh repo clone Mbappe-10/zad_app; gh repo clone Mbappe-10/zad-admin-dashboard
git switch -c <task-branch>          # one branch per task
gh pr create --fill --base main      # app: --base master
gh pr checks <n> --watch
gh run view <run-id> --log           # PV lines = PDF/screenshot previews (base64)
gh pr merge <n> --merge              # ONLY after owner approval
```
Worktrees (parallel tasks without touching local changes): `git worktree add ../zad-backend-<task> -b <task-branch>`; remove with `git worktree remove` after merge. Never run two agents on the same branch.

## Backend (Laravel / Composer)
```powershell
composer install
php artisan test                                  # all
php artisan test tests/Feature/Api/PartnerAgencyInvoiceTest.php
php artisan migrate:status | Select-String -Pattern pending   # on Render shell: | grep -i pending
php -l <file>
```
Production shell: Render → zad-backend → Shell (typing only, no paste).

## Flutter
```powershell
flutter pub get
flutter analyze
flutter test
flutter test test/screenshots/partner_screens_test.dart --update-goldens
flutter build web --release
```

## Dashboard (React / Vite)
```powershell
npm ci
npm run dev
npm run check      # typecheck + lint + build
```

## Backup / restore (PowerShell)
See `ops/backup/README.md`: `zad-backup-setup.ps1` once, `zad-backup.ps1` to back up, `zad-restore.ps1` into an empty database to test.

## Claude Code items and how to carry them
| Claude Code | OpenCode/OpenWork |
|---|---|
| `CLAUDE.md` | `AGENTS.md` (OpenCode reads it natively); `CLAUDE.md` now just points to it |
| Claude Project «تصميم زاد» docs | Not in the repos; export them from claude.ai if needed |
| Skills used (pdf, docx, xlsx, video, artifacts) | Generic; not required for this codebase |
| MCP used: GitHub via `gh`, built-in browser (production checks), Render shell via owner | Configure a GitHub MCP or keep `gh`; a browser MCP for production checks. **Never** store tokens in the repo; use the tool's secret store |
| CI preview trick (PV base64 lines) | Works the same with `gh run view --log` |
