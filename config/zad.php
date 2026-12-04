<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Platform Owner
    |--------------------------------------------------------------------------
    |
    | بيانات مالك منصة زاد سينك محفوظة داخل متغيرات البيئة، ولا توضع مباشرة
    | داخل الكود أو GitHub.
    |
    */

    'owner' => [
        'email' => env('ZAD_OWNER_EMAIL'),
        'password' => env('ZAD_OWNER_PASSWORD'),
    ],

    // Partner agency / collection / settlement / tax features (this release). Off in production until the
    // owner turns partners.financeV2Enabled on after the legal and accounting review; on elsewhere for testing.
    'partner_finance_v2_default' => (bool) env('ZAD_PARTNER_FINANCE_V2', env('APP_ENV') !== 'production'),

];
