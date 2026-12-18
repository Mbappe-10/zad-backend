# ARCHITECTURE.md — ZAD Sync

Verified from the code on 2026-12-05 (backend `main` efbf797, app `master` bbd0a5f, dashboard `main` edf0c46).
Paths are relative to each repo. “Exists” means the code is in the default branch; it does not mean it was tested by a human in production.

## 1. Big picture

```
 Flutter app (zad_app)            React admin (zad-admin-dashboard)
 Android + Web PWA                owner / admins / governance
        │  REST /api/v1/app/*            │  REST /api/v1/admin/* (and control-center)
        └──────────────┬─────────────────┘
                       ▼
           Laravel API (zad-backend) on Render  ── PostgreSQL (Neon)
           mPDF (PDFs), FCM (push), Moyasar (payments), ZATCA (e-invoicing)
```

- One backend serves every role: customers, productive families (الأسر المنتجة), drivers (المندوبين), partners (الشركاء) and their families, cashier staff and devices, admins.
- Auth: Sanctum tokens for accounts; guest session tokens for guests; the **partner family portal** has its own session token (`partner_family_sessions`), never a Sanctum token; cashier shop devices use an `X-Cashier-Device` header + staff PIN.
- Public, unauthenticated pages (receipts, invoices, QR verification) live in `routes/web.php`.

## 2. Backend (zad-backend)

- `routes/api.php` (~820 routes), `routes/web.php` (public receipts/invoices), `routes/console.php` (commands incl. `zad:db-diagnose`).
- `app/Services/` grouped by domain; controllers in `app/Http/Controllers/Api/{App,Admin,Receipts}`.
- Migrations: `database/migrations` (127 files). Many are written defensively (`if (! Schema::hasColumn(...))`).
- PDFs: mPDF with Arabic fonts; templates in `resources/views/receipts/*.blade.php`.
- Tests: `tests/Feature/Api/*` (72 files) — see `TESTING.md`.

### Domains → main files

| Domain | Main files |
|---|---|
| Customers, families, drivers accounts / registration | `app/Services/Registration/*`, `AdminIdentityService.php`, `GoogleIdentityVerifier.php`, `SocialAccountLinker.php`, `GuestSessionAuthenticator.php` |
| Direct families (الأسر المباشرة) storefront + subscriptions | `App/FamilyStorefrontService.php`, `App/FamilyStorePurchaseService.php`, `App/FamilySubscription*Service.php`, `App/FamilyCapacityService.php` |
| Orders, delivery, scheduling | `DeliveryOperationsService.php`, `OrderSettlementService.php`, `OrderPreparationDecisionGuard.php`, `OrderJourneyRetentionService.php`, order schedules tables (`order_schedules`, `order_schedule_contacts`) |
| Driver offers (first driver to accept) | `DriverTaskOfferService.php`, `VehiclePricingService.php`, `VehicleCommissionService.php`, `HeiGitRoutingService.php` |
| Notifications | `app/Services/Notifications/*` (FCM via `FcmClient.php`, `TransactionalNotificationService.php`) |
| OTP / phone verification | `PhoneVerificationService.php`, `app/Services/PhoneVerification/*` |
| Payments (Moyasar, Apple Pay) — **protected** | `App/MoyasarModeResolver.php`, `App/MoyasarV5LivePaymentPolicy.php`, `Http/Controllers/Api/App/MoyasarPaymentController.php`, `FinancialService.php`, `public/.well-known/*` (Apple Pay domain file) |
| Coupons / sponsored creator coupons | `CouponService.php`, `Sponsored*Service.php`, `CreatorContractCouponSyncService.php` |
| Cashier / POS | `App/CashierZadService.php`, `CashierStaffService.php` (staff, PIN, permissions, shifts), `CashierInventoryService.php`, `CashierSupplyService.php`, `CashierBatchService.php`, `SaleReturnService.php`, `SaleReceiptService.php`, `ReceiptStyleService.php`, `CashierGrowthService.php` (attendance, support WhatsApp) |
| Menu screens, self-order, pager, loyalty | `App/CashierScreenService.php`, `CashierSelfOrderService.php`, `CashierPagerService.php`, `DeviceLinkService.php` |
| VAT / ZATCA | `App/StoreTaxService.php`, `App/ZatcaService.php` (phase 2 sandbox workflow `zatca-sandbox.yml`) |
| Partners (independent system) | `app/Services/Partners/*` — see §3 |
| Reports / exports | `DigitalReport*`, `CampaignInsightsService.php`, `LaunchAnalyticsService.php` |

## 3. Partner system (app/Services/Partners)

