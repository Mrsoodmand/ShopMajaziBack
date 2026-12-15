<?php

namespace Tests\Feature\Admin;

use App\Admin;
use App\lib\Jdf;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class TransactionsApiTest extends AdminTestCase
{
    public function test_guests_are_redirected_to_login(): void
    {
        $this->getJson('/admin/api/transactions')->assertRedirect();
    }

    public function test_review_queue_lists_mismatches_oldest_first_with_view_counts(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $newer = $this->topUp($user, ['status' => '-3', 'created_at' => now()->subDay()]);
        $older = $this->topUp($user, ['status' => '-3', 'created_at' => now()->subDays(9)]);
        $this->payment($user, null, ['status' => 'Complete']);
        $this->payment($user, null, ['status' => 'waiting to pay']);
        $this->payment($user, null, ['status' => '-4']);

        $res = $this->getJson("/admin/api/transactions?user={$user->id}")->assertOk();

        $this->assertSame([$older, $newer], array_column($res->json('transactions'), 'id'));
        $this->assertSame(['review' => 2, 'paid' => 1, 'waiting' => 1, 'failed' => 1, 'all' => 5], $res->json('counts'));
        $this->assertSame('all', $res->json('scope'));
        $this->assertSame($user->id, $res->json('user.id'));
    }

    public function test_other_views_are_newest_first(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $first = $this->payment($user, null);
        $second = $this->payment($user, null);

        $res = $this->getJson("/admin/api/transactions?view=paid&user={$user->id}")->assertOk();
        $this->assertSame([$second, $first], array_column($res->json('transactions'), 'id'));
    }

    public function test_type_gateway_and_search_filters(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $orderId = $this->order($user);
        $bank = $this->payment($user, $orderId, ['gate' => 'Bank', 'refid' => '58501986301']);
        $wallet = $this->payment($user, $orderId, ['gate' => 'Wallet']);
        $refund = $this->payment($user, $orderId, ['type' => 2, 'gate' => null]);
        $oldRefund = $this->payment($user, $orderId, ['type' => 'in', 'gate' => null]);

        $ids = fn (string $query) => array_column($this->getJson("/admin/api/transactions?view=all&user={$user->id}&$query")->assertOk()->json('transactions'), 'id');

        // Refunds stored with the old type "in" count as refunds and are reported as type 2.
        $this->assertEqualsCanonicalizing([$refund, $oldRefund], $ids('type=2'));
        $this->assertSame(['2'], array_values(array_unique(array_column(
            $this->getJson("/admin/api/transactions?view=all&type=2&user={$user->id}")->json('transactions'), 'type'))));
        $this->assertSame([$bank], $ids('gate=Bank'));
        $this->assertSame([$wallet], $ids('gate=Wallet'));
        $this->assertEqualsCanonicalizing([$refund, $oldRefund], $ids('gate=none'));

        $this->assertSame([$bank], $ids('q=58501986301'));
        $this->assertContains($bank, $ids("q=$bank"));
        $this->assertCount(4, $ids('q=' . substr($user->mobile, -7)));
        // Persian digits work like Latin ones.
        $this->assertSame([$bank], $ids('q=' . urlencode(strtr('58501986301', array_combine(range(0, 9), ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'])))));
    }

    public function test_date_range_takes_jalali_dates(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $inside = $this->payment($user, null, ['created_at' => '2025-03-21 10:00:00']); // 1404/01/01
        $this->payment($user, null, ['created_at' => '2025-03-19 10:00:00']); // 1403/12/29

        $res = $this->getJson("/admin/api/transactions?view=all&user={$user->id}&from=" . urlencode('۱۴۰۴/۰۱/۰۱') . '&to=1404/01/01')->assertOk();
        $this->assertSame([$inside], array_column($res->json('transactions'), 'id'));

        $this->getJson('/admin/api/transactions?from=1404/13/40')->assertStatus(422)->assertJsonValidationErrors('from');
    }

    public function test_admins_without_a_transactions_permission_are_refused(): void
    {
        $this->actingAsAdmin($this->admin(false));
        $this->getJson('/admin/api/transactions')->assertForbidden();
    }

    public function test_bank_permission_sees_only_bank_payments_and_mismatch_permission_only_mismatches(): void
    {
        $user = $this->user();
        $bank = $this->payment($user, null, ['gate' => 'Bank']);
        $wallet = $this->payment($user, null, ['gate' => 'Wallet']);
        $mismatch = $this->topUp($user, ['status' => '-3']);

        $this->actingAsAdmin($this->adminWith('bank-transaction'));
        $res = $this->getJson("/admin/api/transactions?view=all&user={$user->id}")->assertOk();
        $this->assertEqualsCanonicalizing([$bank, $mismatch], array_column($res->json('transactions'), 'id'));
        $this->assertSame(['bank'], $res->json('scope'));
        $this->getJson("/admin/api/transactions/$wallet")->assertNotFound();

        $this->actingAsAdmin($this->adminWith('moghayerat'));
        $res = $this->getJson("/admin/api/transactions?view=all&user={$user->id}")->assertOk();
        $this->assertSame([$mismatch], array_column($res->json('transactions'), 'id'));
    }

    public function test_detail_of_a_mismatch_compares_the_cards(): void
    {
        $this->actingAsAdmin();
        $user = $this->user(['wallet' => 5000]);
        $id = $this->topUp($user, ['status' => '-3', 'card' => '502229******0800', 'fee' => 62500]);

        $this->getJson("/admin/api/transactions/$id")
            ->assertOk()
            ->assertJsonPath('type', '3')
            ->assertJsonPath('registeredCard', '603799******5814')
            ->assertJsonPath('cardMatches', false)
            ->assertJsonPath('fee', 62500)
            ->assertJsonPath('customer.wallet', 5000)
            ->assertJsonPath('can.resolve', true)
            ->assertJsonPath('can.refund', false);
    }

    public function test_detail_links_a_refund_to_the_payment_it_refunded(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $orderId = $this->order($user, ['price' => 36050]);
        $paid = $this->payment($user, $orderId, ['price' => 36050]);

        $this->getJson("/admin/api/transactions/$paid")->assertOk()
            ->assertJsonPath('can.refund', true)
            ->assertJsonPath('order.id', $orderId)
            ->assertJsonPath('refundedBy', null);

        // The panel refunds through the order route, which records the refunded payment's id.
        $this->post('/admin/orders/charge-wallet', ['order_id' => $orderId, 'payment_id' => $paid, 'detail' => 'لغو'], $this->ajax())->assertOk();
        $refund = DB::table('payments')->where('order_id', $orderId)->where('type', 2)->value('id');

        $this->getJson("/admin/api/transactions/$paid")->assertOk()
            ->assertJsonPath('can.refund', false)
            ->assertJsonPath('refundedBy.id', $refund);
        $this->getJson("/admin/api/transactions/$refund")->assertOk()
            ->assertJsonPath('refundOf', $paid)
            ->assertJsonPath('error', null);
    }

    public function test_missing_transaction_is_a_404(): void
    {
        $this->actingAsAdmin();
        $this->getJson('/admin/api/transactions/999999999')->assertNotFound()->assertJsonStructure(['error']);
    }

    public function test_crediting_a_mismatch_adds_the_amount_once_and_logs_it(): void
    {
        $admin = $this->actingAsAdmin();
        $user = $this->user(['wallet' => 120000]);
        $id = $this->topUp($user, ['status' => '-3', 'price' => 3000000]);

        $this->postJson("/admin/api/transactions/$id/resolve", ['action' => 'credit', 'note' => 'کارت در تیکت ۵۱۲ بررسی شد'])
            ->assertOk()->assertJsonStructure(['success']);

        $this->assertSame(3120000, (int) $user->fresh()->wallet);
        $row = DB::table('payments')->find($id);
        $this->assertSame('Complete', $row->status);
        $this->assertNotNull($row->paid_at);

        $log = DB::table('histories')->where('type', 'payment')->where('post_id', $id)->first();
        $this->assertSame($admin->id, (int) $log->admin_id);
        $this->assertSame(['old_status' => '-3', 'new_status' => 'Complete', 'detail' => 'کارت در تیکت ۵۱۲ بررسی شد', 'amount' => 3000000], json_decode($log->detail, true));
        $this->getJson("/admin/api/transactions/$id")->assertJsonPath('history.0.to', 'Complete')->assertJsonPath('can.resolve', false);

        // The credit shows in the user's account history as a wallet increase, with no stray block line.
        $changes = $this->getJson("/admin/api/users/{$user->id}")->assertOk()->json('history.0.changes');
        $this->assertSame(['credit', 'reason'], array_column($changes, 'kind'));

        // A second attempt is refused and the balance stays.
        $this->postJson("/admin/api/transactions/$id/resolve", ['action' => 'credit', 'note' => 'دوباره'])->assertStatus(409);
        $this->assertSame(3120000, (int) $user->fresh()->wallet);
    }

    public function test_rejecting_a_mismatch_marks_it_failed_without_touching_the_wallet(): void
    {
        $this->actingAsAdmin();
        $user = $this->user(['wallet' => 7000]);
        $id = $this->topUp($user, ['status' => '-3']);

        $this->postJson("/admin/api/transactions/$id/resolve", ['action' => 'reject'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/admin/api/transactions/$id/resolve", ['action' => 'reject', 'note' => 'بانک مبلغ را به کارت برگرداند'])->assertOk();

        $this->assertSame('failed', DB::table('payments')->where('id', $id)->value('status'));
        $this->assertSame(7000, (int) $user->fresh()->wallet);
    }

    public function test_only_mismatched_top_ups_can_be_resolved(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $paid = $this->topUp($user, ['status' => 'Complete']);
        $orderPayment = $this->payment($user, null, ['status' => '-3', 'type' => 1]);

        $this->postJson("/admin/api/transactions/$paid/resolve", ['action' => 'credit', 'note' => 'x'])->assertStatus(409);
        $this->postJson("/admin/api/transactions/$orderPayment/resolve", ['action' => 'credit', 'note' => 'x'])->assertStatus(409);
        $this->assertSame(0, (int) $user->fresh()->wallet);
    }

    public function test_resolving_needs_the_mismatch_permission(): void
    {
        $user = $this->user();
        $id = $this->topUp($user, ['status' => '-3']);

        $this->actingAsAdmin($this->adminWith('transaction-list'));
        $this->getJson("/admin/api/transactions/$id")->assertOk()->assertJsonPath('can.resolve', false);
        $this->postJson("/admin/api/transactions/$id/resolve", ['action' => 'credit', 'note' => 'x'])->assertForbidden();
        $this->assertSame(0, (int) $user->fresh()->wallet);
    }

    public function test_money_over_a_million_reads_back_exactly(): void
    {
        $user = $this->user();
        $id = $this->payment($user, null, ['price' => 11604350]);
        $this->assertSame(11604350.0, (float) DB::table('payments')->where('id', $id)->value('price'));
    }

    public function test_zibal_verify_accepts_a_difference_under_1000_rial(): void
    {
        $gateway = new \App\Services\Payments\ZibalGateway();
        Http::fakeSequence('gateway.zibal.ir/*')
            ->push(['result' => 100, 'amount' => 116043500, 'refNumber' => '1'])
            ->push(['result' => 100, 'amount' => 116043500, 'refNumber' => '1']);
        $this->assertTrue($gateway->verify('zibal', '1', 116044000)->ok);
        $this->assertSame('amount', $gateway->verify('zibal', '1', 116044500)->code);
    }

    public function test_bank_check_and_complete_credit_a_payment_the_bank_took_once(): void
    {
        $admin = $this->actingAsAdmin();
        $user = $this->user(['wallet' => 5000]);
        $id = $this->bankPayment($user, ['status' => '-4', 'price' => 11604350]);
        $this->fakeZibal(1, 116043500);

        $this->getJson("/admin/api/transactions/$id")->assertOk()
            ->assertJsonPath('can.inquire', true)->assertJsonPath('can.complete', true)->assertJsonPath('can.status', true);
        $this->postJson("/admin/api/transactions/$id/inquire")->assertOk()
            ->assertJsonPath('paid', true)
            ->assertJsonPath('amount', 11604350)
            ->assertJsonPath('amountMatches', true)
            ->assertJsonPath('refId', '368758056314')
            ->assertJsonPath('card', '610433******9899')
            ->assertJsonPath('canComplete', true);

        $this->postJson("/admin/api/transactions/$id/complete", [])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'خطای گرد شدن مبلغ'])->assertOk()->assertJsonStructure(['success']);

        $this->assertSame(11609350, (int) $user->fresh()->wallet);
        $row = DB::table('payments')->find($id);
        $this->assertSame('Complete', $row->status);
        $this->assertSame('368758056314', $row->refid);
        $this->assertSame('610433******9899', $row->card);
        $this->assertSame('2026-12-15 11:57:37', (string) $row->paid_at);
        $log = json_decode(DB::table('histories')->where('type', 'payment')->where('post_id', $id)->value('detail'), true);
        $this->assertSame(['-4', 'Complete', 11604350], [$log['old_status'], $log['new_status'], $log['amount']]);
        $this->assertSame($admin->id, (int) DB::table('histories')->where('type', 'payment')->where('post_id', $id)->value('admin_id'));

        // Once paid, it can't be completed again and the wallet stays.
        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'دوباره'])->assertStatus(409);
        $this->assertSame(11609350, (int) $user->fresh()->wallet);
        $this->getJson("/admin/api/transactions/$id")->assertJsonPath('can.complete', false);
    }

    public function test_complete_pays_the_order_that_was_waiting_on_the_payment(): void
    {
        $this->actingAsAdmin();
        $user = $this->user(['wallet' => 0]);
        $orderId = $this->order($user, ['type' => 2, 'price' => 1000, 'status' => 'waiting to pay', 'pay_status' => 'waiting to pay']);
        DB::table('order_charges')->insert(['order_id' => $orderId, 'user_id' => $user->id, 'kind' => 'order', 'title' => 'مبلغ سفارش', 'price' => 1000, 'admin_id' => null, 'status' => 'unpaid', 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->bankPayment($user, ['type' => 1, 'order_id' => $orderId, 'status' => '-4', 'price' => 1000]);
        $this->fakeZibal(1, 10000);

        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'بانک تأیید کرده'])->assertOk()->assertJsonPath('orders', [$orderId]);

        $order = DB::table('orders')->find($orderId);
        $this->assertSame(['pending', 'Complete'], [$order->status, $order->pay_status]);
        $this->assertSame(0, (int) $user->fresh()->wallet); // credited, then the order took it
        $this->assertSame('Complete', DB::table('payments')->where('id', $id)->value('status'));
    }

    public function test_complete_is_refused_when_the_bank_did_not_take_the_money_or_the_amount_differs(): void
    {
        $this->actingAsAdmin();
        $user = $this->user();
        $id = $this->bankPayment($user, ['status' => 'failed', 'price' => 50000]);

        $this->fakeZibal(3, null); // cancelled by the buyer
        $this->postJson("/admin/api/transactions/$id/inquire")->assertOk()->assertJsonPath('paid', false)->assertJsonPath('canComplete', false);
        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'x'])->assertStatus(422);

        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeZibal(1, 400000); // 40,000 toman, not 50,000
        $this->postJson("/admin/api/transactions/$id/inquire")->assertOk()->assertJsonPath('amountMatches', false)->assertJsonPath('canComplete', false);
        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'x'])->assertStatus(422);

        $this->assertSame(0, (int) $user->fresh()->wallet);
        $this->assertSame('failed', DB::table('payments')->where('id', $id)->value('status'));
    }

    public function test_a_paid_but_unverified_zibal_payment_is_verified_by_the_check(): void
    {
        $this->actingAsAdmin();
        $id = $this->bankPayment($this->user(), ['status' => '-4', 'price' => 1000]);
        Http::fakeSequence('gateway.zibal.ir/*')
            ->push(['result' => 100, 'status' => 2, 'amount' => 10000])
            ->push(['result' => 100, 'amount' => 10000])
            ->push(['result' => 100, 'status' => 1, 'amount' => 10000, 'refNumber' => '9']);
        $this->postJson("/admin/api/transactions/$id/inquire")->assertOk()->assertJsonPath('paid', true)->assertJsonPath('refId', '9');
        Http::assertSentCount(3);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/v1/verify'));
    }

    public function test_status_change_sets_only_the_status_and_logs_the_reason(): void
    {
        $admin = $this->actingAsAdmin();
        $user = $this->user(['wallet' => 700]);
        $id = $this->bankPayment($user, ['status' => '-4']);

        $this->postJson("/admin/api/transactions/$id/status", ['status' => 'Complete'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->postJson("/admin/api/transactions/$id/status", ['status' => '-3', 'note' => 'x'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson("/admin/api/transactions/$id/status", ['status' => 'Complete', 'note' => 'پرداخت در پنل زیبال دیده شد'])->assertOk();

        $row = DB::table('payments')->find($id);
        $this->assertSame('Complete', $row->status);
        $this->assertNotNull($row->paid_at);
        $this->assertSame(700, (int) $user->fresh()->wallet);
        $this->getJson("/admin/api/transactions/$id")->assertJsonPath('history.0.from', '-4')->assertJsonPath('history.0.to', 'Complete')
            ->assertJsonPath('history.0.reason', 'پرداخت در پنل زیبال دیده شد');

        $this->postJson("/admin/api/transactions/$id/status", ['status' => 'Complete', 'note' => 'x'])->assertStatus(422);
        $this->postJson("/admin/api/transactions/$id/status", ['status' => 'failed', 'note' => 'اشتباه بود'])->assertOk();
        $this->assertSame('failed', DB::table('payments')->where('id', $id)->value('status'));
    }

    public function test_status_change_needs_the_full_transactions_permission_and_complete_the_bank_one(): void
    {
        $user = $this->user();
        $id = $this->bankPayment($user, ['status' => '-4', 'price' => 1000]);

        $this->actingAsAdmin($this->adminWith('bank-transaction'));
        $this->getJson("/admin/api/transactions/$id")->assertOk()->assertJsonPath('can.status', false)->assertJsonPath('can.complete', true);
        $this->postJson("/admin/api/transactions/$id/status", ['status' => 'Complete', 'note' => 'x'])->assertForbidden();

        $this->actingAsAdmin($this->adminWith('moghayerat'));
        $this->postJson("/admin/api/transactions/$id/inquire")->assertForbidden();
        $this->postJson("/admin/api/transactions/$id/complete", ['note' => 'x'])->assertForbidden();
        $this->assertSame('-4', DB::table('payments')->where('id', $id)->value('status'));
    }

    /** A bank payment through the Zibal gateway (test merchant), as GatewayManager::start() leaves it. */
    private function bankPayment(User $user, array $attrs = []): int
    {
        DB::table('payment_gateways')->updateOrInsert(['key' => 'zibal'], ['enabled' => 1, 'sandbox' => 1, 'sort' => 1, 'updated_at' => now()]);
        return $this->payment($user, null, array_merge([
            'type' => 9, 'gate' => 'Bank', 'gateway' => 'zibal', 'authority' => '4978827454', 'details' => 'زیبال', 'refid' => null, 'paid_at' => null,
        ], $attrs));
    }

    private function fakeZibal(int $status, ?int $rial): void
    {
        Http::fake(['gateway.zibal.ir/*' => Http::response(array_filter([
            'result' => 100, 'status' => $status, 'amount' => $rial, 'refNumber' => $status === 1 ? '368758056314' : null,
            'cardNumber' => $status === 1 ? '610433******9899' : null, 'paidAt' => $status === 1 ? '2026-12-15T11:57:37.139000' : null,
        ], fn ($v) => $v !== null))]);
    }

    /** A wallet top-up from a registered card, the way v2\ShopController stores it. */
    private function topUp(User $user, array $attrs = []): int
    {
        $card = DB::table('cards')->insertGetId(['user_id' => $user->id, 'card' => '6037991234565814', 'status' => 1, 'type' => 1, 'created_at' => now(), 'updated_at' => now()]);
        return $this->payment($user, null, array_merge([
            'type' => 3,
            'gate' => 'Bank',
            'card_id' => $card,
            'card' => '603799******5814',
            'price' => 1000000,
            'refid' => '40634157501',
            'details' => 'ZarinPal',
        ], $attrs));
    }

    private function adminWith(string $permission): Admin
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'admin']);
        $admin = $this->admin(false);
        $admin->givePermissionTo($permission);
        return $admin;
    }
}
