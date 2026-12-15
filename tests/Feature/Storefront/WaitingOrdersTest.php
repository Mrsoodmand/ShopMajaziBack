<?php

namespace Tests\Feature\Storefront;

use App\Services\Pricing;
use App\Services\VirtualNumberOffers;
use App\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A bank payment that doesn't go through leaves the order «در انتظار پرداخت» (App\Services\WaitingOrders): the buyer
 * pays it later from their orders; a failed cart payment leaves one waiting order per line.
 */
class WaitingOrdersTest extends TestCase
{
    use DatabaseTransactions;

    private int $platform;
    private int $track = 7000;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('currency')->insert(['id' => 1, 'faName' => 'دلار', 'sell' => '200000', 'buy' => 200000, 'type' => 'original']);
        DB::table('currency')->insert(['id' => 20, 'faName' => 'دلار خدمات', 'sell' => '10', 'buy' => 10, 'type' => '1', 'sell_action' => '1', 'sell_cal' => 'percent']);
        $this->platform = DB::table('categories')->insertGetId(['name' => 'تلگرام', 'enName' => 'Telegram', 'slug' => 'tg-wait', 'type' => 'product', 'status' => 0]);
        // Zibal's test merchant, the only gateway.
        DB::table('payment_gateways')->delete();
        DB::table('payment_gateways')->insert(['key' => 'zibal', 'enabled' => 1, 'sandbox' => 1, 'sort' => 1, 'updated_at' => now()]);
    }

    public function test_a_cancelled_card_payment_leaves_the_order_waiting_and_the_wallet_pays_it_later(): void
    {
        $this->zibal(verify: null);
        $user = $this->user(0);
        $orderId = $this->payServiceByCard();

        $this->get(route('user.service-bank-callback', ['trackId' => $this->authority($orderId), 'success' => 0], false))->assertRedirect();

        $order = DB::table('orders')->find($orderId);
        $this->assertSame(['waiting to pay', 'waiting to pay'], [$order->status, $order->pay_status]);
        $charge = DB::table('order_charges')->where('order_id', $orderId)->first();
        $this->assertSame(['order', 'unpaid', null, (int) $order->price], [$charge->kind, $charge->status, $charge->admin_id, (int) $charge->price]);

        // The buyer's orders list it, with the amount to pay and why it waits.
        $row = collect($this->getJson('/api/v1/storefront/account/panel')->assertOk()->json('data.orders'))->firstWhere('id', $orderId);
        $this->assertSame(['awaiting-payment', (int) $order->price, true], [$row['state'], $row['due'], $row['bank_failed']]);

        $user->forceFill(['wallet' => (int) $order->price + 500])->save();
        $this->postJson("/api/v1/storefront/account/panel/orders/$orderId/pay", ['method' => 'wallet'])->assertOk();

        $order = DB::table('orders')->find($orderId);
        $this->assertSame(['pending', 'Complete'], [$order->status, $order->pay_status]);
        $this->assertSame(500, (int) $user->fresh()->wallet);
        $this->assertSame('paid', DB::table('order_charges')->where('order_id', $orderId)->value('status'));
    }

    public function test_a_payment_the_bank_refuses_to_verify_also_leaves_the_order_waiting(): void
    {
        $this->zibal(verify: ['result' => 202, 'status' => 3]);
        $this->user(0);
        $orderId = $this->payServiceByCard();

        $this->get(route('user.service-bank-callback', ['trackId' => $this->authority($orderId), 'success' => 1], false))->assertRedirect();

        $this->assertSame('-4', DB::table('payments')->where('order_id', $orderId)->value('status'));
        $this->assertSame('waiting to pay', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame(1, DB::table('order_charges')->where('order_id', $orderId)->where('status', 'unpaid')->count());

        // Coming back again doesn't add a second charge.
        app(\App\Services\WaitingOrders::class)->keep(\App\Models\Order::find($orderId), 'دوباره');
        $this->assertSame(1, DB::table('order_charges')->where('order_id', $orderId)->count());
    }

    public function test_a_failed_cart_payment_leaves_one_waiting_order_per_line_until_the_cart_is_bought_again(): void
    {
        $this->zibal(verify: null);
        $user = $this->user(0);
        $service = $this->service();
        $line = ['kind' => 'service', 'payload' => ['service_id' => $service, 'plan_id' => $this->plan($service, 1000), 'fields' => $this->fields()]];
        $this->postJson('/api/v1/storefront/account/cart/items', $line)->assertOk();
        $this->postJson('/api/v1/storefront/account/cart/items', ['kind' => 'service', 'payload' => ['service_id' => $service, 'plan_id' => $this->plan($service, 500), 'fields' => $this->fields()]])->assertOk();
        $total = $this->getJson('/api/v1/storefront/account/cart')->assertOk()->json('data.total');
        $this->assertGreaterThan(0, $total);

        $res = $this->postJson('/api/v1/storefront/account/cart/checkout', ['method' => 'card', 'total' => $total]);
        $this->assertSame(200, $res->status(), (string) $res->getContent());
        $checkout = $res->json('data.checkout_id');
        $payment = DB::table('cart_checkouts')->where('id', $checkout)->value('payment_id');
        $this->get(route('cart-bank-callback', ['trackId' => DB::table('payments')->where('id', $payment)->value('authority'), 'success' => 0], false))->assertRedirect();

        $orders = DB::table('orders')->where('checkout_id', $checkout)->get();
        $this->assertCount(2, $orders);
        $this->assertSame(['waiting to pay'], $orders->pluck('status')->unique()->values()->all());
        $this->assertSame($total, (int) $orders->sum('price'));
        $this->assertSame(2, DB::table('order_charges')->whereIn('order_id', $orders->pluck('id'))->where('kind', 'order')->where('status', 'unpaid')->count());
        // Only the cart's own payment went to the bank; the lines' orders have none.
        $this->assertSame(0, DB::table('payments')->whereIn('order_id', $orders->pluck('id'))->count());
        $this->assertSame(2, DB::table('cart_items')->whereIn('cart_id', DB::table('carts')->where('user_id', $user->id)->pluck('id'))->count()); // still in the cart

        // Buying the cart again (wallet) sets those waiting orders aside, so nothing is bought twice.
        $user->forceFill(['wallet' => $total])->save();
        $this->postJson('/api/v1/storefront/account/cart/checkout', ['method' => 'wallet', 'total' => $total])->assertOk();
        $this->assertSame(['failed'], DB::table('orders')->whereIn('id', $orders->pluck('id'))->pluck('status')->unique()->values()->all());
        $this->assertSame(0, DB::table('order_charges')->whereIn('order_id', $orders->pluck('id'))->where('status', 'unpaid')->count());
    }

    public function test_a_waiting_number_is_priced_again_before_paying_and_cancelled_once_it_is_gone(): void
    {
        $user = $this->user(10_000_000);
        $type = VirtualNumberOffers::sellingTypes()[0];
        $product = DB::table('virtual__products')->insertGetId(['type' => $type, 'status' => 1, 'toman_price' => 90000, 'dollar_price' => 0.5, 'service_id' => 1, 'country_id' => 1, 'service_code' => 'tg', 'country_code' => '1']);
        $now = Pricing::chargePrice(\App\Models\Virtual_Products::find($product));
        $this->assertGreaterThan(0, $now);
        $orderId = $this->waitingOrder($user, 1, $now + 7000, ['product_id' => $product]);

        $this->postJson("/api/v1/storefront/account/panel/orders/$orderId/pay", ['method' => 'wallet'])
            ->assertStatus(409)->assertJsonPath('code', 'price_changed')->assertJsonPath('data.due', $now);
        $this->assertSame($now, (int) DB::table('orders')->where('id', $orderId)->value('price'));
        $this->assertSame(10_000_000, (int) $user->fresh()->wallet);

        DB::table('virtual__products')->where('id', $product)->update(['status' => 0]);
        $this->postJson("/api/v1/storefront/account/panel/orders/$orderId/pay", ['method' => 'wallet'])
            ->assertStatus(409)->assertJsonPath('code', 'unavailable');
        $this->assertSame('failed', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertSame(10_000_000, (int) $user->fresh()->wallet);
    }

    public function test_an_order_support_made_is_not_marked_as_a_failed_bank_payment(): void
    {
        $user = $this->user(0);
        $orderId = $this->waitingOrder($user, 9, 50000, [], adminId: 1);
        $row = collect($this->getJson('/api/v1/storefront/account/panel')->assertOk()->json('data.orders'))->firstWhere('id', $orderId);
        $this->assertSame([50000, false], [$row['due'], $row['bank_failed']]);
    }

    /* ---------- helpers ---------- */

    /** Zibal: every /v1/request opens a new trackId; /v1/verify answers $verify (null: never asked). */
    private function zibal(?array $verify): void
    {
        Http::fake(function ($request) use ($verify) {
            if (str_ends_with($request->url(), '/v1/request')) {
                return Http::response(['result' => 100, 'trackId' => ++$this->track]);
            }
            return Http::response($verify ?? ['result' => 0]);
        });
    }

    private function payServiceByCard(): int
    {
        $service = $this->service();
        $res = $this->postJson('/api/v1/storefront/account/services/pay-card', [
            'service_id' => $service, 'plan_id' => $this->plan($service, 1000), 'fields' => $this->fields(), 'return' => '/virtual-service/tg-wait',
        ])->assertOk();
        return (int) $res->json('data.order_id');
    }

    private function authority(int $orderId): string
    {
        return (string) DB::table('payments')->where('order_id', $orderId)->value('authority');
    }

    private function waitingOrder(User $user, int $type, int $price, array $item, ?int $adminId = null): int
    {
        $id = DB::table('orders')->insertGetId(['type' => $type, 'user_id' => $user->id, 'price' => $price, 'status' => 'waiting to pay', 'pay_status' => 'waiting to pay', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert(array_merge(['order_id' => $id, 'type' => $type, 'price' => $price, 'detail' => '{}', 'created_at' => now(), 'updated_at' => now()], $item));
        DB::table('order_charges')->insert(['order_id' => $id, 'user_id' => $user->id, 'kind' => 'order', 'title' => 'مبلغ سفارش', 'price' => $price, 'admin_id' => $adminId, 'status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    private function service(): int
    {
        return DB::table('products')->insertGetId([
            'type' => 'service', 'status' => 1, 'country_id' => $this->platform, 'slug' => 'members-' . uniqid(), 'price' => '0.8',
            'detail' => json_encode(['name' => 'ممبر تلگرام', 'enName' => 'Telegram members']),
            'filds' => json_encode([
                ['type' => 'text', 'title' => 'لینک کانال', 'col' => '12', 'filed_name' => 'link', 'select_value' => 'null'],
                ['type' => 'select_box', 'title' => 'سرعت', 'col' => '6', 'filed_name' => 'speed', 'select_value' => 'آرام,سریع'],
            ]),
        ]);
    }

    private function plan(int $service, int $count): int
    {
        return DB::table('plans')->insertGetId(['product_id' => (string) $service, 'name' => "$count ممبر", 'count' => $count, 'status' => 1]);
    }

    private function fields(): array
    {
        return ['link' => 't.me/mychannel', 'speed' => 'سریع'];
    }

    private function user(int $wallet): User
    {
        $user = new User();
        $user->forceFill([
            'name' => 'خریدار', 'mobile' => '0912' . random_int(1000000, 9999999), 'password' => bcrypt('secret'),
            'wallet' => $wallet, 'blocked_wallet' => 0, 'status' => 0, 'wallet_blocked' => 0, 'bank_blocked' => 0, 'account_blocked' => 0,
        ])->save();
        $this->actingAs($user, 'user');
        return $user;
    }
}
