# AGENTS.md — ZAD Sync (primary instructions for every coding agent)

This file is the single source of rules for any coding agent (OpenCode/OpenWork, Claude Code, Codex, …) working on ZAD Sync.
`CLAUDE.md` only points here. Read in this order on your first session:

1. `HANDOFF.md` — what the platform is, where things stand, what is next.
2. `BUSINESS-RULES.md` — commercial and legal rules that code must never break.
3. `ARCHITECTURE.md` — repos, services, routes, tables.
4. `DEPLOYMENT.md`, `TESTING.md` — how to ship and verify.
5. `DECISIONS.md`, `PROJECT-STATUS.md` — decisions taken and the live state.

## Repositories

| Repo | Stack | Default branch | Deploys to |
|---|---|---|---|
| `Mbappe-10/zad-backend` | Laravel (PHP 8.4 in CI), PostgreSQL (Neon) | `main` | Render web service `zad-backend-w2a2.onrender.com` (auto-deploy on merge, runs migrations on boot) |
| `Mbappe-10/zad_app` | Flutter (Android + Web PWA) | `master` | Render static site `zad-sync-sa.onrender.com` (CI commits `build/web` on every push) |
| `Mbappe-10/zad-admin-dashboard` | React + Vite + TanStack Router (connected to Lovable) | `main` | Render `zad-admin-dashboard.onrender.com` |

## Working rules (mandatory)

- Language with the owner: Arabic (Saudi dialect). Code, commits and comments: English.
- Never merge or deploy to production without the owner's explicit approval in the conversation. A merge to `main`/`master` **is** a production deploy (Render auto-deploys).
- Never claim a feature is live because it is on GitHub or the build passed. Verify on production (HTTP status of the new route, or the served `main.dart.js` contents).
- Work on a new branch per task; open a PR; wait for CI green; report; merge only when approved.
- No force push, no `git reset --hard`, no history rewrite (the dashboard is synced with Lovable).
- Never delete or overwrite someone's local changes; check `git status` first.
- Never print or commit secrets (`.env`, API keys, DB URLs, Moyasar keys). Never type passwords for the owner.
- Do not touch Moyasar / Apple Pay files or payment keys without owner approval (see `BUSINESS-RULES.md` §Payments).
- Do not change the direct-families system (الأسر المباشرة) when working on partners.
- Do not delete or retro-edit invoices, contracts, acknowledgements or financial records.
- No destructive migrations (`drop`, `truncate`, `migrate:fresh/reset/rollback` on production). Migrations add columns/tables with defaults and guard with `Schema::hasColumn/hasTable`.
- Do not enable unapproved tax treatment (partner commission VAT stays “not charged, pending tax review”).
- Do not create duplicate systems: extend what exists (e.g. partner staff = cashier staff system).
- Do not expand scope beyond the owner's request; propose extras and wait.
- Every change ships with tests; PostgreSQL-specific behaviour must be covered by a test listed in the pgsql job (see `TESTING.md`).
- Provide a rollback plan with every release.

## Where the knowledge lives

- This repo root: the `*.md` files listed above (they describe all three repos).
- `RELEASE-STATUS.md`: the partner finance release checklist of 2026-12-04.
- `ops/backup/README.md`: backup and restore (PowerShell).
- The owner's Claude Project «تصميم زاد» holds design notes (self-order screens, loyalty card, ZATCA phase 2, SoftPOS, partner plans). Ask the owner for exports if needed.
