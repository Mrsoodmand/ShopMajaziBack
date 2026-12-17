<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;

/** External gateway panel (/gateway): disabling a site or changing its password ends its open panel sessions. */
class GatewayPanel
{
    public const SESSION_KEY = 'gateway_password_fingerprint';

    public static function fingerprint($site): string
    {
        return hash('sha256', $site->password);
    }

    public function handle($request, Closure $next)
    {
        $site = Auth::guard('gateway')->user();

        if (!$site || !$site->active || !hash_equals(self::fingerprint($site), (string) session(self::SESSION_KEY))) {
            Auth::guard('gateway')->logout();

            return redirect()->route('gateway.login');
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
