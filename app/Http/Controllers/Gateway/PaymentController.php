<?php

namespace App\Http\Controllers\Gateway;

use App\Http\Controllers\Controller;
use App\Services\ExternalGateway\BankGateway;
use App\Support\JalaliDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** External gateway panel (/gateway): a site's own payments. Every query starts from the signed-in site. */
class PaymentController extends Controller
{
    private const STATUSES = ['paid' => [1, 2], 'failed' => [-1], 'open' => [0]];

    public function index(Request $request)
    {
        $site = Auth::guard('gateway')->user();
        $search = trim((string) $request->query('search'));
        $from = JalaliDate::parseDay($request->query('from'));
        $to = JalaliDate::parseDay($request->query('to'));
        $status = (string) $request->query('status');
        $status = isset(self::STATUSES[$status]) ? $status : '';

        $query = $site->payments()
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<', $to->copy()->addDay()))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('order_id', $search)->orWhere('user_id', $search)->orWhere('ref', $search)
                ->orWhere('uid', $search)->orWhere('track_id', $search)));

        // Counted before the status filter, so every tab keeps its number.
        $totals = (clone $query)->toBase()->selectRaw(
            'COUNT(*) as total,
             SUM(CASE WHEN status IN (1, 2) THEN 1 ELSE 0 END) as paid,
             SUM(CASE WHEN status = -1 THEN 1 ELSE 0 END) as failed,
             SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) as open_count,
             SUM(CASE WHEN status IN (1, 2) THEN amount ELSE 0 END) as paid_amount'
        )->first();

        return view('gateway.payments', [
            'site' => $site,
            'payments' => $query->when($status !== '', fn ($q) => $q->whereIn('status', self::STATUSES[$status]))
                ->orderByDesc('id')->paginate(30)->withQueryString(),
            'totals' => $totals,
            'status' => $status,
            'filters' => [
                'search' => $search,
                'from' => $from ? $request->query('from') : '',
                'to' => $to ? $request->query('to') : '',
            ],
            'badDate' => ($request->query('from') && !$from) || ($request->query('to') && !$to),
        ]);
    }

    public function show($id)
    {
        $site = Auth::guard('gateway')->user();

        return view('gateway.payment', ['site' => $site, 'payment' => $site->payments()->findOrFail($id)]);
    }

    /** Leaves the status at 1, so the site's own API call still gets its first-time answer. */
    public function verify(BankGateway $bank, $id)
    {
        $payment = Auth::guard('gateway')->user()->payments()->findOrFail($id);
        $back = redirect()->route('gateway.payment', $payment->id);

        if ($payment->isPaid()) {
            return $back->with('success', 'این پرداخت قبلاً تایید شده است.');
        }

        $result = $bank->verify($payment);
        if (!$result['ok']) {
            return $back->withErrors(['verify' => $result['message']]);
        }

        $payment->markPaid($result);

        return $back->with('success', 'پرداخت با درگاه بررسی و تایید شد.');
    }
}
