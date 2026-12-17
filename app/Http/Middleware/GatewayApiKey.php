<?php

namespace App\Http\Middleware;

use App\Models\GatewaySite;
use Closure;

/** External gateway: `Authorization: Bearer <api key>` identifies the site on every API call (routes/gateway_api.php). */
class GatewayApiKey
{
    public function handle($request, Closure $next)
    {
        $site = GatewaySite::findByApiKey($request->bearerToken());

        if (!$site) {
            return response()->json(['status' => -1, 'message' => 'کلید API نامعتبر است.'], 401);
        }

        $request->attributes->set('gateway_site', $site);

        return $next($request);
    }
}
