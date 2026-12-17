<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * External gateway: a website that takes payments through us (config/external_gateway.php). Its API key opens
 * payments; its username and password open its panel at /gateway. The admin makes it in admin › سایت‌های درگاه.
 */
class GatewaySite extends Authenticatable
{
    protected $fillable = ['name', 'domain', 'gateway', 'username'];

    protected $hidden = ['password', 'api_key_hash'];

    protected $casts = ['active' => 'boolean', 'last_login_at' => 'datetime'];

    public function payments()
    {
        return $this->hasMany(GatewayPayment::class);
    }

    public static function findByApiKey(?string $key): ?self
    {
        return $key ? static::where('api_key_hash', hash('sha256', $key))->where('active', true)->first() : null;
    }

    /** Sets a new key and returns it. Save the model, show the key once, then forget it. */
    public function newApiKey(): string
    {
        $key = Str::random(48);
        $this->api_key_hash = hash('sha256', $key);

        return $key;
    }

    public function ownsUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $domain = strtolower($this->domain);

        return $host === $domain || str_ends_with($host, '.' . $domain);
    }

    /** There is no "remember me", so no token column either. */
    public function getRememberTokenName()
    {
        return '';
    }
}
