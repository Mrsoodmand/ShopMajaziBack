<?php

/*
 * Shopping assistant on the storefront (App\Services\Chatbot\ChatAgent, POST /api/v1/storefront/chat).
 * Only recommends products from the site's own catalogue; it can't order, pay or see accounts.
 */
return [
    // Kill switch. Off, or no API key, and the endpoint answers 503 with a polite "not available" line.
    'enabled' => env('CHATBOT_ENABLED', true),

    // Read here, not by the SDK from the environment, so it still works after `php artisan config:cache`.
    'api_key' => env('ANTHROPIC_API_KEY'),

    // claude-haiku-5-5: chosen for the storefront (about 40x cheaper than claude-opus-5-5, enough for product search).
    'model' => env('CHATBOT_MODEL', 'claude-haiku-5-5'),

    // low | medium | high. Short shopping answers need little thinking; low keeps replies fast and cheap.
    'effort' => env('CHATBOT_EFFORT', 'low'),

    'max_tokens' => 4000,
    'timeout' => 45,             // seconds per call to Claude
    'max_tool_rounds' => 4,      // search rounds per visitor message, then it must answer
    'max_message_chars' => 500,  // one visitor message
    'max_history' => 12,         // messages kept from the conversation (visitor + assistant)
    'max_cards' => 4,            // product cards under one reply
    'catalog_ttl' => 600,        // seconds the product list is cached

    /*
     * Limits per visitor (App\Services\Chatbot\ChatLimits). A "visitor" is the random id the widget keeps in the
     * browser; it can be reset by clearing site data, so the per-IP cap and the daily budget are the hard stops.
     * The IP cap is high because many Iranian mobile users share one address.
     */
    'limits' => [
        'per_chat' => (int)env('CHATBOT_PER_CHAT', 20),           // visitor messages in one conversation
        'per_visitor_day' => (int)env('CHATBOT_PER_DAY', 40),     // visitor messages per browser per day
        'per_ip_day' => (int)env('CHATBOT_PER_IP_DAY', 200),      // visitor messages per IP address per day
        'per_minute' => 8,                                        // per IP, against scripts
        'daily_budget_usd' => (float)env('CHATBOT_DAILY_BUDGET', 10), // whole site; above it the assistant rests until tomorrow
    ],

    // USD per million tokens [input, output], for the daily budget and the usage log. Cache reads cost 10% of input.
    'prices' => [
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50],
    ],
];
