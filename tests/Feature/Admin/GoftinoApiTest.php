<?php

namespace Tests\Feature\Admin;

use GoftinoBridge\Settings;
use GoftinoBridge\Webhooks;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Admin › گفتینو و ربات‌ها: tokens are kept encrypted and saving one connects its bot. Every outside call is faked. */
class GoftinoApiTest extends AdminTestCase
{
    private const API = '/admin/api/goftino';
    private const NEW = '333:NEWnewNEWnewNEWnewNEWnew';
    private const OLD = '111:OLDoldOLDoldOLDoldOLDold';

    private array $webhooks = []; // token => address it is connected to
    private array $dead = [];     // tokens that answer 401

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'goftino-bridge.goftino.key' => null, 'goftino-bridge.secret' => null, 'goftino-bridge.public_url' => 'https://shop.test',
            'goftino-bridge.bots.telegram.token' => null, 'goftino-bridge.bots.bale.token' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'api.goftino.com')) {
                return $r->header('goftino-key')[0] === 'good-key'
                    ? Http::response(['status' => 'success', 'data' => ['plan_type' => 'x']])
                    : Http::response(['status' => 'error', 'code' => '1'], 401);
            }
            preg_match('~/bot([^/]+)/(\w+)~', $r->url(), $m);
            [, $token, $method] = $m;
            if (in_array($token, $this->dead, true)) {
                return Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401);
            }
            if ($method === 'setWebhook') {
                $this->webhooks[$token] = $r['url'];
            } elseif ($method === 'deleteWebhook') {
                unset($this->webhooks[$token]);
            }
            return Http::response(['ok' => true, 'result' => match ($method) {
                'getMe' => ['username' => 'shopbot'],
                'getWebhookInfo' => ['url' => $this->webhooks[$token] ?? ''],
                default => true,
            }]);
        });
    }

    public function test_only_super_admins_get_in(): void
    {
        $this->actingAsAdmin($this->admin(false));
        $this->getJson(self::API)->assertForbidden();
        $this->postJson(self::API, ['bale_token' => self::NEW])->assertForbidden();
        $this->postJson(self::API . '/bale/connect')->assertForbidden();
    }

    public function test_saving_connects_both_bots_and_hides_the_tokens(): void
    {
        $this->actingAsAdmin();
        $res = $this->postJson(self::API, ['goftino_key' => 'good-key', 'telegram_token' => ' ' . self::NEW . ' ', 'bale_token' => self::OLD])
            ->assertOk()->assertJsonPath('success', 'تنظیمات ذخیره شد. ربات تلگرام و بله وصل شد.')
            ->assertJsonPath('goftino.key', '••••-key')->assertJsonPath('bots.0.connected', true)->assertJsonPath('bots.0.username', 'shopbot');

        $this->assertStringNotContainsString('NEWnew', $res->getContent());
        $this->assertStringNotContainsString('NEWnew', DB::table('goftino_bridge_settings')->value('data'));
        $this->assertSame([self::NEW => Webhooks::botUrl('telegram'), self::OLD => Webhooks::botUrl('bale')], $this->webhooks);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), self::NEW . '/setWebhook') && $r['secret_token'] === Webhooks::key('telegram-header'));

        $this->app->forgetScopedInstances(); // as in the next request
        $this->assertSame(self::NEW, app(Settings::class)->token('telegram'));
        $this->assertSame($res->json('goftino.webhook'), $this->getJson(self::API)->json('goftino.webhook'), 'the address stays the same');
    }

    public function test_a_new_token_disconnects_the_old_bot(): void
    {
        config(['goftino-bridge.bots.telegram.token' => self::OLD]);
        $this->actingAsAdmin();
        $this->postJson(self::API . '/telegram/connect')->assertOk()->assertJsonPath('bots.0.source', 'env')->assertJsonPath('bots.0.connected', true);
        $this->postJson(self::API, ['telegram_token' => self::NEW])->assertOk()->assertJsonPath('bots.0.source', 'panel');
        $this->assertSame([self::NEW], array_keys($this->webhooks));
    }

    public function test_a_bot_of_another_site_needs_a_yes(): void
    {
        $this->webhooks[self::NEW] = 'https://other.test/hook/secret';
        $this->actingAsAdmin();
        $res = $this->postJson(self::API, ['goftino_key' => 'good-key', 'telegram_token' => self::NEW])->assertOk()
            ->assertJsonPath('taken', [['platform' => 'telegram', 'username' => 'shopbot', 'host' => 'other.test']]);
        $this->assertStringNotContainsString('hook/secret', $res->getContent());
        $this->assertSame('https://other.test/hook/secret', $this->webhooks[self::NEW]);
        $this->assertNull(app(Settings::class)->goftinoKey(), 'nothing is saved yet');

        $this->postJson(self::API, ['telegram_token' => self::NEW, 'take_over' => ['telegram']])->assertOk()->assertJsonPath('bots.0.connected', true);
        $this->assertSame(Webhooks::botUrl('telegram'), $this->webhooks[self::NEW]);
    }

    public function test_replacing_a_bot_that_works_elsewhere_leaves_it_there(): void
    {
        config(['goftino-bridge.bots.telegram.token' => self::OLD]);
        $this->webhooks[self::OLD] = 'https://other.test/hook';
        $this->actingAsAdmin();
        $this->postJson(self::API, ['telegram_token' => self::NEW])->assertOk();
        $this->assertSame('https://other.test/hook', $this->webhooks[self::OLD]);
    }

    public function test_one_wrong_value_saves_nothing(): void
    {
        $this->dead = [self::OLD];
        $this->actingAsAdmin();
        $this->postJson(self::API, ['goftino_key' => 'bad', 'telegram_token' => self::NEW, 'bale_token' => self::OLD])
            ->assertStatus(422)->assertJsonValidationErrors(['goftino_key', 'bale_token'])->assertJsonMissingValidationErrors('telegram_token');
        $this->postJson(self::API, ['telegram_token' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('telegram_token');
        $this->assertSame([], $this->webhooks);
        $this->assertNull(app(Settings::class)->token('telegram'));
    }

    public function test_empty_fields_keep_the_saved_values_and_remove_deletes(): void
    {
        $this->actingAsAdmin();
        $this->postJson(self::API, ['goftino_key' => 'good-key', 'bale_token' => self::NEW])->assertOk();
        $this->postJson(self::API, ['goftino_key' => '', 'bale_token' => ''])->assertOk()->assertJsonPath('bots.1.connected', true)->assertJsonPath('goftino.key', '••••-key');
        $this->postJson(self::API, ['remove' => ['bale_token']])->assertOk()->assertJsonPath('bots.1.token', null)->assertJsonPath('goftino.key', '••••-key');
        $this->assertSame([], $this->webhooks);
    }

    public function test_a_site_without_https_is_refused(): void
    {
        config(['goftino-bridge.public_url' => 'http://127.0.0.1:8001']);
        $this->actingAsAdmin();
        $this->postJson(self::API, ['bale_token' => self::NEW])->assertStatus(422)->assertJsonValidationErrors('bale_token');
        $this->assertSame([], $this->webhooks);
    }
}
