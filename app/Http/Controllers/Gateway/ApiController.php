<?php

namespace App\Http\Controllers\Gateway;

use App\Http\Controllers\Controller;
use App\Models\GatewayPayment;
use App\Services\ExternalGateway\BankGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** External gateway: the API partner sites call, and the address the banks return customers to (routes/gateway_api.php). */
class ApiController extends Controller
{
    public function __construct(private BankGateway $bank)
    {
    }

    public function open(Request $request)
    {
        $site = $request->attributes->get('gateway_site');

        $validator = Validator::make($request->all(), [
            'price' => 'required|integer|min:1000|max:200000000', // toman
            'callback' => ['required', 'url', 'max:500', function ($attribute, $value, $fail) use ($site) {
                if (!in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true) || !$site->ownsUrl($value)) {
                    $fail('callback must be on your registered domain.');
                }
            }],
            'paymentId' => 'required|string|max:100',
            'userId' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:250',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => -1, 'message' => $validator->errors()->first()], 422);
        }

        $payment = $site->payments()->create([
            'uid' => (string) Str::uuid(),
            'gateway' => $site->gateway,
            'amount' => (int) $request->input('price') * 10,
            'status' => 0,
            'order_id' => $request->input('paymentId'),
            'user_id' => $request->input('userId'),
            'description' => $request->input('description'),
            'callback' => $request->input('callback'),
        ]);

        $result = $this->bank->open($payment);
        if (!$result['ok']) {
            $payment->update(['status' => -1]);

            return response()->json(['status' => -1, 'message' => $result['message']], 502);
        }

        return response()->json(['payment_id' => $payment->uid, 'url' => route('external.pay', $payment->uid)]);
    }

    public function pay($uid)
    {
        $payment = GatewayPayment::where('uid', $uid)->whereNotNull('payment_url')->firstOrFail();

        return redirect()->away($payment->isPaid() ? $this->returnUrl($payment) : $payment->payment_url);
    }

    /**
     * The bank sends the customer here. Nothing is confirmed at this point:
     * the site does that with verify().
     */
    public function callback(Request $request, string $gateway)
    {
        [$trackId, $bankSaysPaid] = $gateway === 'zibal'
            ? [$request->input('trackId'), (string) $request->input('success') === '1']
            : [$request->input('Authority'), $request->input('Status') === 'OK'];

        abort_unless($trackId, 400);

        $payment = GatewayPayment::where('gateway', $gateway)->where('track_id', (string) $trackId)->firstOrFail();

        if (!$bankSaysPaid) {
            GatewayPayment::whereKey($payment->id)->where('status', 0)->update(['status' => -1]);
            $payment->refresh();
        }

        return redirect()->away($this->returnUrl($payment));
    }

    /**
     * The first successful answer has data.status 1 and every later one 2, so
     * a site can deliver exactly once.
     */
    public function verify(Request $request)
    {
        $site = $request->attributes->get('gateway_site');
        $payment = $site->payments()->where('uid', (string) $request->input('id'))->first();

        if (!$payment) {
            return response()->json(['status' => -1, 'message' => 'تراکنش یافت نشد'], 404);
        }

        if (!$payment->isPaid()) {
            $result = $this->bank->verify($payment);

            if (!$result['ok']) {
                $status = $result['unreachable'] ? 0 : -1;

                return response()->json([
                    'status' => $status,
                    'message' => $result['message'],
                    'data' => ['payment_id' => $payment->uid, 'status' => $status],
                ], $result['unreachable'] ? 503 : 400);
            }

            $payment->markPaid($result);
        }

        $first = $payment->claim();

        return response()->json([
            'status' => 1,
            'message' => $first ? 'تراکنش تایید شد' : 'تراکنش قبلا تایید شده',
            'data' => [
                'payment_id' => $payment->uid,
                'order_id' => $payment->order_id,
                'status' => $first ? 1 : 2,
                'price' => $payment->toman(),
                'ref' => $payment->ref,
                'card' => $payment->card,
            ],
        ]);
    }

    private function returnUrl(GatewayPayment $payment): string
    {
        return $payment->callback . (str_contains($payment->callback, '?') ? '&' : '?') . http_build_query([
            'payment_id' => $payment->order_id,
            'uid' => $payment->uid,
            'status' => $payment->status === -1 ? -1 : 0, // a hint; only verify is proof
        ]);
    }
}
