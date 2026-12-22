<?php

namespace GoftinoBridge\Clients;

use GoftinoBridge\BridgeException;
use GoftinoBridge\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The Telegram bot API, and Bale's copy of it (https://docs.bale.ai). */
class BotClient
{
    /** $token: null uses the saved one. */
    public function __construct(private readonly string $platform, private readonly ?string $token = null)
    {
    }

    public function configured(): bool
    {
        return (bool) $this->token();
    }

    /** The bot's own id, the part of the token before the colon. Not secret. */
    public function id(): string
    {
        return strstr((string) $this->token(), ':', true) ?: '';
    }

    public function call(string $method, array $data = []): mixed
    {
        return $this->result($method, fn () => Http::asJson()->connectTimeout(5)->timeout(20)->post($this->url("bot%s/$method"), $data));
    }

    public function sendText(string $chatId, string $text, array $extra = []): void
    {
        $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text] + $extra);
    }

    /** Uploads the file itself: Bale takes only a few file types by address. */
    public function sendFile(string $chatId, string $method, string $field, string $contents, string $name): void
    {
        $this->result($method, fn () => Http::connectTimeout(5)->timeout(90)->attach($field, $contents, $name)
            ->post($this->url("bot%s/$method"), ['chat_id' => $chatId]));
    }

    /** Opens a customer's file for streaming. */
    public function download(string $fileId): Response
    {
        $path = $this->call('getFile', ['file_id' => $fileId])['file_path'] ?? null;
        if (!$path) {
            throw new BridgeException("$this->platform getFile: no file_path", true);
        }
        try {
            $response = Http::withOptions(['stream' => true])->connectTimeout(5)->timeout(90)->get($this->url('file/bot%s/') . ltrim($path, '/'));
        } catch (ConnectionException) {
            throw new BridgeException("$this->platform file download: no connection");
        }
        if (!$response->successful()) {
            throw new BridgeException("$this->platform file download: HTTP {$response->status()}");
        }
        return $response;
    }

    private function result(string $method, \Closure $request): mixed
    {
        try {
            $response = $request();
        } catch (ConnectionException) { // its message holds the address, and so the token
            throw new BridgeException("$this->platform $method: no connection");
        }
        if ($response->successful() && $response->json('ok') === true) {
            return $response->json('result');
        }
        $code = (int) ($response->json('error_code') ?: $response->status());
        // 400: refused as it is. 403: the customer blocked the bot.
        throw new BridgeException("$this->platform $method: $code " . mb_substr((string) $response->json('description'), 0, 200),
            in_array($code, [400, 403], true), $code === 429 ? max(1, (int) $response->json('parameters.retry_after') ?: 30) : null, $code);
    }

    private function url(string $path): string
    {
        return rtrim($this->config('url'), '/') . '/' . sprintf($path, $this->token());
    }

    private function token(): ?string
    {
        return $this->token ?? app(Settings::class)->token($this->platform);
    }

    private function config(string $key): mixed
    {
        return config("goftino-bridge.bots.$this->platform.$key");
    }
}
