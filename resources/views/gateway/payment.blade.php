@extends('gateway.layout')
@section('title', 'جزئیات تراکنش')

@section('body')
@include('gateway.header')
<main class="wrap narrow">
    <p><a href="{{ route('gateway.payments') }}">بازگشت به تراکنش‌ها</a></p>
    @include('gateway.notes')

    <div class="card">
        <div class="pad row">
            <strong class="big">{{ number_format($payment->toman()) }} تومان</strong>
            <span><span class="muted">تایید درگاه:</span> @include('gateway.verified')</span>
        </div>
        <table style="white-space: normal">
            <tbody>
            @foreach ([
                'شماره سفارش' => $payment->order_id,
                'کاربر' => $payment->user_id,
                'توضیحات' => $payment->description,
                'درگاه' => config("external_gateway.gateways.{$payment->gateway}"),
                'تاریخ ثبت' => \App\Support\JalaliDate::format($payment->created_at),
                'تاریخ تایید' => \App\Support\JalaliDate::format($payment->verified_at),
                'کد رهگیری' => $payment->ref,
                'شماره کارت' => $payment->card,
                'شناسه تراکنش' => $payment->uid,
            ] as $label => $value)
                <tr><th scope="row">{{ $label }}</th><td style="overflow-wrap: anywhere"><bdi>{{ $value ?? '-' }}</bdi></td></tr>
            @endforeach
            </tbody>
        </table>

        @if (!$payment->isPaid() && $payment->track_id)
            <form class="pad" method="post" action="{{ route('gateway.payment.verify', $payment->id) }}">
                @csrf
                <p class="muted">اگر مشتری پرداخت کرده ولی نتیجه ثبت نشده، آن را از درگاه بپرسید. سفارش در سایت شما خودکار تغییر نمی‌کند.</p>
                <button>بررسی و تایید پرداخت</button>
            </form>
        @endif
    </div>
</main>
@endsection
