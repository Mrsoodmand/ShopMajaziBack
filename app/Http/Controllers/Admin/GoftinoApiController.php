<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use GoftinoBridge\BridgeException;
use GoftinoBridge\Clients\GoftinoClient;
use GoftinoBridge\Connector;
use GoftinoBridge\Models\BridgeMessage;
use GoftinoBridge\Settings;
use GoftinoBridge\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Admin › گفتینو و ربات‌ها (super-admin): the Goftino key and the Telegram/Bale bot tokens of packages/goftino-bridge.
 * Stored encrypted, never sent back in full. Saving a token connects that bot's webhook to this site.
 */
class GoftinoApiController extends Controller
{
    private const LABELS = ['telegram' => 'تلگرام', 'bale' => 'بله'];

    public function __construct(private Settings $settings, private Connector $connector)
    {
    }

    public function index(): JsonResponse
    {
        $this->settings->ensureSecret();
        return response()->json($this->state());
    }

    /**
     * {goftino_key?, telegram_token?, bale_token?, remove?: [name], take_over?: [platform]}. An empty value keeps the saved one;
     * `remove` deletes it. Every value is tried first and nothing is saved when one is wrong. A bot connected to another site
     * answers {taken: [...]} and waits for take_over.
     */
    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'goftino_key' => 'nullable|string|max:200',
            'telegram_token' => 'nullable|string|max:200',
            'bale_token' => 'nullable|string|max:200',
            'remove' => 'array',
            'remove.*' => 'in:goftino_key,telegram_token,bale_token',
            'take_over' => 'array',
            'take_over.*' => 'in:telegram,bale',
        ], ['*.max' => 'این مقدار بیش از اندازه بلند است.']);
        $this->settings->ensureSecret();

        $errors = [];
        $key = trim((string) ($data['goftino_key'] ?? ''));
        if ($key !== '') {
            try {
                (new GoftinoClient($key))->panel();
            } catch (BridgeException $e) {
                $errors['goftino_key'] = in_array($e->status, [400, 401, 403], true) ? 'گفتینو این کلید را نپذیرفت.' : 'گفتینو پاسخ نداد. کمی بعد دوباره تلاش کنید.';
            }
        }

        $bots = [];
        foreach (Settings::PLATFORMS as $platform) {
            $token = trim((string) ($data["{$platform}_token"] ?? ''));
            if ($token === '') {
                continue;
            }
            try {
                $bots[$platform] = $this->look($platform, $token) + ['token' => $token];
            } catch (ValidationException $e) {
                $errors["{$platform}_token"] = $e->validator->errors()->first();
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if ($taken = $this->taken($bots, $data['take_over'] ?? [])) {
            return response()->json(['success' => null, 'taken' => $taken]);
        }

        $remove = $data['remove'] ?? [];
        if ($key !== '') {
            $this->settings->save(['goftino_key' => $key]);
        } elseif (in_array('goftino_key', $remove, true)) {
            $this->settings->save(['goftino_key' => null]);
        }
        foreach (Settings::PLATFORMS as $platform) {
            $old = $this->settings->token($platform);
            if (isset($bots[$platform])) {
                $token = $bots[$platform]['token'];
                try {
                    $this->connector->connect($platform, $token, $bots[$platform]['username']);
                } catch (BridgeException $e) {
                    $errors["{$platform}_token"] = $this->reason($platform, $e);
                    continue;
                }
                $this->settings->save(["{$platform}_token" => $token]);
            } elseif (in_array("{$platform}_token", $remove, true)) {
                $this->settings->save(["{$platform}_token" => null, "{$platform}_connected" => null]);
            }
            if ($old && $old !== $this->settings->token($platform)) {
                $this->connector->disconnect($platform, $old);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $names = implode(' و ', array_map(fn ($p) => self::LABELS[$p], array_keys($bots)));
        return response()->json(['success' => 'تنظیمات ذخیره شد.' . ($names ? " ربات $names وصل شد." : '')] + $this->state());
    }

    /** Sets the webhook again with the token in use: after an address change, or for a token from .env. */
    public function connect(Request $request, string $platform): JsonResponse
    {
        $this->settings->ensureSecret();
        $field = "{$platform}_token";
        $token = $this->settings->token($platform);
        if (!$token) {
            throw ValidationException::withMessages([$field => 'اول توکن ربات را وارد و ذخیره کنید.']);
        }
        $bot = $this->look($platform, $token);
        if ($taken = $this->taken([$platform => $bot], $request->boolean('take_over') ? [$platform] : [])) {
            return response()->json(['success' => null, 'taken' => $taken]);
        }
        try {
            $this->connector->connect($platform, $token, $bot['username']);
        } catch (BridgeException $e) {
            throw ValidationException::withMessages([$field => $this->reason($platform, $e)]);
        }
        return response()->json(['success' => 'ربات ' . self::LABELS[$platform] . ' وصل شد.'] + $this->state());
    }

    private function look(string $platform, string $token): array
    {
        $field = "{$platform}_token";
        if (!preg_match('/^\d+:[\w-]{20,}$/', $token)) {
            throw ValidationException::withMessages([$field => 'توکن درست نیست. آن را کامل از BotFather کپی کنید.']);
        }
        if (!str_starts_with(Webhooks::url(''), 'https://')) {
            throw ValidationException::withMessages([$field => 'آدرس این سایت https نیست (APP_URL)؛ ربات فقط به آدرس https وصل می‌شود.']);
        }
        try {
            return $this->connector->look($platform, $token);
        } catch (BridgeException $e) {
            throw ValidationException::withMessages([$field => $this->reason($platform, $e)]);
        }
    }

    private function taken(array $bots, array $allowed): array
    {
        return collect($bots)->filter(fn ($b, $p) => $b['takenBy'] && !in_array($p, $allowed, true))
            ->map(fn ($b, $p) => ['platform' => $p, 'username' => $b['username'], 'host' => $b['takenBy']])->values()->all();
    }

    private function reason(string $platform, BridgeException $e): string
    {
        $label = self::LABELS[$platform];
        return match (true) {
            in_array($e->status, [401, 404], true) => "$label این توکن را نمی‌شناسد. آن را دوباره از BotFather کپی کنید.",
            $e->status === null => "سرور به $label وصل نشد. کمی بعد دوباره تلاش کنید.",
            default => "$label درخواست را نپذیرفت (خطای $e->status). کمی بعد دوباره تلاش کنید.",
        };
    }

    private function state(): array
    {
        $mask = fn (?string $value) => $value ? '••••' . mb_substr($value, -4) : null;
        return [
            'goftino' => ['key' => $mask($this->settings->goftinoKey()), 'source' => $this->settings->source('goftino_key'), 'webhook' => Webhooks::goftinoUrl()],
            'bots' => array_map(function ($platform) use ($mask) {
                $connected = $this->settings->connected($platform);
                return [
                    'platform' => $platform,
                    'label' => self::LABELS[$platform],
                    'token' => $mask($this->settings->token($platform)),
                    'source' => $this->settings->source("{$platform}_token"),
                    'connected' => (bool) $connected,
                    'username' => $connected['username'] ?? null,
                    'connectedAt' => $connected['at'] ?? null,
                ];
            }, Settings::PLATFORMS),
            'messages' => [
                'sent' => BridgeMessage::where('status', 'sent')->where('created_at', '>=', now()->subDays(7))->count(),
                'pending' => BridgeMessage::where('status', 'pending')->count(),
                'failed' => BridgeMessage::where('status', 'failed')->where('created_at', '>=', now()->subDays(7))->count(),
            ],
        ];
    }
}
