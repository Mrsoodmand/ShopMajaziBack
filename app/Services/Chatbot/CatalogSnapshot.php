<?php

namespace App\Services\Chatbot;

use App\Http\Controllers\Api\StorefrontController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/*
 * What the shopping assistant can sell, as one flat, searchable list.
 *
 * Built from the same storefront endpoints the Next.js site reads (StorefrontController), so names, prices in toman,
 * hidden products and switched-off services match the site exactly. Cached for config('chatbot.catalog_ttl') seconds.
 * Virtual numbers are too many to list (app × country × server), so only the apps and countries are kept here and
 * their live offers are looked up per question (numberOffers()).
 *
 * An item: id (kind:key), kind, name, name_en, group, group_en, price (toman, the lowest "from" price or null when the
 * buyer chooses the amount), url (site path), popular, terms (normalised search text).
 */
class CatalogSnapshot
{
    private const CACHE_KEY = 'chatbot.catalog.v2';

    /*
     * Topics a visitor can pick before chatting (optional). An item belongs to a topic by its kind, or by id for the
     * few that sit in two (Telegram Premium is a subscription and a Telegram product).
     */
    public const CATEGORIES = [
        'virtual_number' => ['name' => 'شماره مجازی', 'name_en' => 'Virtual numbers', 'kinds' => ['virtual_number']],
        'social' => ['name' => 'خدمات اینستاگرام و تلگرام', 'name_en' => 'Social media services', 'kinds' => ['social_service']],
        'subscriptions' => ['name' => 'اشتراک‌ها و اکانت‌ها', 'name_en' => 'Subscriptions & accounts', 'kinds' => ['subscription', 'verification']],
        'apple_id' => ['name' => 'اپل آیدی', 'name_en' => 'Apple ID', 'kinds' => ['apple_id']],
        'telegram' => ['name' => 'استارز و پرمیوم تلگرام', 'name_en' => 'Telegram Stars & Premium', 'kinds' => ['telegram'], 'ids' => ['acc:telegram-premium']],
        'google_voice' => ['name' => 'گوگل ویس', 'name_en' => 'Google Voice', 'kinds' => ['google_voice']],
    ];

    // Everyday words people type, mapped to the words in product names. Both directions are searched.
    private const ALIASES = [
        'تلگرام' => 'telegram', 'واتساپ' => 'whatsapp', 'واتس اپ' => 'whatsapp', 'واتس' => 'whatsapp', 'اینستاگرام' => 'instagram',
        'اینستا' => 'instagram', 'تیک تاک' => 'tiktok', 'یوتیوب' => 'youtube', 'توییتر' => 'twitter', 'توئیتر' => 'twitter', 'ایکس' => 'twitter',
        'فیسبوک' => 'facebook', 'گوگل' => 'google', 'جیمیل' => 'gmail', 'اپل' => 'apple', 'آیفون' => 'apple', 'اسپاتیفای' => 'spotify',
        'چت جی پی تی' => 'chatgpt', 'چت جیپیتی' => 'chatgpt', 'جی پی تی' => 'gpt', 'اوپن ای آی' => 'openai', 'کلاد' => 'claude', 'کرسر' => 'cursor',
        'کرسور' => 'cursor', 'گروک' => 'grok', 'فیگما' => 'figma', 'کپ کات' => 'capcut', 'کلینگ' => 'kling', 'جمینای' => 'gemini',
        'فالوور' => 'follower', 'فالور' => 'follower', 'لایک' => 'like', 'ویو' => 'view', 'بازدید' => 'view', 'ممبر' => 'member', 'عضو' => 'member',
        'استارز' => 'stars', 'استار' => 'stars', 'پرمیوم' => 'premium', 'پریمیوم' => 'premium', 'اشتراک' => 'subscription', 'اکانت' => 'account',
        'شماره مجازی' => 'virtual number', 'شماره' => 'number', 'گوگل ویس' => 'google voice', 'وریفای' => 'verify', 'احراز هویت' => 'verify',
    ];

    public function __construct(private StorefrontController $Storefront)
    {
    }

    /** @return list<array<string,mixed>> */
    public function items(): array
    {
        return $this->snapshot()['items'];
    }

    /** @return array{items: list<array<string,mixed>>, apps: list<array<string,mixed>>, countries: list<array<string,mixed>>} */
    public function snapshot(): array
    {
        return Cache::remember(self::CACHE_KEY, (int)config('chatbot.catalog_ttl', 600), fn() => $this->build());
    }

