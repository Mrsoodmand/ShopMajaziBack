<?php

namespace App\Services\Chatbot;

use App\Models\Setting;
use App\Services\CacheManager;
use Illuminate\Support\Facades\Cache;

/*
 * The admin's on/off switch for the storefront shopping assistant (admin › دستیار هوشمند, Admin\ChatbotApiController),
 * kept in the `settings` row named "chatbot": {"enabled": bool}. No row means off.
 *
 * On here is not enough to answer: config/chatbot.php's CHATBOT_ENABLED and the API key must be set too (ready()).
 * Off: the storefront stops showing the widget (GET storefront/chat/status) and POST storefront/chat answers 503.
 */
class ChatSwitch
{
    private const CACHE_KEY = 'chatbot-switch';

    public static function on(): bool
    {
        return Cache::remember(self::CACHE_KEY, 60, function () {
            $Saved = json_decode((string)optional(Setting::where('name', 'chatbot')->first())->key, true);
            return is_array($Saved) && ($Saved['enabled'] ?? false) === true;
        });
    }

    /* Whether the server is set up for it at all (.env), whatever the admin chose. */
    public static function configured(): bool
    {
        return (bool)(config('chatbot.enabled') && config('chatbot.api_key'));
    }

    /* Switched on by the admin and set up on the server: the assistant answers. */
    public static function ready(): bool
    {
        return self::configured() && self::on();
    }

    public static function save(bool $Enabled): void
    {
        $Row = Setting::where('name', 'chatbot')->first() ?? (new Setting())->forceFill(['name' => 'chatbot']);
        $Row->forceFill(['key' => json_encode(['enabled' => $Enabled])])->save();
        Cache::forget(self::CACHE_KEY);
        app(CacheManager::class)->refreshStorefront('chat'); // the storefront's copy of chat/status
    }
}
