<?php

namespace GoftinoBridge;

use GoftinoBridge\Clients\BotClient;
use GoftinoBridge\Clients\GoftinoClient;
use GoftinoBridge\Models\BridgeChat;
use GoftinoBridge\Models\BridgeMessage;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Customer on Telegram/Bale ⇄ operator in Goftino. The webhooks only save a message (receive*); deliver() sends what is
 * waiting, right after the webhook is answered and again from goftino:retry. A call that times out after the other side
 * took it is sent twice: better than losing it.
 */
class Bridge
{
    /** Starts our own notes to operators, so a note that comes back through the webhook is never sent to a customer. */
    private const NOTE = '⚠️ پیام به مشتری نرسید';

    private const BOT_FILE_LIMIT = 20 * 1024 * 1024;  // what getFile gives out
    private const UPLOAD_LIMIT = 50 * 1024 * 1024;

    public function __construct(private readonly GoftinoClient $goftino)
    {
    }

    public function bot(string $platform): BotClient
    {
        return new BotClient($platform);
    }

    /** A bot update. Returns the chat when something is waiting to be sent. */
    public function receiveFromBot(string $platform, array $update): ?BridgeChat
    {
        $edited = isset($update['edited_message']);
        $message = $update['message'] ?? $update['edited_message'] ?? null;
        $from = $message['from'] ?? [];
        if (!isset($message['message_id'], $message['chat']['id']) || ($message['chat']['type'] ?? '') !== 'private' || !empty($from['is_bot'])) {
            return null;
        }

        $chatId = (string) $message['chat']['id'];
        // The bot's id is in it because each bot numbers its messages itself: a new token starts over.
        $key = "$platform:{$this->bot($platform)->id()}:$chatId:{$message['message_id']}" . ($edited ? ':e' . ($message['edit_date'] ?? $update['update_id'] ?? '') : '');
        if (BridgeMessage::where('external_key', $key)->exists()) {
            return null;
        }

        $limit = "goftino-bridge:$platform:$chatId";
        if (RateLimiter::tooManyAttempts($limit, config('goftino-bridge.per_minute'))) {
            if (Cache::add("$limit:told", 1, 60)) {
                $this->reply($platform, $chatId, 'too_many');
            }
            return null;
        }
        RateLimiter::hit($limit);

        $text = trim((string) ($message['text'] ?? ''));
        if (!$edited && preg_match('~^/start(\s|$)~', $text)) { // no Goftino chat yet: each one uses up the plan
            $this->reply($platform, $chatId, 'welcome', ['reply_markup' => [
                'keyboard' => [[['text' => config('goftino-bridge.texts.share_phone'), 'request_contact' => true]]],
                'resize_keyboard' => true, 'one_time_keyboard' => true,
            ]]);
            return null;
        }

        $chat = BridgeChat::firstOrCreate(['platform' => $platform, 'bot_chat_id' => $chatId]);
        $chat->fill([
            'name' => mb_substr(trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')), 0, 190) ?: null,
            'username' => $from['username'] ?? null,
        ]);

        $contact = $message['contact'] ?? null;
        // Their own number only; anyone else's contact goes through as a message.
        if ($contact && isset($contact['user_id'], $from['id']) && (string) $contact['user_id'] === (string) $from['id']) {
            $chat->phone = $this->phone((string) ($contact['phone_number'] ?? ''));
            if ($chat->isDirty()) {
                $chat->profile_synced_at = null;
            }
            $chat->save();
            $this->reply($platform, $chatId, 'phone_saved', ['reply_markup' => ['remove_keyboard' => true]]);
            return $chat->goftino_chat_id ? $chat : null;
        }
        if ($chat->isDirty()) {
            $chat->profile_synced_at = null;
            $chat->save();
        }

        $payload = $this->readBotMessage($message);
        if ($edited) {
            $payload['text'] = trim("✏️ ویرایش پیام:\n" . $payload['text']);
        }
        BridgeMessage::insertOrIgnore([
            'chat_id' => $chat->id, 'direction' => 'in', 'external_key' => $key,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'file_token' => isset($payload['file_id']) ? Str::random(40) : null,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $chat;
    }

    /** A Goftino webhook call. Only operators' messages in the bots' chats matter; the website's chats are ignored. */
    public function receiveFromGoftino(array $body): ?BridgeChat
    {
        $data = $body['data'] ?? [];
        if (($body['event'] ?? '') !== 'new_message' || ($data['sender']['from'] ?? '') !== 'operator' || empty($data['chat_id'])) {
            return null;
        }
        $chat = BridgeChat::where('goftino_chat_id', (string) $data['chat_id'])->first();
        if (!$chat) {
            return null;
        }

        $type = (string) ($data['type'] ?? '');
        $content = $data['content'] ?? '';
        if (is_string($content) && str_starts_with($content, self::NOTE)) {
            return null;
        }
        // Known types only, so an internal kind (a note, a transfer) is never shown to a customer.
        if (!in_array($type, ['text', 'file', 'voice'], true)) {
            Log::info("goftino-bridge: Goftino message type '$type' not sent to the customer");
            return null;
        }

        $key = 'goftino:' . ($data['message_id'] ?? sha1(json_encode($data)));
        $parts = $type === 'text' ? mb_str_split($this->plainText((string) (is_string($content) ? $content : '')), 4000) : [null];
        foreach ($parts as $i => $text) {
            BridgeMessage::insertOrIgnore([
                'chat_id' => $chat->id, 'direction' => 'out', 'external_key' => "$key#$i",
                'payload' => json_encode(['type' => $type, 'text' => $text, 'content' => $type === 'text' ? null : $content,
                    'operator_id' => $data['sender']['id'] ?? null], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return $chat;
    }

    /** Sends what is waiting for one chat, in order. */
    public function deliver(int $chatId): void
    {
        try {
            Cache::lock("goftino-bridge:deliver:$chatId", 300)->block(15, function () use ($chatId) {
                $chat = BridgeChat::find($chatId);
                if (!$chat) {
                    return;
                }
                $this->deliverDirection($chat, 'in');
                $this->deliverDirection($chat, 'out');
                $this->syncProfile($chat);
            });
        } catch (LockTimeoutException) {
            // Another request is sending for this chat; goftino:retry picks up anything it missed.
        }
    }

    /** Everything that is due. @return int chats handled */
    public function deliverDue(): int
    {
        $ids = BridgeMessage::where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->distinct()->limit(200)->pluck('chat_id');
        $ids->each(fn ($id) => $this->deliver($id));
        return $ids->count();
    }

    private function deliverDirection(BridgeChat $chat, string $direction): void
    {
        while ($message = BridgeMessage::where(['chat_id' => $chat->id, 'direction' => $direction, 'status' => 'pending'])->orderBy('id')->first()) {
            if ($message->next_attempt_at?->isFuture()) {
                return; // later messages wait behind it, so the order stays right
            }
            try {
                $direction === 'in' ? $this->toGoftino($chat, $message) : $this->toCustomer($chat, $message);
                $message->update(['status' => 'sent', 'error' => null]);
            } catch (BridgeException $e) {
                $attempts = $message->attempts + 1;
                $failed = $e->permanent || $attempts >= config('goftino-bridge.max_attempts');
                $message->update([
                    'attempts' => $attempts,
                    'status' => $failed ? 'failed' : 'pending',
                    'next_attempt_at' => $failed ? null : now()->addSeconds($e->retryAfter ?? min(3600, 30 * 2 ** $attempts)),
                    'error' => mb_substr($e->getMessage(), 0, 500),
                ]);
                Log::warning("goftino-bridge: message #$message->id try $attempts: {$e->getMessage()}");
                if (!$failed) {
                    return;
                }
                if ($direction === 'out') {
                    $this->tellOperator($chat, $message, $e);
                }
            }
        }
    }

    private function toGoftino(BridgeChat $chat, BridgeMessage $message): void
    {
        $text = $message->payload['text'] ?? '';
        if ($message->file_token) {
            $text = trim("$text\n" . Webhooks::url("file/$message->file_token"));
        }

        if ($chat->goftino_chat_id) {
            try {
                $this->goftino->sendFromUser($chat->goftino_chat_id, $text);
                return;
            } catch (BridgeException $e) {
                // Refused: a deleted chat gets a new one, anything else is the message's own problem.
                if (!$e->permanent || $this->goftino->chatExists($chat->goftino_chat_id)) {
                    throw $e;
                }
            }
        }
        $created = $this->goftino->createChat($text);
        $chat->update(['goftino_chat_id' => $created['chat_id'], 'goftino_user_id' => $created['user_id'], 'profile_synced_at' => null]);
    }

    private function toCustomer(BridgeChat $chat, BridgeMessage $message): void
    {
        $bot = $this->bot($chat->platform);
        $payload = $message->payload;
        if ($payload['type'] === 'text') {
            $bot->sendText($chat->bot_chat_id, $payload['text']);
            return;
        }

        $url = $this->fileUrl($payload['content']);
        if (!$url) {
            throw new BridgeException('Goftino file message without a file address', true);
        }
        // Only Goftino's own files are fetched by this server; any other address goes out as a link.
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !($host === 'goftino.com' || str_ends_with($host, '.goftino.com'))) {
            $bot->sendText($chat->bot_chat_id, $url);
            return;
        }
        try {
            $file = Http::withOptions(['stream' => true, 'allow_redirects' => false])->connectTimeout(5)->timeout(90)->get($url);
        } catch (ConnectionException) {
            throw new BridgeException('Goftino file download: no connection');
        }
        if (!$file->successful()) {
            throw new BridgeException("Goftino file download: HTTP {$file->status()}");
        }
        $contents = '';
        $stream = $file->toPsrResponse()->getBody();
        while (!$stream->eof()) {
            $contents .= $stream->read(65536);
            if (strlen($contents) > self::UPLOAD_LIMIT) {
                $bot->sendText($chat->bot_chat_id, $url);
                return;
            }
        }

        $name = is_array($payload['content']) ? ($payload['content']['file_name'] ?? $payload['content']['name'] ?? null) : null;
        $name = basename((string) ($name ?: rawurldecode((string) parse_url($url, PHP_URL_PATH)))) ?: 'file';
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        [$method, $field] = match (true) {
            in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) && strlen($contents) < 10 * 1024 * 1024 => ['sendPhoto', 'photo'],
            in_array($extension, ['ogg', 'oga'], true) => ['sendVoice', 'voice'],
            default => ['sendDocument', 'document'],
        };
        $bot->sendFile($chat->bot_chat_id, $method, $field, $contents, $name);
    }

    /** Name, phone and where the customer came from. Never holds up a message; tried again with the next one. */
    private function syncProfile(BridgeChat $chat): void
    {
        if (!$chat->goftino_user_id || $chat->profile_synced_at) {
            return;
        }
        $label = config("goftino-bridge.bots.$chat->platform.label");
        try {
            $this->goftino->updateUser($chat->goftino_user_id, array_filter([
                'name' => $chat->name ?: "کاربر $label",
                'phone' => $chat->phone,
                'description' => $label . ($chat->username ? " @$chat->username" : ''),
                'tags' => [$label],
            ]));
            $chat->update(['profile_synced_at' => now()]);
        } catch (BridgeException $e) {
            Log::warning("goftino-bridge: profile of chat #$chat->id: {$e->getMessage()}");
        }
    }

    private function tellOperator(BridgeChat $chat, BridgeMessage $message, BridgeException $why): void
    {
        $operator = $message->payload['operator_id'] ?? null;
        if (!$operator || !$chat->goftino_chat_id) {
            return;
        }
        $reason = $why->status === 403 ? 'مشتری ربات را مسدود کرده است.' : 'ربات پیام را نپذیرفت.';
        try {
            $this->goftino->sendNote($chat->goftino_chat_id, $operator, self::NOTE . ": $reason");
        } catch (BridgeException $e) {
            Log::warning("goftino-bridge: note for chat #$chat->id: {$e->getMessage()}");
        }
    }

    private function reply(string $platform, string $chatId, string $text, array $extra = []): void
    {
        dispatch(function () use ($platform, $chatId, $text, $extra) {
            try {
                (new BotClient($platform))->sendText($chatId, config("goftino-bridge.texts.$text"), $extra);
            } catch (BridgeException $e) {
                Log::warning("goftino-bridge: $text reply: {$e->getMessage()}");
            }
        })->afterResponse();
    }

    /** @return array{text: string, file_id?: string, file_name?: string, mime?: string} */
    private function readBotMessage(array $message): array
    {
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $labels = ['animation' => '🎞 گیف', 'document' => '📎 فایل', 'video' => '🎬 ویدیو', 'voice' => '🎤 پیام صوتی', 'audio' => '🎵 فایل صوتی', 'video_note' => '🎬 ویدیو'];
        $file = null;
        $label = '';
        if (!empty($message['photo'])) {
            $file = end($message['photo']); // the largest size
            $file['mime_type'] = 'image/jpeg';
            $label = '🖼 عکس';
        } else {
            foreach ($labels as $kind => $name) {
                if (!empty($message[$kind]['file_id'])) {
                    $file = $message[$kind];
                    $label = $name;
                    break;
                }
            }
        }
        if ($file) {
            $label .= !empty($file['file_name']) ? " ({$file['file_name']})" : '';
            if (($file['file_size'] ?? 0) > self::BOT_FILE_LIMIT) {
                return ['text' => trim("$text\n$label: بزرگ‌تر از ۲۰ مگابایت است و قابل دریافت نیست.")];
            }
            return ['text' => trim("$text\n$label:"), 'file_id' => $file['file_id'], 'file_name' => $file['file_name'] ?? null, 'mime' => $file['mime_type'] ?? null];
        }

        if ($text !== '') {
            return ['text' => $text];
        }
        if (isset($message['location']['latitude'], $message['location']['longitude'])) {
            return ['text' => "📍 https://maps.google.com/?q={$message['location']['latitude']},{$message['location']['longitude']}"];
        }
        if (isset($message['contact'])) {
            return ['text' => trim('👤 ' . ($message['contact']['first_name'] ?? '') . ' ' . ($message['contact']['phone_number'] ?? ''))];
        }
        if (isset($message['sticker'])) {
            return ['text' => trim('استیکر ' . ($message['sticker']['emoji'] ?? ''))];
        }
        return ['text' => '(پیامی از نوعی که اینجا نمایش داده نمی‌شود)'];
    }

    /** Goftino's [button title="…" action="open_url" data="…"] as plain text. */
    private function plainText(string $text): string
    {
        return trim(preg_replace_callback('/\[button\s([^\]]*)\]/u', function ($m) {
            preg_match_all('/(\w+)="([^"]*)"/u', $m[1], $pairs);
            $button = array_combine($pairs[1], $pairs[2]);
            return ($button['title'] ?? '') . (($button['action'] ?? '') === 'open_url' ? ': ' . ($button['data'] ?? '') : '');
        }, $text) ?? $text);
    }

    /** Goftino does not document what a file message holds, so an address is looked for in either shape. */
    private function fileUrl(mixed $content): ?string
    {
        $candidates = is_array($content) ? array_map(fn ($k) => $content[$k] ?? null, ['file_url', 'url', 'link', 'src', 'file']) : [$content];
        foreach ($candidates as $url) {
            if (is_string($url) && str_starts_with($url, '//')) {
                $url = "https:$url";
            }
            if (is_string($url) && preg_match('~^https?://\S+$~i', trim($url))) {
                return trim($url);
            }
        }
        return null;
    }

    private function phone(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if ($digits === '') {
            return null;
        }
        return preg_match('/^(?:98|0098)?0?(9\d{9})$/', $digits, $m) ? "0$m[1]" : mb_substr("+$digits", 0, 20);
    }
}
