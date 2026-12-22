<?php

namespace Tests\Feature\Goftino;

use GoftinoBridge\Webhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** packages/goftino-bridge: Telegram/Bale ⇄ Goftino. Every outside call is faked. */
class GoftinoBridgeTest extends TestCase
{
    use DatabaseTransactions;

    private array $answers = []; // 'part of the address' => fn(Request) | response; wins over the defaults

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'goftino-bridge.goftino.key' => 'test-key',
            'goftino-bridge.secret' => 'test-secret',
            'goftino-bridge.public_url' => 'https://shop.test/',
            'goftino-bridge.bots.telegram.token' => '111:TELEGRAM',
            'goftino-bridge.bots.bale.token' => '222:BALE',
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            foreach ($this->answers as $part => $answer) {
                if (str_contains($request->url(), $part)) {
                    return $answer instanceof \Closure ? $answer($request) : $answer;
                }
            }
            return match (true) {
                str_contains($request->url(), '/create_chat') => $this->goftinoOk(['chat_id' => 'gc1', 'user_id' => 'gu1']),
                str_contains($request->url(), 'api.goftino.com') => $this->goftinoOk([]),
                default => Http::response(['ok' => true, 'result' => []]),
            };
        });
    }

    /** Each webhook call is its own PHP process on the server; here one app serves them all and would run old after-response work again. */
    private function freshRequest(): void
    {
        (new \ReflectionProperty($this->app, 'terminatingCallbacks'))->setValue($this->app, []);
    }

    private function goftinoOk(array $data)
    {
        return Http::response(['status' => 'success', 'data' => $data]);
    }

    private function fromBot(array $message, string $platform = 'telegram', string $kind = 'message')
    {
        $this->freshRequest();
        $message += ['message_id' => 1, 'chat' => ['id' => 55, 'type' => 'private'], 'from' => ['id' => 55, 'first_name' => 'Sara', 'username' => 'sara']];
        $path = parse_url(Webhooks::botUrl($platform), PHP_URL_PATH);
        return $this->postJson($path, ['update_id' => 9, $kind => $message], ['X-Telegram-Bot-Api-Secret-Token' => Webhooks::key('telegram-header')]);
    }

    private function fromGoftino(array $data)
    {
        $this->freshRequest();
        return $this->postJson(parse_url(Webhooks::goftinoUrl(), PHP_URL_PATH), ['event' => 'new_message', 'data' => $data + [
            'chat_id' => 'gc1', 'user_id' => 'gu1', 'sender' => ['from' => 'operator', 'name' => 'Op', 'id' => 'op1'], 'type' => 'text', 'message_id' => 'gm1',
        ]]);
    }

    private function sentTo(string $part): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $part))->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    public function test_first_message_creates_a_chat_and_the_next_one_joins_it(): void
    {
        $this->fromBot(['text' => 'سلام 👋'])->assertOk();
        $this->fromBot(['message_id' => 2, 'text' => 'قیمت؟'])->assertOk();

        $this->assertSame([['user_message' => 'سلام 👋']], $this->sentTo('/create_chat'));
        $this->assertSame([['chat_id' => 'gc1', 'message' => 'قیمت؟']], $this->sentTo('/send_message_from_user'));
        $profiles = $this->sentTo('/user_data');
        $this->assertCount(1, $profiles);
        $this->assertSame(['Sara', 'تلگرام @sara', ['تلگرام']], [$profiles[0]['name'], $profiles[0]['description'], $profiles[0]['tags']]);
        $this->assertSame(2, DB::table('goftino_bridge_messages')->where('status', 'sent')->count());
    }

    public function test_the_same_update_twice_is_sent_once(): void
    {
        $this->fromBot(['text' => 'a']);
        $this->fromBot(['text' => 'a'])->assertOk();
        $this->assertCount(1, $this->sentTo('/create_chat'));
        $this->assertCount(0, $this->sentTo('/send_message_from_user'));
    }

    public function test_a_new_bot_may_reuse_the_old_bots_message_numbers(): void
    {
        $this->fromBot(['text' => 'old bot']);
        config(['goftino-bridge.bots.telegram.token' => '999:OTHER']);
        $this->fromBot(['text' => 'new bot']);
        $this->assertSame('new bot', $this->sentTo('/send_message_from_user')[0]['message']);
    }

    public function test_telegram_and_bale_customers_with_the_same_id_stay_apart(): void
    {
        $this->fromBot(['text' => 'a']);
        $this->fromBot(['text' => 'b'], 'bale');
        $this->assertCount(2, $this->sentTo('/create_chat'));
        $this->assertSame(2, DB::table('goftino_bridge_chats')->count());
    }

    public function test_start_and_groups_do_not_use_up_chats(): void
    {
        $this->fromBot(['text' => '/start']);
        $this->fromBot(['message_id' => 2, 'text' => 'hi', 'chat' => ['id' => -5, 'type' => 'group']]);
        $this->assertCount(0, $this->sentTo('api.goftino.com'));
        $this->assertTrue($this->sentTo('/sendMessage')[0]['reply_markup']['keyboard'][0][0]['request_contact']);
    }

    public function test_own_phone_is_saved_but_someone_elses_is_a_message(): void
    {
        $this->fromBot(['text' => 'hi']);
        $this->fromBot(['message_id' => 2, 'contact' => ['user_id' => 55, 'phone_number' => '+989121234567', 'first_name' => 'Sara']]);
        $this->fromBot(['message_id' => 3, 'contact' => ['user_id' => 77, 'phone_number' => '+989350000000', 'first_name' => 'Ali']]);

        $this->assertSame('09121234567', DB::table('goftino_bridge_chats')->value('phone'));
        $this->assertSame('09121234567', $this->sentTo('/user_data')[1]['phone']);
        $this->assertSame('👤 Ali +989350000000', $this->sentTo('/send_message_from_user')[0]['message']);
    }

    public function test_operator_reply_goes_to_the_right_bot(): void
    {
        $this->fromBot(['text' => 'hi'], 'bale');
        $this->fromGoftino(['content' => 'بفرمایید [button title="سایت" action="open_url" data="https://shop.test"]'])->assertOk();
        $this->fromGoftino(['content' => 'again']); // same message_id
        Http::assertSent(fn (Request $r) => $r->url() === 'https://tapi.bale.ai/bot222:BALE/sendMessage'
            && $r['chat_id'] === '55' && $r['text'] === 'بفرمایید سایت: https://shop.test');
        $this->assertCount(1, $this->sentTo('/sendMessage'));
    }

    public function test_website_chats_customer_echoes_and_unknown_types_are_ignored(): void
    {
        $this->fromBot(['text' => 'hi']);
        $this->fromGoftino(['chat_id' => 'website', 'content' => 'x']);
        $this->fromGoftino(['content' => 'x', 'sender' => ['from' => 'user', 'id' => 'gu1']]);
        $this->fromGoftino(['content' => 'internal', 'type' => 'note']);
        $this->assertCount(0, $this->sentTo('/sendMessage'));
    }

    public function test_long_reply_is_split(): void
    {
        $this->fromBot(['text' => 'hi']);
        $this->fromGoftino(['content' => str_repeat('آ', 4500)]);
        $this->assertSame([4000, 500], array_map(fn ($m) => mb_strlen($m['text']), $this->sentTo('/sendMessage')));
    }

    public function test_operator_photo_is_uploaded_and_other_hosts_are_only_linked(): void
    {
        $this->answers['cdn2.goftino.com'] = Http::response('JPG');
        $this->fromBot(['text' => 'hi']);
        $this->fromGoftino(['type' => 'file', 'content' => 'https://cdn2.goftino.com/f/a.jpg']);
        $this->fromGoftino(['type' => 'file', 'message_id' => 'gm2', 'content' => ['url' => 'http://127.0.0.1/secret']]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendPhoto') && $r->hasFile('photo', 'JPG', 'a.jpg'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '127.0.0.1'));
        $this->assertSame('http://127.0.0.1/secret', $this->sentTo('/sendMessage')[0]['text']);
    }

    public function test_customer_file_becomes_a_link_that_streams_it(): void
    {
        $this->answers['/getFile'] = Http::response(['ok' => true, 'result' => ['file_path' => 'photos/1.jpg']]);
        $this->answers['/file/bot111:TELEGRAM/photos/1.jpg'] = Http::response('BYTES');
        $this->fromBot(['photo' => [['file_id' => 'small'], ['file_id' => 'big']], 'caption' => 'رسید']);

        $sent = $this->sentTo('/create_chat')[0]['user_message'];
        $this->assertMatchesRegularExpression('~^رسید\n🖼 عکس:\nhttps://shop\.test/api/goftino-bridge/file/[A-Za-z0-9]{40}$~u', $sent);
        $response = $this->get(substr($sent, strpos($sent, '/api/')))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('BYTES', $response->streamedContent());
        $this->assertSame('big', $this->sentTo('/getFile')[0]['file_id']);
        $this->get('/api/goftino-bridge/file/' . str_repeat('a', 40))->assertNotFound();
    }

    public function test_html_file_from_a_customer_only_downloads(): void
    {
        $this->answers['/getFile'] = Http::response(['ok' => true, 'result' => ['file_path' => 'd/1.html']]);
        $this->answers['/file/bot'] = Http::response('<script>');
        $this->fromBot(['document' => ['file_id' => 'f', 'file_name' => 'فایل.html', 'mime_type' => 'text/html']]);
        $token = DB::table('goftino_bridge_messages')->value('file_token');
        $response = $this->get("/api/goftino-bridge/file/$token")->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
    }

    public function test_wrong_keys_are_refused(): void
    {
        $this->postJson('/api/goftino-bridge/goftino/wrong', [])->assertNotFound();
        $this->postJson('/api/goftino-bridge/bot/telegram/' . Webhooks::key('goftino'), [])->assertNotFound();
        $this->postJson(parse_url(Webhooks::botUrl('telegram'), PHP_URL_PATH), [])->assertNotFound(); // no Telegram header
        $empty = parse_url(Webhooks::goftinoUrl(), PHP_URL_PATH);
        config(['goftino-bridge.secret' => '']);
        $this->postJson($empty, [])->assertNotFound();
    }

    public function test_failed_send_is_retried_in_order_without_saving_the_token(): void
    {
        $this->answers['/create_chat'] = Http::failedConnection('cURL error for bot111:TELEGRAM');
        $this->fromBot(['text' => 'one'])->assertOk();
        $this->fromBot(['message_id' => 2, 'text' => 'two'])->assertOk();
        $this->assertSame(2, DB::table('goftino_bridge_messages')->where('status', 'pending')->count());
        $this->assertStringNotContainsString('TELEGRAM', DB::table('goftino_bridge_messages')->whereNotNull('error')->value('error'));

        $this->answers = [];
        $before = count($this->sentTo('/create_chat'));
        $this->travel(5)->minutes();
        $this->artisan('goftino:retry')->assertSuccessful();
        $this->assertSame('one', $this->sentTo('/create_chat')[$before]['user_message']);
        $this->assertSame('two', $this->sentTo('/send_message_from_user')[0]['message']);
    }

    public function test_deleted_goftino_chat_gets_a_new_one(): void
    {
        $this->fromBot(['text' => 'one']);
        $refused = fn () => Http::response(['status' => 'error', 'code' => '2'], 400);
        $this->answers = ['/send_message_from_user' => $refused, '/chat_data' => $refused, '/create_chat' => $this->goftinoOk(['chat_id' => 'gc2', 'user_id' => 'gu2'])];
        $this->fromBot(['message_id' => 2, 'text' => 'two']);
        $this->assertSame('gc2', DB::table('goftino_bridge_chats')->value('goftino_chat_id'));
    }

    public function test_operator_is_told_when_the_customer_blocked_the_bot(): void
    {
        $this->fromBot(['text' => 'hi']);
        $this->answers['/sendMessage'] = Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403);
        $this->fromGoftino(['content' => 'x']);
        $note = $this->sentTo('/send_note')[0];
        $this->assertSame(['gc1', 'op1'], [$note['chat_id'], $note['operator_id']]);
        $this->assertStringContainsString('مسدود', $note['message']);
        $this->fromGoftino(['content' => $note['message'], 'message_id' => 'gm2']); // our note coming back
        $this->assertCount(1, $this->sentTo('/send_note'));
    }

    public function test_flood_is_limited(): void
    {
        config(['goftino-bridge.per_minute' => 2]);
        foreach ([1, 2, 3, 4] as $id) {
            $this->fromBot(['message_id' => $id, 'text' => "m$id"]);
        }
        $this->assertSame(2, DB::table('goftino_bridge_messages')->count());
        $this->assertCount(1, $this->sentTo('/sendMessage'), 'told once');
    }

    public function test_setup_leaves_a_bot_that_is_connected_elsewhere(): void
    {
        $this->answers['/panel_data'] = $this->goftinoOk(['plan_remain_chats' => '5', 'plan_remain_days' => '5']);
        $this->answers['/getMe'] = Http::response(['ok' => true, 'result' => ['username' => 'b']]);
        $this->answers['bot111:TELEGRAM/getWebhookInfo'] = Http::response(['ok' => true, 'result' => ['url' => 'https://other.test/x']]);
        $this->artisan('goftino:setup')->assertFailed();
        $this->assertSame([['url' => Webhooks::botUrl('bale')]], $this->sentTo('/setWebhook'));
    }
}
