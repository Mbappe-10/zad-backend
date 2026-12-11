# BUSINESS-RULES.md — rules the code must never break

Approved by the owner during development (Nov–Dec 2026). Changing any of these needs the owner's explicit approval.

## Payments
- Do not modify Moyasar or Apple Pay files, payment keys, or the current payment flow (`MoyasarPaymentController`, `Moyasar*` services, Apple Pay domain file) without owner approval.
- Payment keys are never changed or printed by an agent.

## Direct families vs partners
- Direct families (الأسر المباشرة) are ZAD's own families. Partner work must not change their system, invoices, plans or flows.
- A partner's families belong to that partner only. Data is isolated per partner (every query filters by `partner_account_id`; cross-partner access returns 404/403).
- The family portal never mentions «الشريك» or ZAD Sync; it uses the partner's own name and brand.

## Commission
- ZAD Sync takes **6%** on a partner store's **online** sales (frozen per order at the time of the sale).
- **No** ZAD commission on the partner's physical cashier sales.
- The partner's commission on its families is set per partner/product within the agency contract.

## Tax (VAT / ZATCA)
- VAT and the ZATCA QR apply **only** to a seller registered for VAT with a valid number (15 digits, starts and ends with 3).
- A family's tax status (`unregistered` / `registered` / `review`) is set by the partner owner only, audited, and applies to **new** invoices only. A family typing its own number is not enough.
- Charging VAT for an unregistered family is illegal: never.
- VAT on the partner's commission: **not charged**, shown as “pending tax review” until the owner approves after a tax review. Do not enable it.
- The tax calculator produces estimates only; it never files or charges.

## Invoices
- Agency invoice 80 mm, approved layout: centred header (logo, partner name, title, seller family, FL number, «البائع بالوكالة», CR, agency number, VAT number only if registered), sale details in Saudi time, table «بيان الصنف | الكمية | السعر | الإجمالي», summary, thanks + refund policy from the partner's invoice settings, **one** large QR (40–45 mm), «Powered by ZAD Sync».
- Registered family → title «فاتورة ضريبية مبسطة بالوكالة» + ZATCA QR only. Unregistered → «فاتورة بيع بالوكالة», verification QR «كود التحقق من الفاتورة», no VAT line.
- Paid / net / change are printed **only** if the cashier recorded them; never invented.
- A multi-family basket gets one invoice per family + one summary with one QR.
- The partner's own products use the same layout without agency lines.

## Financial records
- Never delete or retro-edit invoices, contracts, acknowledgements, settlements, payouts, credit notes. Corrections are new documents (credit notes, adjustments).
- No duplicate wallets.
- Completed withdrawal records are locked (only certificate/absorption fields may change).

## Withdrawals (family dues)
- Each family's dues are independent. Partial or full withdrawal; per-partner settings: minimum (default 80 SAR), waiting days (default 5), cash and/or bank allowed, notifications.
- Bank withdrawals need a temporary IBAN certificate; it is erased after the decision (hourly retry `partners:purge-iban-certificates`) unless under `retention_hold`.
- Acknowledgement receipt with logo, stamp and e-signature.

## Partner staff
- One staff system: the cashier staff system (PIN, permissions, shifts, attendance, reports). Jobs: cashier, supply keeper, online manager, menu manager, supervisor. Accounting = partner members (accountant/auditor).

## Releases
- No merge/deploy without owner approval; no destructive migrations; rollback plan with each release; never claim “live” without production evidence.
