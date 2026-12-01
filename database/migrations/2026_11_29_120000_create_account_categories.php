<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The /accounts categories (App\Services\AccountCategories), managed in admin › اکانت‌های خارجی › دسته‌بندی‌ها.
 * A product keeps the slug in products.detail.category. Seeded with the list the code had, under the same slugs, so
 * no product changes category. «other» (سایر) is built in: products with no or an unknown category show under it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name');
            $table->string('name_en')->nullable();
            $table->string('icon', 30)->default('other');
            $table->string('description')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        $now = now();
        $rows = [
            ['ai', 'ابزارهای هوش مصنوعی', 'AI tools', 'ai'],
            ['video', 'ویدیو', 'Video', 'video'],
            ['music', 'موسیقی', 'Music', 'music'],
            ['design', 'طراحی', 'Design', 'design'],
            ['work', 'بهره‌وری', 'Productivity', 'work'],
            ['trading', 'ترید', 'Trading', 'trading'],
            ['social', 'شبکه‌های اجتماعی', 'Social apps', 'chat'],
            ['other', 'سایر', 'More', 'other'],
        ];
        DB::table('account_categories')->insert(array_map(fn ($r, $i) => [
            'slug' => $r[0], 'name' => $r[1], 'name_en' => $r[2], 'icon' => $r[3], 'sort' => $i + 1, 'created_at' => $now, 'updated_at' => $now,
        ], $rows, array_keys($rows)));
    }

    public function down(): void
    {
        Schema::dropIfExists('account_categories');
    }
};
