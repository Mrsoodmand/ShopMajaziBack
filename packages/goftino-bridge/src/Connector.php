<?php

namespace GoftinoBridge;

use GoftinoBridge\Clients\BotClient;
use Illuminate\Support\Facades\Log;

/** Points a bot's webhook at this site. Used by the admin page and goftino:setup. */
class Connector
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Who the bot is, and the other site it is connected to, if any. Changes nothing.
     *
     * @return array{username: string, takenBy: ?string}
     */
    public function look(string $platform, string $token): array
    {
        $bot = new BotClient($platform, $token);
        $username = (string) ($bot->call('getMe')['username'] ?? '');
        $url = (string) ($bot->call('getWebhookInfo')['url'] ?? '');
        return ['username' => $username, 'takenBy' => $url !== '' && $url !== Webhooks::botUrl($platform) ? (string) (parse_url($url, PHP_URL_HOST) ?: $url) : null];
    }

    /** Takes the bot over whatever it was connected to: check look()['takenBy'] first. */
    public function connect(string $platform, string $token, string $username): void
    {
        (new BotClient($platform, $token))->call('setWebhook', ['url' => Webhooks::botUrl($platform)] + ($platform === 'telegram'
            ? ['secret_token' => Webhooks::key('telegram-header'), 'allowed_updates' => ['message', 'edited_message']] : []));
        $this->settings->markConnected($platform, $token, $username);
    }

    /** For a bot that was replaced or removed. Leaves it alone when it is connected to another site. */
    public function disconnect(string $platform, string $token): void
    {
        try {
            $bot = new BotClient($platform, $token);
            if (($bot->call('getWebhookInfo')['url'] ?? '') === Webhooks::botUrl($platform)) {
                $bot->call('deleteWebhook');
            }
        } catch (BridgeException $e) { // the old token may already be revoked
            Log::warning("goftino-bridge: old $platform bot not disconnected: {$e->getMessage()}");
        }
    }
}
