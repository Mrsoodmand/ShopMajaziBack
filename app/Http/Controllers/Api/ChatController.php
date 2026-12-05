<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Services\Chatbot\CatalogSnapshot;
use App\Services\Chatbot\ChatAgent;
use App\Services\Chatbot\ChatLimits;
use App\Services\Chatbot\ChatSwitch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/*
 * POST /api/v1/storefront/chat — the storefront shopping assistant (App\Services\Chatbot\ChatAgent).
 *
 * Body: { locale: "fa"|"en", category?: string, messages: [{ role: "user"|"assistant", content: string }, ...] },
 * ending with the visitor's new message. `category` is the optional topic picked before chatting (see categories()).
 * The site keeps the conversation and sends it each time; nothing is stored here.
 * `visitor` is the random id the widget keeps in the browser, for the per-visitor limits (ChatLimits).
 * Reply: { reply, products: [{ id, kind, name, group, price, url, popular }], redirect, remaining }.
 * Over a limit: 429 with { limit: chat|visitor|ip } (or 503 when the site's daily budget is used up).
 */
class ChatController extends Controller
{
    use ApiResponse;

    /* GET /api/v1/storefront/chat/status — whether the storefront shows the assistant at all (admin › دستیار هوشمند). */
    public function status(): JsonResponse
    {
        return $this->success(['enabled' => ChatSwitch::ready()]);
    }

    /* GET /api/v1/storefront/chat/categories — the optional topic buttons at the start of a chat, only those with products. */
    public function categories(CatalogSnapshot $Catalog): JsonResponse
    {
        return $this->success([
            'enabled' => ChatSwitch::ready(),
            'categories' => $Catalog->categories(),
        ]);
    }

    private const LIMIT_TEXT = [
        'chat' => ['fa' => 'این گفتگو به سقف پیام‌ها رسید. برای ادامه، یک گفتگوی تازه شروع کنید.', 'en' => 'This chat has reached its message limit. Start a new chat to continue.'],
        'visitor' => ['fa' => 'امروز به سقف پیام‌های دستیار رسیدید. فردا دوباره در خدمتتان هستیم؛ تا آن موقع پشتیبانی کنار شماست.', 'en' => 'You have reached today\'s limit for the assistant. It will be back tomorrow; our support team is here meanwhile.'],
        'ip' => ['fa' => 'از این اینترنت امروز پیام زیادی به دستیار رسیده است. لطفاً فردا دوباره امتحان کنید یا با پشتیبانی گفتگو کنید.', 'en' => 'Too many messages came from this network today. Please try again tomorrow or chat with our support team.'],
        'budget' => ['fa' => 'دستیار خرید امروز خیلی شلوغ بوده و تا فردا استراحت می‌کند. لطفاً با پشتیبانی گفتگو کنید.', 'en' => 'The shopping assistant has been very busy today and is resting until tomorrow. Please chat with our support team.'],
    ];

    public function chat(Request $request, ChatAgent $Agent, ChatLimits $Limits): JsonResponse
    {
        $locale = $request->input('locale') === 'en' ? 'en' : 'fa';
        if (!ChatSwitch::ready()) {
            return $this->error($locale === 'en'
                ? 'The shopping assistant is taking a break right now. Our support team is happy to help you meanwhile.'
                : 'دستیار خرید فعلاً در دسترس نیست. همکاران ما در پشتیبانی با کمال میل راهنمایی‌تان می‌کنند.', 503);
        }

        $max = (int)config('chatbot.max_message_chars', 500);
        $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:80'],
            'visitor' => ['nullable', 'string', 'max:64'],
            'messages.*.role' => ['required', 'in:user,assistant'],
            'messages.*.content' => ['required', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'in:' . implode(',', array_keys(CatalogSnapshot::CATEGORIES))],
        ]);

        // Keep the last few turns, starting on a visitor message and alternating, ending on the new visitor message.
        $history = [];
        foreach (array_slice($request->input('messages'), -(int)config('chatbot.max_history', 12)) as $m) {
            $text = trim((string)$m['content']);
            if ($text === '' || (!$history && $m['role'] !== 'user')) {
                continue;
            }
            if ($history && end($history)['role'] === $m['role']) {
                $history[count($history) - 1]['content'] .= "\n" . $text; // two in a row: join them
                continue;
            }
            $history[] = ['role' => $m['role'], 'content' => $text];
        }
        $last = end($history);
        if (!$last || $last['role'] !== 'user') {
            return $this->error('The last message must be the visitor\'s.', 422);
        }
        if (mb_strlen($last['content']) > $max) {
            return $this->error($locale === 'en' ? "Please keep your message under $max characters." : "لطفاً پیامتان را کوتاه‌تر از $max حرف بنویسید.", 422);
        }

        // The browser id when the widget sends one, else the address.
        $ip = (string)$request->ip();
        $visitor = preg_match('/^[A-Za-z0-9-]{8,64}$/', (string)$request->input('visitor')) ? 'v:' . $request->input('visitor') : 'ip:' . $ip;
        $chatMessages = count(array_filter($request->input('messages'), fn($m) => ($m['role'] ?? '') === 'user'));
        if ($why = $Limits->blocked($visitor, $ip, $chatMessages)) {
            return $this->error(self::LIMIT_TEXT[$why][$locale], $why === 'budget' ? 503 : 429, ['limit' => $why]);
        }

        try {
            $reply = $Agent->reply($history, $locale, $request->input('category'));
            $Limits->record($visitor, $ip, ChatLimits::cost($Agent->lastUsage));
            return $this->success($reply + ['remaining' => $Limits->remaining($visitor, $chatMessages)]);
        } catch (\Throwable $e) {
            report($e);
            return $this->error($locale === 'en'
                ? 'Sorry, I can\'t answer right now. Please try again in a moment or chat with our support team.'
                : 'ببخشید، الان نمی‌توانم جواب بدهم. لطفاً چند لحظه‌ی دیگر دوباره امتحان کنید یا با پشتیبانی گفتگو کنید.', 503);
        }
    }
}
