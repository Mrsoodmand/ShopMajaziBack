<?php

namespace App\Services;

use App\Http\Controllers\Api\StorefrontAccountController;
use App\Http\Controllers\Payment\CallBackController;
use App\Models\CartCheckout;
use App\Models\History;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Virtual_Products;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Orders whose bank payment didn't go through (cancelled at the bank, refused by verify, paid from another account).
 * They aren't failed: they stay «در انتظار پرداخت» with a kind-"order" charge of their price (admin_id null; support's
 * own unpaid orders have one), so the buyer pays them later from their orders by wallet or card through OrderCharges,
 * like an order support made.
 *
 * - keep():     a single order's bank payment failed.
 * - fromCart(): a cart's bank payment failed: one waiting order per line, made the way its buy endpoint makes it.
 * - requote():  before paying, an automatic order (number, ready Apple ID, Google Voice) is priced again and checked
 *               for stock; a changed price is saved and the buyer asked to pay again, a sold-out one is cancelled.
 * - deliver():  once paid, an automatic order is delivered as the bank callback would (services and the rest are in
 *               support's queue: OrderCharges moves them to «درحال بررسی»).
 * - payFrom():  admin › تراکنش‌ها › تکمیل credited a failed payment to the wallet: its waiting orders are paid from it.
 */
class WaitingOrders
{
    /** Delivered by code once paid: 1 virtual number, 3 ready Apple ID, 6 Google Voice. */
    public const AUTO = [1, AppleIds::READY, 6];

    /** A bank payment for $Order failed: it waits for the buyer instead. Safe to call again. */
    public function keep(Order $Order, string $Reason): void
    {
        DB::transaction(function () use ($Order, $Reason) {
            $Order = Order::lockForUpdate()->find($Order->id);
            if (!$Order || $Order->pay_status === 'Complete' || !in_array($Order->status, ['waiting to pay', 'failed'], true)) {
                return; // paid or moved on meanwhile
            }
            $Old = $Order->status;
            $Order->status = 'waiting to pay';
            $Order->pay_status = 'waiting to pay';
            $Order->save();
            if (!OrderCharge::where('order_id', $Order->id)->where('kind', 'order')->where('status', '!=', 'cancelled')->exists()) {
                OrderCharge::create([
                    'order_id' => $Order->id, 'user_id' => $Order->user_id, 'kind' => 'order',
                    'title' => 'مبلغ سفارش', 'price' => (int)$Order->price, 'admin_id' => null,
                ]);
                $this->history($Order, $Old, 'waiting to pay', "پرداخت بانکی انجام نشد ($Reason)؛ سفارش منتظر پرداخت مشتری است");
            }
        });
    }

    /** Whether $Order waits for a payment the bank didn't complete (not an order support made). */
    public static function bankFailed(Order $Order): bool
    {
        return $Order->status === 'waiting to pay'
            && OrderCharge::where('order_id', $Order->id)->where('kind', 'order')->where('status', 'unpaid')->whereNull('admin_id')->exists();
    }

    /**
     * A cart's bank payment failed: each line becomes a waiting order (priced now, as its buy endpoint would), linked to
     * the checkout. Lines that can't be bought any more are skipped; every line stays in the cart. Runs once per checkout.
     * @return Order[]
     */
    public function fromCart(CartCheckout $Checkout, string $Reason): array
    {
        return Cache::lock('cart-waiting:' . $Checkout->id, 60)->block(20, function () use ($Checkout, $Reason) {
            if (Order::where('checkout_id', $Checkout->id)->exists()) {
                return [];
            }
            $User = User::find($Checkout->user_id);
            if (!$User) {
                return [];
            }
            $Was = Auth::guard('user')->user();
            Auth::guard('user')->setUser($User); // organisation prices follow the buyer
            $Made = [];
            try {
                foreach ($Checkout->items as $Line) {
                    try {
                        $Order = $this->lineOrder($User, (string)$Line['kind'], (array)$Line['payload']);
                    } catch (\Throwable $e) {
                        report($e);
                        $Order = null;
                    }
                    if (!$Order) {
                        continue;
                    }
                    $Night = $Line['payload']['night_call'] ?? null;
                    $Order->checkout_id = $Checkout->id;
                    if ($Night !== null && $Night !== '') {
                        $Order->night_call = (int)filter_var($Night, FILTER_VALIDATE_BOOLEAN);
                    }
                    $Order->save();
                    $this->keep($Order, $Reason);
                    $Made[] = $Order->fresh();
                }
            } finally {
                $Was ? Auth::guard('user')->setUser($Was) : Auth::guard('user')->forgetUser();
            }
            return $Made;
        });
    }

    /**
     * The buyer checks the cart out again: orders still waiting from their earlier failed cart payments are cancelled,
     * so a line isn't bought twice (the lines never left the cart).
     */
    public function supersede(int $UserId): void
    {
        $Checkouts = CartCheckout::where('user_id', $UserId)->whereIn('status', ['failed', 'cancelled'])->pluck('id');
        if ($Checkouts->isEmpty()) {
            return;
        }
        foreach (Order::where('user_id', $UserId)->whereIn('checkout_id', $Checkouts)->where('status', 'waiting to pay')->get() as $Order) {
            DB::transaction(function () use ($Order) {
                $Order = Order::lockForUpdate()->find($Order->id);
                if ($Order->status !== 'waiting to pay' || $Order->pay_status === 'Complete') {
                    return;
                }
                $Order->status = $Order->pay_status = 'failed';
                $Order->save();
                OrderCharge::where('order_id', $Order->id)->where('status', 'unpaid')->update(['status' => 'cancelled']);
                $this->history($Order, 'waiting to pay', 'failed', 'سبد خرید دوباره پرداخت شد؛ این سفارش منتظر کنار رفت');
            });
        }
    }

    /**
     * Before the buyer pays a waiting automatic order: [ok, code, message]. Codes: price_changed (saved; pay again),
     * unavailable (the order is cancelled). Other orders keep their price.
     */
    public function requote(Order $Order): array
    {
        $Charge = OrderCharge::where('order_id', $Order->id)->where('kind', 'order')->where('status', 'unpaid')->whereNull('admin_id')->first();
        $Type = (int)$Order->type;
        if (!$Charge || $Order->status !== 'waiting to pay' || !in_array($Type, self::AUTO, true)) {
            return [true, 'same', ''];
        }
        $Item = OrderItem::where('order_id', $Order->id)->first();
        $Account = app(StorefrontAccountController::class);
        $Price = null;
        if ($Type === 1) {
            $Product = $Item ? Virtual_Products::where('id', $Item->product_id)->where('status', 1)->where('toman_price', '>', 0)
                ->whereIn('type', VirtualNumberOffers::sellingTypes())->first() : null;
            $Price = $Product ? Pricing::chargePrice($Product) : null;
        } elseif ($Type === AppleIds::READY) {
            [$Spec, $Fail] = $Account->appleIdSpec(new Request(['kind' => 'ready', 'qty' => (int)optional($Item)->detail]), app(AppleIds::class));
            $Price = $Fail ? null : (int)$Spec['price'];
        } else {
            $Detail = $Item ? (json_decode((string)$Item->detail, true) ?: []) : [];
            if (!isset($Detail['numberland_id'])) {
                return [true, 'same', '']; // a pre-order or an old-site number: its price stands
            }
            [$Number, $Fail] = $Account->googleVoiceNumber(new Request(['id' => $Detail['numberland_id']]), app(GoogleVoiceNumbers::class));
            $Price = $Fail ? null : (int)$Number['price'];
        }

        if (!$Price) {
            DB::transaction(function () use ($Order) {
                $Order = Order::lockForUpdate()->find($Order->id);
                $Order->status = $Order->pay_status = 'failed';
                $Order->save();
                OrderCharge::where('order_id', $Order->id)->where('status', 'unpaid')->update(['status' => 'cancelled']);
                $this->history($Order, 'waiting to pay', 'failed', 'موقع پرداخت دیگر موجود نبود؛ سفارش لغو شد');
            });
            return [false, 'unavailable', 'این مورد دیگر موجود نیست و سفارشش لغو شد. از صفحه خرید می‌توانید دوباره انتخاب کنید.'];
        }
        if ($Price !== (int)$Charge->price) {
            DB::transaction(function () use ($Order, $Charge, $Item, $Price) {
                $Old = (int)$Charge->price;
                $Charge->update(['price' => $Price]);
                Order::where('id', $Order->id)->update(['price' => $Price]);
                if ($Item) {
                    $Item->price = $Price;
                    $Item->save();
                }
                $this->history($Order, 'waiting to pay', 'waiting to pay', 'قیمت موقع پرداخت به‌روز شد: ' . number_format($Old) . ' ← ' . number_format($Price) . ' تومان');
            });
            return [false, 'price_changed', 'قیمت این سفارش تغییر کرده و الان ' . number_format($Price) . ' تومان است. اگر موافقید، دوباره پرداخت کنید.'];
        }
        return [true, 'same', ''];
    }

    /** A paid automatic order is delivered the way the bank callback delivers it. Runs once per order. */
    public function deliver(Order $Order): void
    {
        $Type = (int)$Order->type;
        if (!in_array($Type, self::AUTO, true)) {
            return;
        }
        Cache::lock('waiting-deliver:' . $Order->id, 60)->block(30, function () use ($Order, $Type) {
            $Order = $Order->fresh();
            if ($Order->pay_status !== 'Complete' || $Order->status !== 'pending' || Cache::has('waiting-delivered:' . $Order->id)) {
                return;
            }
            Cache::put('waiting-delivered:' . $Order->id, 1, now()->addDay());
            $Detail = json_decode((string)optional(OrderItem::where('order_id', $Order->id)->first())->detail, true) ?: [];
            if ($Type === 6 && !empty($Detail['preorder']) && !isset($Detail['numberland_id'])) {
                // A Google Voice pre-order: GoogleVoiceNumbers::preorderPaid() moves it on from «در انتظار پرداخت» only.
                Order::where('id', $Order->id)->update(['status' => 'waiting to pay']);
                $Order = $Order->fresh();
            }
            $Was = Auth::guard('user')->user();
            Auth::guard('user')->setUser(User::find($Order->user_id)); // the callbacks give the order to the signed-in user
            try {
                $Callback = app(CallBackController::class);
                $Response = ['data' => ['ref_id' => null]];
                match ($Type) {
                    1 => $Callback->VirtualNumberCallBack($Order),
                    AppleIds::READY => $Callback->NormalAppleId($Order, $Response),
                    6 => $Callback->GoogleVoiceCallBack($Order, $Response),
                };
            } catch (\Throwable $e) {
                report($e);
            } finally {
                $Was ? Auth::guard('user')->setUser($Was) : Auth::guard('user')->forgetUser();
            }
        });
    }

    /**
     * Admin › تکمیل put a failed bank payment's amount in the wallet: pay the orders that were waiting on it from there
     * and deliver them. Virtual numbers are left waiting (a number works for minutes only; the buyer pays it when
     * they're ready) and the money stays in the wallet. Returns the orders paid.
     * @return int[]
     */
    public function payFrom(Payment $Payment): array
    {
        $Orders = $Payment->order_id
            ? Order::where('id', $Payment->order_id)->get()
            : (($Checkout = CartCheckout::where('payment_id', $Payment->id)->first()) ? Order::where('checkout_id', $Checkout->id)->orderBy('id')->get() : collect());
        $Charges = app(OrderCharges::class);
        $Paid = [];
        foreach ($Orders as $Order) {
            if ((int)$Order->type === 1 || !self::bankFailed($Order)) {
                continue;
            }
            [$Ok] = $Charges->pay(User::find($Order->user_id), $Order);
            if ($Ok) {
                $this->deliver($Order);
                $Paid[] = (int)$Order->id;
            }
        }
        return $Paid;
    }

    /* The order a cart line's buy endpoint would make, unpaid and without its bank payment. */
    private function lineOrder(User $User, string $Kind, array $Payload): ?Order
    {
        $Account = app(StorefrontAccountController::class);
        $Made = null;
        $Spec = null;
        switch ($Kind) {
            case 'service':
            case 'subscription':
                $Service = $Kind === 'service' ? app(VirtualServiceOrders::class) : app(AccountOrders::class);
                [$Spec, $Error] = $Service->spec($Payload);
                if (!$Error) {
                    $Made = $Service->createOrder($User, $Spec);
                }
                break;
            case 'apple_id':
                [$Spec, $Fail] = $Account->appleIdSpec(new Request($Payload), app(AppleIds::class));
                if (!$Fail) {
                    $Made = app(AppleIds::class)->createOrder($User, $Spec['type'], $Spec['qty'], $Spec['price'], $Spec['details']);
                }
                break;
            case 'google_voice':
                [$Number, $Fail] = $Account->googleVoiceNumber(new Request($Payload), app(GoogleVoiceNumbers::class));
                if (!$Fail) {
                    $Made = app(GoogleVoiceNumbers::class)->bankOrder($User, $Number);
                }
                break;
        }
        if (!$Made) {
            return null;
        }
        [$Order, $Unsent] = $Made;
        if ($Spec) {
            Organizations::stamp($Order, $Spec);
        }
        $Unsent->delete(); // never went to the bank: the cart's own payment is the one that failed
        $Order = $Order->fresh();
        $Order->pay_id = null;
        $Order->save();
        return $Order;
    }

    private function history(Order $Order, ?string $From, ?string $To, string $Reason): void
    {
        $H = new History();
        $H->type = 'order';
        $H->post_id = $Order->id;
        $H->detail = json_encode(['old_status' => $From, 'new_status' => $To, 'detail' => $Reason, 'changed_by' => null, 'changed_date' => Carbon::now()], JSON_UNESCAPED_UNICODE);
        $H->admin_id = null;
        $H->save();
    }
}
