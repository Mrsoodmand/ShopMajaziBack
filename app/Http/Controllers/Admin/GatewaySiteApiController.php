<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GatewaySite;
use App\Services\ExternalGateway\BankGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

/**
 * Admin › سایت‌های درگاه (super-admin; resources/admin/pages/gateway-sites): the websites that take payments through
 * this site's external gateway (config/external_gateway.php). The admin makes each one; there is no sign-up. An API
 * key is shown once, when the site is made or its key is renewed. A site is switched off, never deleted, so its
 * payment history stays complete.
 */
class GatewaySiteApiController extends Controller
{
    public function index(BankGateway $bank): JsonResponse
    {
        $sites = GatewaySite::query()
            ->withCount(['payments as paid_count' => fn ($q) => $q->whereIn('status', [1, 2])])
            ->withSum(['payments as paid_amount' => fn ($q) => $q->whereIn('status', [1, 2])], 'amount')
            ->orderByDesc('id')->get();

        return response()->json([
            'sites' => $sites->map(fn (GatewaySite $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'domain' => $s->domain,
                'gateway' => $s->gateway,
                'username' => $s->username,
                'active' => $s->active,
                'paidCount' => (int) $s->paid_count,
                'paidToman' => intdiv((int) $s->paid_amount, 10),
                'lastLoginAt' => $s->last_login_at?->toIso8601String(),
                'createdAt' => $s->created_at?->toIso8601String(),
            ])->values(),
            'gateways' => collect(config('external_gateway.gateways'))
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'ready' => (bool) $bank->merchant($key)])->values(),
            'loginUrl' => route('gateway.login'),
            'apiBase' => url('/api/external'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $site = new GatewaySite();
        $key = $site->newApiKey();
        $this->save($request, $site);

        return response()->json(['success' => "سایت «{$site->name}» ساخته شد.", 'apiKey' => $key, 'site' => $site->name]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $site = GatewaySite::findOrFail($id);
        $this->save($request, $site);

        return response()->json(['success' => 'ذخیره شد.']);
    }

    /** The old key stops working at once. */
    public function regenerateKey(int $id): JsonResponse
    {
        $site = GatewaySite::findOrFail($id);
        $key = $site->newApiKey();
        $site->save();

        return response()->json(['success' => 'کلید تازه ساخته شد؛ کلید قبلی دیگر کار نمی‌کند.', 'apiKey' => $key, 'site' => $site->name]);
    }

    private function save(Request $request, GatewaySite $site): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'domain' => ['required', 'string', 'max:190', 'regex:/^([a-z0-9-]+\.)+[a-z]{2,}$/i'],
            'gateway' => ['required', Rule::in(array_keys(config('external_gateway.gateways')))],
            'username' => ['required', 'string', 'min:3', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('gateway_sites')->ignore($site->id)],
            'password' => [$site->exists ? 'nullable' : 'required', 'string', 'min:8', 'max:200'],
            'active' => 'boolean',
        ], [
            'domain.regex' => 'دامنه را بدون http و مسیر بنویسید، مثل example.com',
            'username.regex' => 'نام کاربری فقط حروف انگلیسی، عدد و . _ - باشد.',
            'username.unique' => 'این نام کاربری قبلاً استفاده شده است.',
            'password.min' => 'رمز عبور دست‌کم ۸ کاراکتر باشد.',
        ]);

        DB::transaction(function () use ($site, $data, $request) {
            $site->fill([...$data, 'domain' => strtolower($data['domain'])]);
            $site->active = $request->boolean('active', true);
            if (!empty($data['password'])) {
                $site->password = Hash::make($data['password']);
            }
            $site->save();
        });
    }
}
