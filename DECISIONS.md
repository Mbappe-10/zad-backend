# DECISIONS.md — decisions taken (newest first)

| Date | Decision | Why |
|---|---|---|
| 2026-12-05 | Partner staff reuse the cashier staff system (`cashier_staff`); new permissions `supply`, `online`, `menu`; employee needs its own account for those pages; shop devices only sell | No duplicate staff system |
| 2026-12-05 | Unpublished product images stay private; cashier gets the picture inside its signed-in list | Existing privacy test |
| 2026-12-05 | Partner dashboard: 8 fixed themes, owner chooses, dashboard only | Owner request; family portal/invoices unchanged |
| 2026-12-05 | Support WhatsApp button for partner + staff; family portal unchanged | Family never sees ZAD |
| 2026-12-05 | Old migration `create_order_schedule_contacts` returns early when the table exists (no manual SQL) | Render shell is hard to type in; no data touched |
| 2026-12-05 | Already existing (owner verified, not rebuilt): product image change by partner + admin approval, product category, online store hides out-of-stock | Avoid duplicate work |
| 2026-12-04/05 | Agency invoice: approved 80 mm layout, ONE QR, paid/change only when recorded, invoice settings per partner, family tax status set by owner only, new invoices only | Legal (no VAT without registration) + owner's design |
| 2026-12-04 | Partial withdrawals reserve the amount on the request; next settlement nets it (no line splitting) | Keeps records immutable |
| 2026-12-04 | IBAN certificate temporary, erased after decision, retention hold possible | Privacy |
| 2026-12-04 | Partner commission VAT not charged until tax review | Owner + legal caution |
| 2026-12-04 | Feature flag `partners.financeV2Enabled` gates new commercial partner features | Safe rollout |
| 2026-12-04 | ZAD reverses its 6% on returned online items; partner coupons; 15-minute stock hold for online orders | P1.5 decisions |
| 2026-12 | Family portal uses the partner's name/brand only, «توريد منتج» flow approved by the stock keeper | Partner brand independence |
| 2026-11 | 6% ZAD commission on partner online sales; none on cashier sales | Commercial model |

Deferred ideas (owner's Claude Project «تصميم زاد»): SoftPOS card payments, ZATCA phase 2 + returns, loyalty card / pager replacement, self-order screens, Makkah leads.
