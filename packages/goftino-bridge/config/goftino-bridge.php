<?php

return [
    'goftino' => [
        'key' => env('GOFTINO_API_KEY'),
        'url' => env('GOFTINO_API_URL', 'https://api.goftino.com/v1'),
    ],

    // Bale's bot API copies Telegram's, so one client serves both. A bot without a token is off.
    'bots' => [
        'telegram' => [
            'token' => env('GOFTINO_TELEGRAM_BOT_TOKEN'),
            'url' => env('GOFTINO_TELEGRAM_API_URL', 'https://api.telegram.org'),
            'label' => 'تلگرام',
        ],
        'bale' => [
            'token' => env('GOFTINO_BALE_BOT_TOKEN'),
            'url' => env('GOFTINO_BALE_API_URL', 'https://tapi.bale.ai'),
            'label' => 'بله',
        ],
    ],

    // The webhook addresses are made from this. Changing it means running goftino:setup again and
    // pasting the new address into Goftino's settings. Empty: the webhooks answer 404.
    'secret' => env('GOFTINO_BRIDGE_SECRET'),

    // Public address of this site, used for the webhooks and the customers' file links.
    'public_url' => env('GOFTINO_BRIDGE_URL', env('APP_URL')),

    // Messages one customer may send in a minute.
    'per_minute' => (int) env('GOFTINO_BRIDGE_PER_MINUTE', 20),

    // Tries before a message is given up on (the wait doubles each time, up to an hour).
    'max_attempts' => 10,

    'texts' => [
        'welcome' => "سلام، خوش آمدید 👋\nپیام خود را همین‌جا بنویسید؛ همکاران ما به شما پاسخ می‌دهند.\nدر صورت تمایل، می‌توانید شماره خود را هم با دکمه زیر بفرستید.",
        'share_phone' => '📱 ارسال شماره من',
        'phone_saved' => 'سپاس، شماره شما ثبت شد. پیام خود را بنویسید.',
        'too_many' => 'تعداد پیام‌های شما زیاد است و پیام‌های آخر ارسال نشد. لطفاً یک دقیقه دیگر دوباره بفرستید.',
    ],
];
