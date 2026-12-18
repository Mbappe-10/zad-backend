# TESTING.md

## Backend (Laravel)
- CI: `.github/workflows/family-subscriptions-tests.yml` — job 1 SQLite (full suite), job 2 PostgreSQL (an explicit list of test files in the `php artisan test …` line).
- **Add every new partner/finance test file to the PostgreSQL list.** A JSON-on-PostgreSQL bug (support tickets) slipped through because its test only ran on SQLite.
- Local: `composer install`, `cp .env.example .env`, `php artisan key:generate`, `php artisan test` (PHP 8.4; SQLite in-memory by default).
- Partner fixtures: `tests/Concerns/PartnerOnlineFixture.php` (`par()` partner owner, `fam()` family portal, `product()`, `order()`, `secondFamily()`, `registerPartnerViaGoogle()`).
- PDF previews: tests write to `base_path('ci-previews')`; the workflow prints them as `PV <name> <base64 chunk>`. Decode from `gh run view <id> --log` (artifact download is blocked in some environments).
- ZATCA sandbox: `zatca-sandbox.yml`.

## Flutter app
- `flutter test`; CI `build-web.yml` runs tests + builds web and commits `build/web`.
- Screenshots: `test/screenshots/partner_screens_test.dart` with `--update-goldens`, printed as `PV` lines like the backend.
- Arabic text in custom `TextStyle`s must keep `fontFamily: 'ZADArabic'` or it renders as boxes.

## Dashboard
- `npm ci`, `npm run check` (typecheck + lint + build), `npm run format`.

## Manual tests still required (owner)
- 80 mm thermal print of invoices A (unregistered), B (registered), C (partner own), D (basket).
- Scan each QR with a phone (ZATCA QR for B, verification link for others).
- Cash and bank withdrawal end-to-end with acknowledgement + IBAN certificate erase.
- Partner staff: supply keeper / online manager / menu manager each sees only its page.
- Support tickets list + create from the partner dashboard.
- Backup → restore into an empty database.
