<?php

namespace GoftinoBridge;

/**
 * Webhook addresses. Neither Goftino nor Bale documents a signature, so each address holds its own key, made from the
 * secret: one leaked address does not give away the others.
 */
class Webhooks
{
    public static function key(string $for): string
    {
        return substr(hash_hmac('sha256', $for, app(Settings::class)->secret()), 0, 48);
    }

    public static function valid(string $for, ?string $key): bool
    {
        return app(Settings::class)->secret() !== '' && hash_equals(self::key($for), (string) $key);
    }

    public static function url(string $path): string
    {
        return rtrim((string) config('goftino-bridge.public_url'), '/') . '/api/goftino-bridge/' . $path;
    }

    public static function goftinoUrl(): string
    {
        return self::url('goftino/' . self::key('goftino'));
    }

    public static function botUrl(string $platform): string
    {
        return self::url("bot/$platform/" . self::key("bot-$platform"));
    }
}
