<?php

namespace GoftinoBridge;

use GoftinoBridge\Models\BridgeSetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The key and tokens: what the admin saved (one encrypted row), else .env. Bound per request, so a webhook reads the
 * row once.
 */
class Settings
{
    public const PLATFORMS = ['telegram', 'bale'];

    private ?array $saved = null;

    public function goftinoKey(): ?string
    {
        return $this->saved('goftino_key') ?: (config('goftino-bridge.goftino.key') ?: null);
    }

    public function token(string $platform): ?string
    {
        return $this->saved("{$platform}_token") ?: (config("goftino-bridge.bots.$platform.token") ?: null);
    }

    /** Where a value comes from: panel | env | null. $name: goftino_key, telegram_token, bale_token. */
    public function source(string $name): ?string
    {
        if ($this->saved($name)) {
            return 'panel';
        }
        return ($name === 'goftino_key' ? $this->goftinoKey() : $this->token(Str::before($name, '_'))) ? 'env' : null;
    }

    public function secret(): string
    {
        return (string) (config('goftino-bridge.secret') ?: $this->saved('secret'));
    }

    /** The webhook addresses need a secret; made here the first time when .env has none. */
    public function ensureSecret(): void
    {
        if ($this->secret() === '') {
            $this->save(['secret' => bin2hex(random_bytes(32))]);
        }
    }

    /** Remembers that this bot sends its messages here. */
    public function markConnected(string $platform, string $token, string $username): void
    {
        $this->save(["{$platform}_connected" => ['token' => hash('sha256', $token), 'url' => Webhooks::botUrl($platform), 'username' => $username, 'at' => now()->toIso8601String()]]);
    }

    /** @return array{username: string, at: string}|null null when the token or the address changed since */
    public function connected(string $platform): ?array
    {
        $was = $this->saved("{$platform}_connected");
        $token = $this->token($platform);
        return is_array($was) && $token && hash_equals($was['token'], hash('sha256', $token)) && $was['url'] === Webhooks::botUrl($platform) ? $was : null;
    }

    /** null removes a value. */
    public function save(array $values): void
    {
        $all = array_filter(array_merge($this->all(), $values), fn ($v) => $v !== null && $v !== '');
        BridgeSetting::query()->updateOrCreate(['id' => 1], ['data' => Crypt::encryptString(json_encode($all))]);
        $this->saved = $all;
    }

    private function saved(string $name): mixed
    {
        return $this->all()[$name] ?? null;
    }

    private function all(): array
    {
        if ($this->saved === null) {
            $data = BridgeSetting::query()->whereKey(1)->value('data');
            try {
                $this->saved = $data ? (array) json_decode(Crypt::decryptString($data), true) : [];
            } catch (DecryptException) { // APP_KEY changed: the admin has to enter them again
                Log::error('goftino-bridge: saved settings cannot be read (APP_KEY changed?), using .env');
                $this->saved = [];
            }
        }
        return $this->saved;
    }
}