A partner (شريك) is a business that runs its own store under its brand and sells products of **its own families** (families registered under that partner, not ZAD's direct families) by agency (وكالة بالعمولة).

| Concern | Service | Tables |
|---|---|---|
| Account, plan, contract with ZAD, status | `PartnerAccountService`, `PartnerSettings` (flag `partners.financeV2Enabled`) | `partner_accounts`, `partner_invites`, `partner_branches` |
| Members: accountant / auditor | `PartnerAccess` | `partner_members` |
| Families + portal | `PartnerFamilyService`, `PartnerFamilyNotifier` | `partner_families`, `partner_family_sessions`, `partner_family_audits`, `partner_family_notifications` |
| Agency contracts (e-signed, PDF) | `PartnerAgencyService` | `partner_agency_templates`, `partner_agency_signatures` |
| Products, supply, stock, expiry | `PartnerTradeService`, `PartnerStockService` | `partner_family_products`, `partner_supply_requests`, `partner_supply_items` |
| Agency sales + invoices (80 mm, one QR) | `PartnerTradeService::sell`, `PartnerAgencyInvoiceService` | `partner_sales`, `partner_sale_items` |
| Online store (publish family products, 6% ZAD commission, holds) | `PartnerOnlineCatalogService`, `PartnerOnlineOrderService`, `PartnerOrderCouponService`, `PartnerStoreCouponService` | `partner_online_reservations`, `partner_order_terms`, `partner_store_coupons(+_usages)`, `partner_coupon_audits` |
| Returns / credit notes | `PartnerReturnService` | `partner_returns`, `partner_return_items` |
| Settlements, dues, withdrawals, IBAN certificate | `PartnerFinanceService`, `PartnerSettlementService`, `PartnerWithdrawalService`, `PartnerPayoutReceiptService` | `partner_settlements`, `partner_settlement_requests`, `partner_settlement_payouts`, `partner_settlement_acks` |
| Closings, reconciliation, adjustments, statements | `PartnerClosingService` | `partner_closings`, `partner_adjustments`, `partner_statement_imports` |
| Tax calculator (estimates only) | `PartnerTaxCalculatorService` | `partner_tax_estimates` |
| Archive ZIP, XLSX | `PartnerArchiveService`, `PartnerXlsx` | `partner_archive_exports` |
| Audit trail | `PartnerFinanceAuditor` | `partner_finance_audits` |
| Subscription coupons for partner plans | `PartnerSubscriptionCouponService` | `partner_subscription_coupons(+_redemptions)` |

Key routes (prefix `/api/v1/app`): `partner/*` (owner), `partner/finance/*` (owner + accountant/auditor), `partner-family/*` (family portal), `family/cashier/family-goods*` and the shared cashier group (cashier selling family goods), public `/a/{token}`, `/a/{token}/pdf`, `/a/{token}/order(/pdf)` (agency invoices), `/r/{token}` (cashier receipts).

Partner staff (2026-12-05): employees are **cashier staff** (`cashier_staff`) of the partner's store. Permissions `supply`, `online`, `menu` let an employee with its own account open only those partner pages (`CashierStaffService::partnerForStaff`). Accounting stays with `partner_members` (accountant/auditor).

## 4. Flutter app (zad_app)

- `lib/features/<area>`: `auth`, `family` (incl. `family/cashier`, `family/cashier/staff`), `partner` (dashboard, trade, invoices, withdrawals, accounting, themes), `driver`, `orders`, `stores`, `products`, `screens` (menu boards), `devices`, `notifications`, `profile`, `home`, `live`, `download`, `app_update`, `splash`.
- `lib/core/config/api_client.dart` — Dio client; base URL per environment.
- `test/` widget tests; `test/screenshots/partner_screens_test.dart` renders goldens that CI prints as base64 (`PV <name> <chunk>`).
- CI: `.github/workflows/build-web.yml` (tests + web build, commits `build/web`), `build-android.yml`.

## 5. Admin dashboard (zad-admin-dashboard)

- React 19 + Vite + TanStack Router (`src/routes`), API client in `src/api`, components in `src/components`.
- Owner control center includes the `partners` section (finance V2 flag, holds) — PR #33.
- Connected to Lovable: never rewrite pushed history (see its `AGENTS.md`).

## 6. Data

- PostgreSQL on Neon (host in the env, never in docs). Tests run on SQLite and on PostgreSQL.
- JSON columns: compare JSON fields as **text** on PostgreSQL (`payload->>'x' = '41'`); see the support-ticket fix PR #70.
- `migrations` table is the source of truth; on 2026-12-05 the only pending migration (`2026_11_23_090000_create_order_schedule_contacts`, table already existed) was made idempotent (PR #67) and recorded; `migrate:status` showed nothing pending afterwards (owner ran it).
