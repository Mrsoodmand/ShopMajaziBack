<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * External payment gateway (config/external_gateway.php): other websites open payments through this site with an API
 * key, customers pay at ZarinPal or Zibal, and each site sees its own payments at /gateway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_sites', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            // Customers are only ever sent back to this domain or its subdomains.
            $table->string('domain', 190);
            $table->string('gateway', 30)->default('zarinpal');
            $table->string('username', 100)->unique();
            $table->string('password');
            // SHA-256 of the API key. The key itself is shown once and never stored.
            $table->char('api_key_hash', 64)->unique();
            $table->boolean('active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('gateway_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('gateway_site_id')->constrained()->restrictOnDelete();
            $table->string('gateway', 30);
            $table->unsignedBigInteger('amount'); // rial
            // 0 not verified, 1 verified, 2 verified and reported to the site, -1 failed
            $table->tinyInteger('status')->default(0);
            $table->string('order_id', 100);
            $table->string('user_id', 100)->nullable();
            $table->string('description', 250)->nullable();
            $table->string('callback', 500);
            $table->string('track_id', 100)->nullable()->index();
            $table->string('payment_url', 500)->nullable();
            $table->string('ref', 100)->nullable();
            $table->string('card', 50)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['gateway_site_id', 'created_at']);
            $table->index(['gateway_site_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_payments');
        Schema::dropIfExists('gateway_sites');
    }
};
