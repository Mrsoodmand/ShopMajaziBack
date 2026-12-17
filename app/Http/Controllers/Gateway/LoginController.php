<?php

namespace App\Http\Controllers\Gateway;

use App\Http\Controllers\Controller;
use App\Http\Middleware\GatewayPanel;
use App\Models\GatewaySite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** External gateway panel sign-in (/gateway/login). Accounts are made by the admin; there is no sign-up. */
class LoginController extends Controller
{
    public function show()
    {
        return Auth::guard('gateway')->check() ? redirect()->route('gateway.payments') : view('gateway.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'username' => 'required|string|max:100',
            'password' => 'required|string|max:200',
        ]);

        $key = 'gateway-login:' . strtolower($data['username']) . '|' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->refuse('تلاش‌های زیاد. چند دقیقه دیگر دوباره امتحان کنید.');
        }

        $site = GatewaySite::where('username', $data['username'])->where('active', true)->first();
        if (!$site || !Hash::check($data['password'], $site->password)) {
            RateLimiter::hit($key, 300);

            return $this->refuse('نام کاربری یا رمز عبور اشتباه است.');
        }

        RateLimiter::clear($key);
        Auth::guard('gateway')->login($site);
        $request->session()->regenerate();
        $request->session()->put(GatewayPanel::SESSION_KEY, GatewayPanel::fingerprint($site));
        $site->forceFill(['last_login_at' => now()])->save();

        return redirect()->route('gateway.payments');
    }

    public function logout(Request $request)
    {
        // Only this guard: the same browser may hold a customer or admin login too.
        Auth::guard('gateway')->logout();
        $request->session()->forget(GatewayPanel::SESSION_KEY);
        $request->session()->regenerate();

        return redirect()->route('gateway.login');
    }

    private function refuse(string $message)
    {
        return redirect()->route('gateway.login')
            ->withErrors(['login' => $message])
            ->withInput(['username' => request('username')]);
    }
}
