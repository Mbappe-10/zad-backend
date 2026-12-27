<?php
return [
    // Legacy switch. The dashboard decides now: orders_sales.familyApologyEnabled / familyExtensionEnabled.
    // This does not authorize any provider refund, payment, or SMS.
    'enabled' => (bool) env('ZAD_V4_FAMILY_ACTIONS_ENABLED', false),
    'extension_enabled' => false,
];
