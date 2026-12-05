<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/*
 * Usage limits for the shopping assistant (config/chatbot.php › limits), kept in the cache and reset each day
 * (Tehran time):
 *   per chat         visitor messages in one conversation (counted from the history the site sends)
 *   per visitor/day  per browser id (random, kept by the widget)
 *   per IP/day       per address, high because mobile users share addresses
 *   daily budget     the whole site's spend in USD; past it the assistant rests until tomorrow
 * A message is counted only after it was answered, so an error doesn't use up a visitor's messages.
 */
class ChatLimits
{
    /** Why a message can't be sent, or null when it can: chat | visitor | ip | budget. */
    public function blocked(string $visitor, string $ip, int $chatMessages): ?string
    {
        $l = config('chatbot.limits');
        return match (true) {
            $this->spent() >= (float)$l['daily_budget_usd'] => 'budget',
            $chatMessages > (int)$l['per_chat'] => 'chat',
            $this->count('v', $visitor) >= (int)$l['per_visitor_day'] => 'visitor',
            $this->count('ip', $ip) >= (int)$l['per_ip_day'] => 'ip',
            default => null,
        };
    }

    /** Counts one answered message and its cost. */
    public function record(string $visitor, string $ip, float $usd): void
    {
        $this->bump('v', $visitor);
        $this->bump('ip', $ip);
        $key = $this->key('usd', 'site');
        Cache::add($key, 0, $this->ttl());
        // Stored in micro-dollars so increment() stays an integer.
        Cache::increment($key, (int)round($usd * 1_000_000));
    }

    /** Messages this visitor can still send: the smaller of what's left in the chat and today. */
    public function remaining(string $visitor, int $chatMessages): int
    {
        $l = config('chatbot.limits');
        return max(0, min((int)$l['per_chat'] - $chatMessages, (int)$l['per_visitor_day'] - $this->count('v', $visitor)));
    }

    public function spent(): float
    {
        return ((int)Cache::get($this->key('usd', 'site'), 0)) / 1_000_000;
    }

    /** USD for one reply's token usage on the configured model (unknown model: priced like Opus, to stay safe). */
    public static function cost(array $usage): float
    {
        [$in, $out] = config('chatbot.prices.' . config('chatbot.model')) ?? [4.00, 20.00];
        return (($usage['in'] ?? 0) * $in + ($usage['cache'] ?? 0) * $in * 0.1 + ($usage['cache_write'] ?? 0) * $in * 1.25
            + ($usage['out'] ?? 0) * $out) / 1_000_000;
    }

    private function count(string $kind, string $id): int
    {
        return (int)Cache::get($this->key($kind, $id), 0);
    }

    private function bump(string $kind, string $id): void
    {
        $key = $this->key($kind, $id);
        Cache::add($key, 0, $this->ttl());
        Cache::increment($key);
    }

    private function key(string $kind, string $id): string
    {
        return 'chatbot.limit.' . Carbon::now('Asia/Tehran')->format('Ymd') . ".$kind." . sha1($id);
    }

    private function ttl(): Carbon
    {
        return Carbon::now('Asia/Tehran')->endOfDay()->addHour();
    }
}
