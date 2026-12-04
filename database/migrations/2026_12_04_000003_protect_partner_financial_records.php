<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0: a partner's financial and legal records must never vanish through a cascading delete.
 *
 * Every link below was cascadeOnDelete: deleting a partner (or the market family behind it, or one of its
 * families) silently deleted invoices, contracts, settlements and signed receipts. They now refuse the delete
 * (restrict). Partners and families are suspended, never deleted. Sessions, invites, branches and notifications
 * keep their cascade: they are not records.
 *
 * Changes only the constraint, never the data. down() puts the cascades back: it exists for a failed deploy
 * only and must not be run in production without an approved plan, since it brings the cascade risk back.
 *
 * PostgreSQL: each ALTER TABLE takes a short ACCESS EXCLUSIVE lock on the child table and validates the new
 * key by scanning it; the partner tables are small, and the whole migration runs in one transaction.
 */
return new class extends Migration
{
    /** [table, column, referenced table]. Public so the migration test checks every link. */
    public const LINKS = [
        ['partner_accounts', 'productive_family_id', 'productive_families'],
        ['partner_families', 'partner_account_id', 'partner_accounts'],
        ['partner_family_audits', 'partner_account_id', 'partner_accounts'],
        ['partner_agency_templates', 'partner_account_id', 'partner_accounts'],
        ['partner_agency_signatures', 'partner_account_id', 'partner_accounts'],
        ['partner_agency_signatures', 'partner_family_id', 'partner_families'],
        ['partner_agency_signatures', 'partner_agency_template_id', 'partner_agency_templates'],
        ['partner_family_products', 'partner_account_id', 'partner_accounts'],
        ['partner_family_products', 'partner_family_id', 'partner_families'],
        ['partner_supply_requests', 'partner_account_id', 'partner_accounts'],
        ['partner_supply_requests', 'partner_family_id', 'partner_families'],
        ['partner_supply_items', 'partner_supply_request_id', 'partner_supply_requests'],
        ['partner_supply_items', 'partner_family_product_id', 'partner_family_products'],
        ['partner_sales', 'partner_account_id', 'partner_accounts'],
        ['partner_sales', 'partner_family_id', 'partner_families'],
        ['partner_sale_items', 'partner_sale_id', 'partner_sales'],
        ['partner_settlements', 'partner_account_id', 'partner_accounts'],
        ['partner_settlement_requests', 'partner_account_id', 'partner_accounts'],
        ['partner_settlement_requests', 'partner_family_id', 'partner_families'],
        ['partner_settlement_acks', 'partner_settlement_id', 'partner_settlements'],
        ['partner_settlement_acks', 'partner_family_id', 'partner_families'],
        // Coupon usage is money given away: the record of who got which discount on which purchase stays.
        ['partner_subscription_coupon_redemptions', 'coupon_id', 'partner_subscription_coupons'],
        ['partner_subscription_coupon_redemptions', 'purchase_id', 'family_store_purchases'],
        ['partner_subscription_coupon_redemptions', 'partner_account_id', 'partner_accounts'],
        ['partner_store_coupons', 'partner_account_id', 'partner_accounts'],
        ['partner_store_coupons', 'store_id', 'stores'],
        ['partner_store_coupon_usages', 'coupon_id', 'partner_store_coupons'],
    ];

    public function up(): void
    {
        $this->relink(restrict: true);
    }

    public function down(): void
    {
        $this->relink(restrict: false);
    }

    private function relink(bool $restrict): void
    {
        foreach (collect(self::LINKS)->groupBy(0) as $table => $links) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($links, $restrict): void {
                foreach ($links as [, $column]) {
                    $t->dropForeign([$column]);
                }
            });
            Schema::table($table, function (Blueprint $t) use ($links, $restrict): void {
                foreach ($links as [, $column, $references]) {
                    $fk = $t->foreign($column)->references('id')->on($references);
                    $restrict ? $fk->restrictOnDelete() : $fk->cascadeOnDelete();
                }
            });
        }
    }
};
