<?php

namespace GoftinoBridge\Clients;

use GoftinoBridge\BridgeException;
use GoftinoBridge\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** https://api.goftino.com */
class GoftinoClient
{
    /** $key: null uses the saved one. */
    public function __construct(private readonly ?string $key = null)
    {
    }

    /** Starts a chat with the customer's first message. Uses one chat of the plan. @return array{chat_id: string, user_id: string} */
    public function createChat(string $message): array
    {
        $data = $this->call('post', 'create_chat', ['user_message' => $message]);
        if (empty($data['chat_id']) || empty($data['user_id'])) {
            throw new BridgeException('Goftino create_chat: no chat_id in the answer');
        }
        return $data;
    }

    public function sendFromUser(string $chatId, string $message): void
    {
        $this->call('post', 'send_message_from_user', ['chat_id' => $chatId, 'message' => $message]);
    }

    /** A note only the operators see. */
    public function sendNote(string $chatId, string $operatorId, string $message): void
    {
        $this->call('post', 'send_note', ['chat_id' => $chatId, 'operator_id' => $operatorId, 'message' => $message]);
    }

    public function updateUser(string $userId, array $fields): void
    {
        $this->call('post', 'user_data', ['user_id' => $userId] + $fields);
    }

    /** False only when Goftino itself says it does not know the chat. */
    public function chatExists(string $chatId): bool
    {
        try {
            $this->call('get', 'chat_data', ['chat_id' => $chatId, 'limit' => 1]);
            return true;
        } catch (BridgeException $e) {
            if ($e->permanent) {
                return false;
            }
            throw $e;
        }
    }

    public function panel(): array
    {
        return $this->call('get', 'panel_data');
    }

    private function call(string $method, string $path, array $data = []): array
    {
        try {
            $response = Http::withHeaders(['goftino-key' => (string) ($this->key ?? app(Settings::class)->goftinoKey())])
                ->acceptJson()->asJson()->connectTimeout(5)->timeout(20)
                ->{$method}(rtrim(config('goftino-bridge.goftino.url'), '/') . '/' . $path, $data);
        } catch (ConnectionException) {
            throw new BridgeException("Goftino $path: no connection");
        }

        if ($response->successful() && $response->json('status') === 'success') {
            return (array) $response->json('data', []);
        }

        $code = (string) $response->json('code');
        // 2: invalid parameters. 1 (key), 3 (permission) and 4 (their error) can clear up, so those are tried again.
        throw new BridgeException("Goftino $path: HTTP {$response->status()}, code " . ($code ?: '-'), $code === '2',
            $response->status() === 429 ? max(1, (int) $response->header('Retry-After') ?: 60) : null, $response->status());
    }
}
