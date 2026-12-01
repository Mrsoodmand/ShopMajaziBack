<?php

namespace Tests\Feature\Admin;

use App\Services\AccountCategories;
use Illuminate\Support\Facades\DB;

/**
 * admin › اکانت‌های خارجی › دسته‌بندی‌ها (App\Services\AccountCategories): the /accounts shelves. The list is saved
 * whole and in order; a removed category's accounts show under «سایر», which can't be removed.
 */
class AccountCategoriesApiTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AccountCategories::flush();
    }

    private function product(string $category): int
    {
        return DB::table('products')->insertGetId([
            'type' => 'accounts', 'status' => 1, 'slug' => 'p-' . uniqid(), 'price' => '0', 'faName' => 'اکانت',
            'detail' => json_encode(['name' => 'اکانت', 'type' => '1', 'category' => $category], JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function categoryOf(int $id): ?string
    {
        return json_decode(DB::table('products')->where('id', $id)->value('detail'), true)['category'] ?? null;
    }

    public function test_the_admin_adds_reorders_and_removes_categories(): void
    {
        $this->actingAsAdmin();
        $music = $this->product('music');
        $ai = $this->product('ai');

        $list = $this->getJson('/admin/api/account-categories')->assertOk()->json('categories');
        $this->assertSame('ai', $list[0]['slug']);
        $this->assertSame(1, collect($list)->firstWhere('slug', 'music')['count']);

        // Server first, music removed, «سایر» left out (it comes back last).
        $this->postJson('/admin/api/account-categories', ['categories' => [
            ['slug' => null, 'name' => 'سرور و هاست', 'icon' => 'cloud', 'description' => 'سرور مجازی و هاست'],
            ['slug' => 'ai', 'name' => 'هوش مصنوعی', 'icon' => 'ai', 'description' => ''],
        ]])->assertOk();

        $slugs = DB::table('account_categories')->orderBy('sort')->pluck('slug')->all();
        $this->assertSame(['ai', 'other'], array_slice($slugs, 1));
        $this->assertSame('سرور و هاست', DB::table('account_categories')->where('slug', $slugs[0])->value('name'));
        $this->assertNull($this->categoryOf($music));
        $this->assertSame('ai', $this->categoryOf($ai));

        // The storefront lists them in that order; the music account now sits under «سایر».
        $res = $this->getJson('/api/v1/storefront/accounts')->assertOk();
        $this->assertSame([$slugs[0], 'ai', 'other'], collect($res->json('data.categories'))->pluck('id')->all());
        $this->assertSame('other', AccountCategories::of($this->categoryOf($music))); // what AccountOrders::product shows
    }

    public function test_names_and_icons_are_checked(): void
    {
        $this->actingAsAdmin();
        $this->postJson('/admin/api/account-categories', ['categories' => [['name' => '', 'icon' => 'nope']]])
            ->assertStatus(422)->assertJsonValidationErrors(['categories.0.name', 'categories.0.icon']);
        $this->postJson('/admin/api/account-categories', ['categories' => [['name' => 'ویدیو', 'icon' => 'video'], ['name' => 'ویدیو', 'icon' => 'music']]])
            ->assertStatus(422);
    }
}
