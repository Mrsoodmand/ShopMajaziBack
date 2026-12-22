<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per customer per bot, tied to their Goftino chat.
        Schema::create('goftino_bridge_chats', function (Blueprint $table) {
            $table->charset = 'utf8mb4'; // names and messages hold emoji
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->string('platform', 10);                      // telegram | bale
            $table->string('bot_chat_id', 32);
            $table->string('goftino_chat_id', 80)->nullable()->index();
            $table->string('goftino_user_id', 80)->nullable();
            $table->string('name', 190)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('phone', 20)->nullable();
            $table->timestamp('profile_synced_at')->nullable();  // null: name/phone still to be sent to Goftino
            $table->timestamps();
            $table->unique(['platform', 'bot_chat_id']);
        });

        // Every relayed message: stops duplicates and holds the ones still to be sent.
        Schema::create('goftino_bridge_messages', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->id();
            $table->unsignedBigInteger('chat_id');
            $table->string('direction', 3);                      // in: customer → Goftino, out: operator → customer
            $table->string('external_key', 150)->unique();
            $table->longText('payload');
            $table->string('file_token', 40)->nullable()->unique();
            $table->string('status', 10)->default('pending');    // pending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();
            $table->index(['chat_id', 'direction', 'status']);
            $table->index(['status', 'next_attempt_at']);
        });

        // One row: the key and tokens saved in the admin, encrypted (GoftinoBridge\Settings).
        Schema::create('goftino_bridge_settings', function (Blueprint $table) {
            $table->id();
            $table->text('data');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goftino_bridge_settings');
        Schema::dropIfExists('goftino_bridge_messages');
        Schema::dropIfExists('goftino_bridge_chats');
    }
};
