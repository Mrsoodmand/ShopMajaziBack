<?php

/*
 * External payment gateway (docs: AshkeAshuraDev/Back/docs/external-gateway-new-site-plan.md): other websites open
 * payments through shopmajazi.com, customers pay at ZarinPal or Zibal, and each site has its own panel at /gateway.
 * Sites are added in admin › سایت‌های درگاه (resources/admin/pages/gateway-sites).
 */
return [
    // Gateways an admin can pick for a site. The first one is the default.
    'gateways' => [
        'zarinpal' => 'زرین‌پال',
        'zibal' => 'زیبال',
    ],

    // Merchant codes. Empty: the shop's own merchant from admin › درگاه‌های پرداخت (App\Services\Payments\GatewayManager),
    // never its test merchant, so a gateway in test mode for the shop still takes real payments here.
    'zarinpal_merchant' => env('EXTERNAL_ZARINPAL_MERCHANT'),
    'zibal_merchant' => env('EXTERNAL_ZIBAL_MERCHANT'),
];
