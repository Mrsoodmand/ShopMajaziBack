<?php

namespace Tests\Feature\Gateway;

use App\Models\GatewayPayment;
use App\Models\GatewaySite;
use App\Support\JalaliDate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Admin\AdminTestCase;

/**
 * External payment gateway (config/external_gateway.php): partner sites open payments with their API key, the bank
 * returns the customer to the site, verify answers 1 once and 2 after, each site sees only its own payments at
 * /gateway, and the admin makes sites in admin › سایت‌های درگاه. Bank answers are faked; no money moves.
 */
class ExternalGatewayTest extends AdminTestCase
{
    private const KEY = 'test-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['external_gateway.zarinpal_merchant' => 'zp-test', 'external_gateway.zibal_merchant' => 'zb-test']);
    }

    private function site(array $attributes = []): GatewaySite
    {
        return GatewaySite::forceCreate(array_merge([
            'name' => 'Shop', 'domain' => 'shop.test', 'gateway' => 'zarinpal', 'username' => 'shop',
            'password' => Hash::make('secret-pass'), 'api_key_hash' => hash('sha256', self::KEY), 'active' => true,
        ], $attributes));
    }

    private function gatewayPayment(GatewaySite $site, array $attributes = []): GatewayPayment
    {
        return $site->payments()->create(array_merge([
            'uid' => 'uid-1', 'gateway' => 'zarinpal', 'amount' => 1000000, 'status' => 0,
            'order_id' => 'ORDER-1', 'callback' => 'https://shop.test/return', 'track_id' => 'A0001',
        ], $attributes));
    }

    private function open(array $data = [], string $key = self::KEY)
    {
        return $this->postJson('/api/external/step-one', $data + [
            'price' => 100000, 'paymentId' => 'ORDER-1', 'callback' => 'https://shop.test/return',
        ], ['Authorization' => "Bearer {$key}"]);
    }

    private function askVerify(string $key = self::KEY)
    {
        return $this->getJson('/api/external/verify?id=uid-1', ['Authorization' => "Bearer {$key}"]);
    }

    private function zarinpalSays(array $data, array $errors = []): void
    {
        Http::fake(['api.zarinpal.com/*' => Http::response(['data' => $data, 'errors' => $errors])]);
    }

    private function signIn(string $password = 'secret-pass')
    {
        return $this->post('/gateway/login', ['username' => 'shop', 'password' => $password]);
    }

    public function test_a_payment_opens_at_the_sites_gateway(): void
    {
        $this->site();
        $this->zarinpalSays(['code' => 100, 'authority' => 'A0009']);

        $url = $this->open()->assertOk()->json('url');
        $this->get($url)->assertRedirect('https://www.zarinpal.com/pg/StartPay/A0009');
        Http::assertSent(fn ($request) => $request['amount'] === 1000000 && $request['merchant_id'] === 'zp-test');
    }

    public function test_a_zibal_site_goes_to_zibal(): void
    {
        $this->site(['gateway' => 'zibal']);
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 100, 'trackId' => 1596])]);

        $this->get($this->open()->json('url'))->assertRedirect('https://gateway.zibal.ir/start/1596');
    }

    public function test_opening_needs_a_valid_key_and_the_sites_own_domain(): void
    {
        $site = $this->site();
        Http::fake();

        $this->open([], 'wrong')->assertStatus(401);
        $this->open(['callback' => 'https://evil.test/return'])->assertStatus(422);
        $this->open(['callback' => 'https://shop.test.evil.test/'])->assertStatus(422);
        $this->open(['price' => 0])->assertStatus(422);
        $site->forceFill(['active' => false])->save();
        $this->open()->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_the_customer_returns_unverified_and_verify_confirms_once(): void
    {
        $this->gatewayPayment($this->site());
        $this->zarinpalSays(['code' => 100, 'ref_id' => 8350, 'card_pan' => '6037']);

        $this->get('/api/external/callback/zarinpal?Authority=A0001&Status=OK')
            ->assertRedirect('https://shop.test/return?payment_id=ORDER-1&uid=uid-1&status=0');
        Http::assertNothingSent();

        $this->askVerify()->assertOk()->assertJsonPath('data.status', 1)->assertJsonPath('data.price', 100000)->assertJsonPath('data.ref', '8350');
        $this->askVerify()->assertOk()->assertJsonPath('data.status', 2);
        Http::assertSentCount(1);

        // a late "cancelled" cannot undo a paid one
        $this->get('/api/external/callback/zarinpal?Authority=A0001&Status=NOK');
        $this->assertSame(2, GatewayPayment::where('uid', 'uid-1')->first()->status);
    }

    public function test_a_cancelled_payment_is_marked_failed(): void
    {
        $this->gatewayPayment($this->site(), ['gateway' => 'zibal', 'track_id' => '1596']);

        $this->get('/api/external/callback/zibal?trackId=1596&success=0')
            ->assertRedirect('https://shop.test/return?payment_id=ORDER-1&uid=uid-1&status=-1');
        $this->assertSame(-1, GatewayPayment::where('uid', 'uid-1')->first()->status);
    }

    public function test_unpaid_and_unreachable_are_different_answers(): void
    {
        $this->gatewayPayment($this->site());
        Http::fake(['*' => Http::sequence()->push(['data' => [], 'errors' => ['code' => -51]], 422)->push('', 503)]);

        $this->askVerify()->assertStatus(400)->assertJsonPath('status', -1);
        $this->askVerify()->assertStatus(503)->assertJsonPath('status', 0);
        $this->assertSame(0, GatewayPayment::where('uid', 'uid-1')->first()->status);
    }

    public function test_a_site_cannot_reach_another_sites_payment(): void
    {
        $id = $this->gatewayPayment($this->site())->id;
        $this->site(['username' => 'other', 'api_key_hash' => hash('sha256', 'other-key')]);
        Http::fake();

        $this->askVerify('other-key')->assertStatus(404);

        $this->post('/gateway/login', ['username' => 'other', 'password' => 'secret-pass']);
        $this->get('/gateway')->assertOk()->assertDontSee('ORDER-1');
        $this->get("/gateway/payments/{$id}")->assertNotFound();
        $this->post("/gateway/payments/{$id}/verify")->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_the_panel_lists_opens_and_verifies(): void
    {
        $id = $this->gatewayPayment($this->site())->id;
        $this->zarinpalSays(['code' => 100, 'ref_id' => 8350]);

        $this->get('/gateway')->assertRedirect('/gateway/login');
        $this->signIn()->assertRedirect('/gateway');
        $this->get('/gateway')->assertSee('ORDER-1')->assertSee('تایید نشده');
        $this->get('/gateway?status=paid')->assertDontSee('ORDER-1');
        $this->get("/gateway/payments/{$id}")->assertSee('بررسی و تایید پرداخت');
        $this->post("/gateway/payments/{$id}/verify");
        $this->get("/gateway/payments/{$id}")->assertSee('تایید شده')->assertSee('8350');
        $this->askVerify()->assertJsonPath('data.status', 1);
    }

    public function test_login_is_limited_and_ends_when_the_site_is_disabled(): void
    {
        $site = $this->site();
        $this->signIn();
        $this->get('/gateway')->assertOk();
        $site->forceFill(['active' => false])->save();
        $this->app['auth']->forgetGuards();
        $this->get('/gateway')->assertRedirect('/gateway/login');

        $site->forceFill(['active' => true])->save();
        for ($i = 0; $i < 5; $i++) {
            $this->signIn('wrong')->assertSessionHasErrors('login');
        }
        $this->signIn()->assertSessionHasErrors('login'); // right password, but locked for now
        $this->assertGuest('gateway');
    }

    public function test_the_admin_creates_a_site_and_sees_its_key_once(): void
    {
        $this->actingAsAdmin();
        $form = ['name' => 'Shop', 'domain' => 'shop.test', 'gateway' => 'zibal', 'username' => 'shop', 'password' => 'secret-pass', 'active' => true];

        $this->postJson('/admin/api/gateway-sites', ['domain' => 'https://shop.test/x'] + $form)->assertStatus(422)->assertJsonValidationErrors('domain');
        $key = $this->postJson('/admin/api/gateway-sites', $form)->assertOk()->json('apiKey');

        $site = GatewaySite::findByApiKey($key);
        $this->assertSame('zibal', $site->gateway);
        $list = $this->getJson('/admin/api/gateway-sites')->assertOk();
        $this->assertSame('shop', $list->json('sites.0.username'));
        $this->assertStringNotContainsString($key, $list->getContent());
        $this->assertStringNotContainsString($site->api_key_hash, $list->getContent());

        // a blank password keeps the old one, and a new key replaces the old
        $this->postJson("/admin/api/gateway-sites/{$site->id}", ['name' => 'New', 'password' => ''] + $form)->assertOk();
        $this->assertTrue(Hash::check('secret-pass', $site->fresh()->password));
        $this->assertSame('New', $site->fresh()->name);
        $newKey = $this->postJson("/admin/api/gateway-sites/{$site->id}/key")->assertOk()->json('apiKey');
        $this->assertNull(GatewaySite::findByApiKey($key));
        $this->assertSame($site->id, GatewaySite::findByApiKey($newKey)->id);
    }

    public function test_admin_pages_need_a_super_admin(): void
    {
        $this->getJson('/admin/api/gateway-sites')->assertRedirect(); // the admin login
        $this->actingAsAdmin($this->admin(false));
        $this->getJson('/admin/api/gateway-sites')->assertStatus(403);
    }

    public function test_jalali_days_start_at_midnight_in_tehran(): void
    {
        $this->assertSame('2026-12-15 20:30:00', JalaliDate::parseDay('1405/09/25')->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('1405/09/25 00:00', JalaliDate::format(JalaliDate::parseDay('۱۴۰۵/۹/۲۵')));
        $this->assertNull(JalaliDate::parseDay('1405/13/40'));
    }
}
