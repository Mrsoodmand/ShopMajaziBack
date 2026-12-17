<?php

namespace App\Services\ExternalGateway;

use App\Models\GatewayPayment;
use App\Services\Payments\GatewayManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * External gateway: ZarinPal and Zibal for partner sites' payments (config/external_gateway.php). Separate from the
 * shop's own GatewayManager flow, but it takes the shop's merchant codes from it unless .env sets others.
 * To add a gateway: a config entry, an open and a verify method, a callback rule.
 */
class BankGateway
{
    private const UNREACHABLE = 'ارتباط با درگاه برقرار نشد. دوباره تلاش کنید.';

    public function __construct(private GatewayManager $shopGateways)
    {
    }

    /** .env first, then the merchant saved in admin › درگاه‌های پرداخت (its real one, not the test merchant). */
    public function merchant(string $gateway): ?string
    {
        if ($own = config("external_gateway.{$gateway}_merchant")) {
            return $own;
        }
        $row = $this->shopGateways->rows()->firstWhere('key', $gateway);
        if ($row && $row->merchant) {
            return $row->merchant;
        }

        return $gateway === 'zarinpal' ? (config('services.zarinpal.merchant_id') ?: null) : null;
    }

    /** @return array{ok: bool, message: string} */
    public function open(GatewayPayment $payment): array
    {
        if (!$this->merchant($payment->gateway)) {
            return ['ok' => false, 'message' => 'مرچنت درگاه تنظیم نشده است.'];
        }

        return $payment->gateway === 'zibal' ? $this->openZibal($payment) : $this->openZarinpal($payment);
    }

    /**
     * `unreachable` means no answer, which says nothing about the payment.
     *
     * @return array{ok: bool, unreachable: bool, message: string, ref: ?string, card: ?string}
     */
    public function verify(GatewayPayment $payment): array
    {
        if (!$payment->track_id) {
            return $this->rejected('تراکنش در درگاه ثبت نشده است.');
        }

        return $payment->gateway === 'zibal' ? $this->verifyZibal($payment) : $this->verifyZarinpal($payment);
    }

    private function openZarinpal(GatewayPayment $payment): array
    {
        $json = $this->post('https://api.zarinpal.com/pg/v4/payment/request.json', [
            'merchant_id' => $this->merchant('zarinpal'),
            'amount' => $payment->amount,
            'description' => "بابت تراکنش {$payment->id}",
            'callback_url' => route('external.callback', 'zarinpal'),
        ]);

        $authority = $json['data']['authority'] ?? null;
        if ((int) ($json['data']['code'] ?? 0) !== 100 || !$authority) {
            return $this->notOpened($json, 'زرین‌پال', $json['errors']['code'] ?? 0);
        }

        return $this->opened($payment, $authority, "https://www.zarinpal.com/pg/StartPay/{$authority}");
    }

    private function verifyZarinpal(GatewayPayment $payment): array
    {
        $json = $this->post('https://api.zarinpal.com/pg/v4/payment/verify.json', [
            'merchant_id' => $this->merchant('zarinpal'),
            'amount' => $payment->amount,
            'authority' => $payment->track_id,
        ]);

        if ($json === null) {
            return $this->unreachable();
        }

        // 100 = verified now, 101 = verified earlier
        if (!in_array((int) ($json['data']['code'] ?? 0), [100, 101], true)) {
            $code = (int) ($json['errors']['code'] ?? 0);

            return $this->rejected($code === -51 ? 'پرداخت انجام نشده یا ناموفق بوده است.' : "خطای زرین‌پال ({$code})");
        }

        return $this->paid($json['data']['ref_id'] ?? null, $json['data']['card_pan'] ?? null);
    }

    private function openZibal(GatewayPayment $payment): array
    {
        $json = $this->post('https://gateway.zibal.ir/v1/request', [
            'merchant' => $this->merchant('zibal'),
            'amount' => $payment->amount,
            'callbackUrl' => route('external.callback', 'zibal'),
            'orderId' => $payment->uid,
            'description' => "بابت تراکنش {$payment->id}",
        ]);

        $trackId = $json['trackId'] ?? null;
        if ((int) ($json['result'] ?? 0) !== 100 || !$trackId) {
            return $this->notOpened($json, 'زیبال', $json['result'] ?? 0);
        }

        return $this->opened($payment, $trackId, "https://gateway.zibal.ir/start/{$trackId}");
    }

    private function verifyZibal(GatewayPayment $payment): array
    {
        $json = $this->post('https://gateway.zibal.ir/v1/verify', [
            'merchant' => $this->merchant('zibal'),
            'trackId' => $payment->track_id,
        ]);

        if ($json === null) {
            return $this->unreachable();
        }

        // 100 = verified now, 201 = verified earlier
        $result = (int) ($json['result'] ?? 0);
        if (!in_array($result, [100, 201], true)) {
            return $this->rejected($result === 202 ? 'پرداخت انجام نشده یا ناموفق بوده است.' : "خطای زیبال ({$result})");
        }
        if (isset($json['amount']) && (int) $json['amount'] !== $payment->amount) {
            return $this->rejected('مبلغ پرداخت‌شده با مبلغ تراکنش یکسان نیست.');
        }

        return $this->paid($json['refNumber'] ?? null, $json['cardNumber'] ?? null);
    }

    private function post(string $url, array $payload): ?array
    {
        try {
            $response = Http::acceptJson()->timeout(30)->post($url, $payload);
        } catch (ConnectionException $e) {
            return null;
        }

        $json = $response->json();

        return $response->serverError() || !is_array($json) ? null : $json;
    }

    private function opened(GatewayPayment $payment, $trackId, string $url): array
    {
        $payment->update(['track_id' => (string) $trackId, 'payment_url' => $url]);

        return ['ok' => true, 'message' => ''];
    }

    private function notOpened(?array $json, string $name, $code): array
    {
        return ['ok' => false, 'message' => $json === null ? self::UNREACHABLE : "خطای {$name} ({$code})"];
    }

    private function paid($ref, $card): array
    {
        return ['ok' => true, 'unreachable' => false, 'message' => '', 'ref' => $ref === null ? null : (string) $ref, 'card' => $card];
    }

    private function rejected(string $message): array
    {
        return ['ok' => false, 'unreachable' => false, 'message' => $message, 'ref' => null, 'card' => null];
    }

    private function unreachable(): array
    {
        return ['unreachable' => true] + $this->rejected(self::UNREACHABLE);
    }
}
