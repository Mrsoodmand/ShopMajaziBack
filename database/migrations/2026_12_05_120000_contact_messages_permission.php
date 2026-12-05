<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Admin › پیام‌های تماس با ما (Admin\ContactMessageApiController): one permission to read and manage the /contact-us
 * messages, in the same permission group as the comment permissions. contact_us.status: null/0 unread, 1 read —
 * every existing message starts unread.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('permissions')->where('name', 'contact-messages')->where('guard_name', 'admin')->exists()) {
            $now = now();
            DB::table('permissions')->insert([
                'name' => 'contact-messages',
                'faName' => 'پیام‌های تماس با ما',
                'category_id' => DB::table('permissions')->where('name', 'comments-list')->value('category_id'),
                'guard_name' => 'admin',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        app()['cache']->forget('spatie.permission.cache');
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', 'contact-messages')->where('guard_name', 'admin')->value('id');
        if ($id) {
            DB::table('role_has_permissions')->where('permission_id', $id)->delete();
            DB::table('model_has_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
        app()['cache']->forget('spatie.permission.cache');
    }
};