    /**
     * The topics that have something to sell right now, for the chat's start buttons.
     *
     * @return list<array{id: string, name: string, name_en: string}>
     */
    public function categories(): array
    {
        $used = array_unique(array_merge(...array_map(fn($i) => $i['cats'], $this->items() ?: [['cats' => []]])));
        return array_values(array_map(fn($id) => ['id' => $id, 'name' => self::CATEGORIES[$id]['name'], 'name_en' => self::CATEGORIES[$id]['name_en']],
            array_values(array_filter(array_keys(self::CATEGORIES), fn($id) => in_array($id, $used, true)))));
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Best matches for free text in Persian, English or both. Every word of the query that matches adds to the score;
     * an item needs at least one match. `kind` narrows to one kind of product.
     *
     * @return list<array<string,mixed>>
     */
    public function search(string $query, ?string $kind = null, int $limit = 8, ?string $category = null): array
    {
        $words = $this->words($query);
        if ($words === []) {
            return [];
        }
        $scored = [];
        foreach ($this->items() as $item) {
            if (($kind && $item['kind'] !== $kind) || ($category && !in_array($category, $item['cats'], true))) {
                continue;
            }
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($item['terms'], ' ' . $w . ' ')) {
                    $score += 3; // whole word
                } elseif (mb_strlen($w) >= 3 && str_contains($item['terms'], $w)) {
                    $score += 1; // part of a word
                }
            }
            if ($score > 0) {
                $scored[] = [$score + ($item['popular'] ? 0.5 : 0), $item];
            }
        }
        usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
        return array_map(fn($row) => $row[1], array_slice($scored, 0, $limit));
    }

    /**
     * Live virtual-number offers for one app, optionally in one country, cheapest first. Returns the matched app and
     * country (null when the text matched none) and up to $limit offers as items.
     *
     * @return array{app: ?array<string,mixed>, country: ?array<string,mixed>, offers: list<array<string,mixed>>}
     */
    public function numberOffers(string $app, ?string $country = null, int $limit = 5): array
    {
        $snap = $this->snapshot();
        $App = $this->bestMatch($snap['apps'], $app);
        $Country = $country ? $this->bestMatch($snap['countries'], $country) : null;
        if (!$App || ($country && !$Country)) {
            return ['app' => $App, 'country' => $Country, 'offers' => []];
        }

        $rows = $this->call('virtualNumberOffers', Request::create('/', 'GET', ['service' => $App['sid']]))['offers'] ?? [];
        $countries = collect($snap['countries'])->keyBy('cid');
        $offers = collect($rows)
            ->filter(fn($o) => !$Country || (int)$o['country_id'] === $Country['cid'])
            ->filter(fn($o) => $countries->has((int)$o['country_id']) && $o['price'] > 0)
            ->sortBy('price')
            ->take($limit)
            ->map(function ($o) use ($App, $countries) {
                $C = $countries[(int)$o['country_id']];
                return [
                    'id' => 'vn:' . $o['id'],
                    'kind' => 'virtual_number',
                    'name' => "شماره مجازی {$App['name']}، {$C['name']}" . ($o['server'] > 1 ? " (سرور {$o['server']})" : ''),
                    'name_en' => "{$App['name_en']} number · {$C['name_en']}" . ($o['server'] > 1 ? " (server {$o['server']})" : ''),
                    'group' => 'شماره مجازی', 'group_en' => 'Virtual number',
                    'price' => (int)$o['price'],
                    'url' => '/virtual-number?app=' . rawurlencode($App['slug']) . '&cc=' . $C['cc'],
                    'popular' => false,
                ];
            })->values()->all();

        return ['app' => $App, 'country' => $Country, 'offers' => $offers];
    }

    /** Lower case, Arabic letters to Persian, no half-spaces or punctuation, aliases appended. */
    public function normalise(string $text): string
    {
        $t = mb_strtolower($text);
        $t = strtr($t, ['ي' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => ' ', 'ـ' => '']);
        $t = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t);
        $t = ' ' . trim(preg_replace('/\s+/u', ' ', $t)) . ' ';
        foreach (self::ALIASES as $fa => $en) {
            $faN = ' ' . strtr($fa, ['آ' => 'ا']) . ' ';
            if (str_contains($t, $faN)) {
                $t .= $en . ' ';
            } elseif (str_contains($t, ' ' . $en . ' ')) {
                $t .= trim($faN) . ' ';
            }
        }
        return $t;
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        $stop = ['می', 'خوام', 'میخوام', 'میخواستم', 'یه', 'یک', 'برای', 'برام', 'با', 'از', 'به', 'که', 'و', 'را', 'رو', 'هست', 'دارید', 'دارین',
            'خرید', 'قیمت', 'ارزان', 'ارزون', 'the', 'a', 'an', 'for', 'i', 'want', 'need', 'buy', 'to', 'of', 'cheap', 'price', 'some', 'me'];
        $words = array_filter(explode(' ', trim($this->normalise($text))), fn($w) => $w !== '' && !in_array($w, $stop, true));
        return array_values(array_unique($words));
    }

    /** The app or country whose names match the text best, or null. */
    private function bestMatch(array $list, string $text): ?array
    {
        $words = $this->words($text);
        $best = null;
        $bestScore = 0;
        foreach ($list as $row) {
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($row['terms'], ' ' . $w . ' ')) {
                    $score += 3;
                } elseif (mb_strlen($w) >= 3 && str_contains($row['terms'], $w)) {
                    $score += 1;
                }
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$row, $score];
            }
        }
        return $best;
    }

    private function build(): array
    {
        $items = [];
        $add = function (array $item) use (&$items) {
            $item['cats'] = array_keys(array_filter(self::CATEGORIES, fn($c) => in_array($item['kind'], $c['kinds'], true) || in_array($item['id'], $c['ids'] ?? [], true)));
            $item['terms'] = $this->normalise(implode(' ', [$item['name'], $item['name_en'] ?? '', $item['group'] ?? '', $item['group_en'] ?? '', $item['extra'] ?? '']));
            unset($item['extra']);
            $items[] = $item;
        };

        // Social media services (/virtual-service/...), grouped by platform.
        foreach ($this->call('virtualServices')['categories'] ?? [] as $cat) {
            foreach ($cat['services'] ?? [] as $s) {
                $cp = $s['count_pricing'] ?? null;
                $from = $cp && ($cp['step'] ?? 0) > 0 ? (int)round($cp['price'] * max(1, $cp['min'] / $cp['step']))
                    : ($this->minPrice($s['plans'] ?? []) ?? ($s['price_per_1000'] ?? null));
                $add([
                    'id' => 'svc:' . $s['id'], 'kind' => 'social_service', 'name' => $s['name'], 'name_en' => $this->clean($s['en_name'] ?? ''),
                    'group' => $cat['name'], 'group_en' => $cat['en_name'] ?? '', 'price' => $from ? (int)$from : null,
                    'url' => $s['url'], 'popular' => false, 'extra' => 'social service',
                ]);
            }
        }

        // Subscriptions and ready accounts (/accounts/{slug}).
        foreach ($this->call('accounts')['accounts'] ?? [] as $a) {
            $add([
                'id' => 'acc:' . $a['slug'], 'kind' => 'subscription', 'name' => $a['name'], 'name_en' => $a['en_name'] ?? '',
                'group' => 'اشتراک و اکانت', 'group_en' => 'Subscriptions', 'price' => $this->minPrice($a['plans'] ?? []),
                'url' => $a['slug'] === 'telegram-premium' ? '/telegram/premium' : '/accounts/' . $a['slug'], 'popular' => (bool)($a['popular'] ?? false),
                'extra' => implode(' ', [$a['tagline'] ?? '', $a['tagline_en'] ?? '', $a['category'] ?? '', implode(' ', array_column($a['plans'] ?? [], 'tier'))]),
            ]);
        }

        // Account verification (/verify/{slug}).
        foreach ($this->call('verifications')['products'] ?? [] as $v) {
            $add([
                'id' => 'ver:' . $v['slug'], 'kind' => 'verification', 'name' => $v['name'], 'name_en' => $v['en_name'] ?? 'Account verification',
                'group' => 'وریفای', 'group_en' => 'Verification', 'price' => $this->minPrice($v['plans'] ?? []),
                'url' => '/verify/' . $v['slug'], 'popular' => (bool)($v['popular'] ?? false), 'extra' => ($v['tagline'] ?? '') . ' verify',
            ]);
        }

        // Apple ID: ready-made and with the buyer's own details.
        $apple = $this->call('appleId');
        if (($apple['stock'] ?? 0) > 0 || isset($apple['custom_price'])) {
            if (($apple['stock'] ?? 0) > 0 && !empty($apple['ready_price'])) {
                $add(['id' => 'apl:ready', 'kind' => 'apple_id', 'name' => 'اپل آیدی آماده', 'name_en' => 'Ready-made Apple ID', 'group' => 'اپل آیدی',
                    'group_en' => 'Apple ID', 'price' => (int)$apple['ready_price'], 'url' => '/apple-id', 'popular' => true, 'extra' => 'apple id iphone']);
            }
            if (!empty($apple['custom_price'])) {
                $add(['id' => 'apl:custom', 'kind' => 'apple_id', 'name' => 'اپل آیدی با مشخصات دلخواه', 'name_en' => 'Apple ID with your own details',
                    'group' => 'اپل آیدی', 'group_en' => 'Apple ID', 'price' => (int)$apple['custom_price'], 'url' => '/apple-id/custom', 'popular' => false, 'extra' => 'apple id iphone custom']);
            }
        }

        // Telegram Stars.
        $stars = $this->call('telegramStars');
        if (!empty($stars['enabled'])) {
            $add(['id' => 'tg:stars', 'kind' => 'telegram', 'name' => 'استارز تلگرام', 'name_en' => 'Telegram Stars', 'group' => 'تلگرام', 'group_en' => 'Telegram',
                'price' => $this->minPrice($stars['plans'] ?? []), 'url' => '/telegram/stars', 'popular' => true, 'extra' => 'stars telegram']);
        }

        // Google Voice (a permanent US number).
        $gv = $this->call('googleVoice');
        if (empty($gv['disabled']) && empty($gv['unavailable']) && !empty($gv['numbers'])) {
            $add(['id' => 'gv:number', 'kind' => 'google_voice', 'name' => 'گوگل ویس، شماره دائمی آمریکا', 'name_en' => 'Google Voice permanent US number',
                'group' => 'گوگل ویس', 'group_en' => 'Google Voice', 'price' => $this->minPrice($gv['numbers']), 'url' => '/google-voice', 'popular' => false,
                'extra' => 'google voice usa america permanent number']);
        }

        // Virtual numbers: the landing page as an item, plus apps and countries for numberOffers().
        $vn = $this->call('virtualNumbers');
        $apps = collect($vn['services'] ?? [])->map(function ($s) {
            $parts = array_map('trim', preg_split('/\s+-\s+/u', $s['name']));
            $fa = trim(preg_replace('/^(شمار(ه)? مجازی|خرید|سایت)\s+/u', '', implode(' - ', array_filter($parts, fn($p) => preg_match('/\p{Arabic}/u', $p)))));
            $en = implode(' / ', array_filter($parts, fn($p) => !preg_match('/\p{Arabic}/u', $p)));
            $slug = strtolower(preg_replace('/\.svg$/i', '', basename((string)$s['image']))) ?: 's' . $s['id'];
            $en = $en !== '' ? ucwords($en) : ucwords(str_replace('-', ' ', $slug));
            return ['sid' => (int)$s['id'], 'slug' => $slug, 'name' => $fa !== '' ? $fa : $en, 'name_en' => $en, 'price' => (int)$s['min_price'],
                'terms' => $this->normalise("$fa $en $slug")];
        })->values()->all();
        $countries = collect($vn['countries'] ?? [])->map(function ($c) {
            $flag = strtolower(preg_replace('/\.svg$/i', '', basename((string)$c['image'])));
            $cc = strtoupper(explode('-', $flag)[0] ?: 'c' . $c['id']);
            $fa = trim(preg_replace('/^کشور\s+/u', '', $c['name']));
            $en = $flag === 'gb-eng' ? 'United Kingdom' : (class_exists(\Locale::class) ? (\Locale::getDisplayRegion('und-' . $cc, 'en') ?: $cc) : $cc);
            $extra = ['US' => 'usa america امریکا', 'GB' => 'uk england britain انگلیس', 'DE' => 'germany', 'AE' => 'uae emirates امارات'][$cc] ?? '';
            return ['cid' => (int)$c['id'], 'cc' => $cc, 'name' => $fa, 'name_en' => $en, 'price' => (int)$c['min_price'],
                'terms' => $this->normalise("$fa $en $cc $extra")];
        })->values()->all();
        if ($apps) {
            $add(['id' => 'vn:landing', 'kind' => 'virtual_number', 'name' => 'شماره مجازی', 'name_en' => 'Virtual number', 'group' => 'شماره مجازی',
                'group_en' => 'Virtual number', 'price' => min(array_column($apps, 'price')) ?: null, 'url' => '/virtual-number', 'popular' => true,
                'extra' => 'virtual number sms otp ' . implode(' ', array_column($apps, 'name_en'))]);
        }

        return ['items' => $items, 'apps' => $apps, 'countries' => $countries];
    }

    /** One storefront endpoint's `data`, called in-process (same pricing code as the site). */
    private function call(string $method, ?Request $request = null): array
    {
        try {
            $params = $request ? ['request' => $request] : [];
            $response = app()->call([$this->Storefront, $method], $params);
            return $response->getData(true)['data'] ?? [];
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    private function minPrice(array $rows): ?int
    {
        $prices = array_filter(array_map(fn($r) => (int)($r['price'] ?? 0), $rows));
        return $prices ? min($prices) : null;
    }

    private function clean(string $s): string
    {
        return trim(preg_replace('/^buy\s+/i', '', $s));
    }
}
