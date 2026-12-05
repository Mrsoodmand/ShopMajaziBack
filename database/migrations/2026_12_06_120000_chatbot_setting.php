<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * settings › chatbot: the admin's on/off switch for the storefront shopping assistant (App\Services\Chatbot\ChatSwitch,
 * admin › دستیار هوشمند). Starts off: the assistant stays hidden until an admin turns it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::table('settings')->where('name', 'chatbot')->exists()) {
            $now = now();
            DB::table('settings')->insert(['name' => 'chatbot', 'key' => json_encode(['enabled' => false]), 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('name', 'chatbot')->delete();
    }
};
