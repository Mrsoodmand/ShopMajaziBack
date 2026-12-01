<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The /accounts categories, in the admin's order (admin › اکانت‌های خارجی › دسته‌بندی‌ها). The storefront shows one
 * shelf per category. A product keeps the slug in products.detail.category; an empty or unknown slug (e.g. after its
 * category was removed) means «سایر» (OTHER), which is built in: it can be renamed but not removed.
 */
class AccountCategories
{
    public const OTHER = 'other';

    // Icons the admin can pick; the storefront maps each to its own drawing (Front design/subs/parts.tsx catIcon).
    public const ICONS = [
        'ai' => 'هوش مصنوعی', 'video' => 'ویدیو', 'music' => 'موسیقی', 'design' => 'طراحی', 'work' => 'کار و بهره‌وری',
        'trading' => 'ترید', 'chat' => 'پیام‌رسان', 'cloud' => 'سرور و ابر', 'code' => 'برنامه‌نویسی', 'game' => 'بازی',
        'education' => 'آموزش', 'shopping' => 'خرید', 'security' => 'امنیت و VPN', 'other' => 'سایر',
    ];

    private static ?array $all = null;

    /** Every category, first to last: [{slug, name, name_en, icon, description, sort}]. «سایر» is always there. */
    public static function all(): array
    {
        if (self::$all === null) {
            $rows = DB::table('account_categories')->orderBy('sort')->orderBy('id')->get()
                ->map(fn ($c) => ['slug' => $c->slug, 'name' => $c->name, 'name_en' => $c->name_en, 'icon' => $c->icon, 'description' => $c->description, 'sort' => (int) $c->sort])
                ->all();
            if (!collect($rows)->contains('slug', self::OTHER)) {
                $rows[] = ['slug' => self::OTHER, 'name' => 'سایر', 'name_en' => 'More', 'icon' => 'other', 'description' => null, 'sort' => PHP_INT_MAX];
            }
            self::$all = $rows;
        }
        return self::$all;
    }

    public static function flush(): void
    {
        self::$all = null;
    }

    public static function slugs(): array
    {
        return array_column(self::all(), 'slug');
    }

    /** A product's category slug: its own when that category exists, else «سایر». */
    public static function of(?string $slug): string
    {
        return $slug && in_array($slug, self::slugs(), true) ? $slug : self::OTHER;
    }

    /**
     * Saves the admin's list in its order. Rows with a slug update that category, rows without one are added, and a
     * category left out is removed: its products lose their category, so they show under «سایر».
     * @param array<int, array{slug?: ?string, name: string, icon: string, description?: ?string}> $rows
     */
    public static function save(array $rows): void
    {
        DB::transaction(function () use ($rows) {
            $now = now();
            $kept = [];
            foreach (array_values($rows) as $i => $row) {
                $slug = (string) ($row['slug'] ?? '');
                $data = ['name' => trim($row['name']), 'icon' => $row['icon'], 'description' => trim((string) ($row['description'] ?? '')) ?: null, 'sort' => $i + 1, 'updated_at' => $now];
                if ($slug !== '' && DB::table('account_categories')->where('slug', $slug)->exists()) {
                    DB::table('account_categories')->where('slug', $slug)->update($data);
                } else {
                    do { $slug = 'c' . Str::lower(Str::random(7)); } while (DB::table('account_categories')->where('slug', $slug)->exists());
                    DB::table('account_categories')->insert($data + ['slug' => $slug, 'created_at' => $now]);
                }
                $kept[] = $slug;
            }
            if (!in_array(self::OTHER, $kept, true)) {
                // The builtin row can't be removed; put it back last.
                DB::table('account_categories')->updateOrInsert(['slug' => self::OTHER], ['name' => 'سایر', 'icon' => 'other', 'sort' => count($kept) + 1, 'updated_at' => $now]);
                $kept[] = self::OTHER;
            }
            $gone = DB::table('account_categories')->whereNotIn('slug', $kept)->pluck('slug')->all();
            if ($gone) {
                DB::table('account_categories')->whereIn('slug', $gone)->delete();
                self::clearProducts($gone);
            }
        });
        self::flush();
    }

    /** Products in removed categories lose their category (they show under «سایر»). */
    private static function clearProducts(array $slugs): void
    {
        Product::where('type', 'accounts')->get(['id', 'detail'])->each(function (Product $p) use ($slugs) {
            $d = json_decode((string) $p->detail, true);
            if (is_array($d) && in_array($d['category'] ?? null, $slugs, true)) {
                $d['category'] = null;
                Product::where('id', $p->id)->update(['detail' => json_encode($d, JSON_UNESCAPED_UNICODE)]);
            }
        });
    }

    /** How many products of type accounts each category has (admin list). */
    public static function counts(): array
    {
        $n = [];
        foreach (Product::where('type', 'accounts')->get(['detail']) as $p) {
            $d = json_decode((string) $p->detail, true);
            $slug = self::of(is_array($d) ? ($d['category'] ?? null) : null);
            $n[$slug] = ($n[$slug] ?? 0) + 1;
        }
        return $n;
    }
}
