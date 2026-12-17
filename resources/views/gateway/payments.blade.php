@extends('gateway.layout')
@section('title', 'تراکنش‌ها')

@php
    $tabs = [
        '' => ['همه', $totals->total],
        'paid' => ['موفق', $totals->paid],
        'failed' => ['ناموفق', $totals->failed],
        'open' => ['پرداخت‌نشده', $totals->open_count],
    ];
    $labels = [1 => ['موفق', 'ok'], 2 => ['موفق', 'ok'], -1 => ['ناموفق', 'bad'], 0 => ['پرداخت‌نشده', 'wait']];
    $active = array_filter($filters, 'strlen');
@endphp

@section('body')
@include('gateway.header')
<main class="wrap">
    <div class="card pad">
        <span class="muted">{{ $active ? 'جمع پرداخت‌های موفق در این جستجو' : 'جمع پرداخت‌های موفق' }}</span>
        <strong class="big">{{ number_format(intdiv((int) $totals->paid_amount, 10)) }} تومان</strong>
    </div>

    <form class="card pad filters" method="get">
        @if ($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
        <div><label for="search">جستجو</label><input id="search" name="search" value="{{ $filters['search'] }}" placeholder="شماره سفارش، کاربر یا کد رهگیری"></div>
        <div><label for="from">از تاریخ</label><input id="from" name="from" class="ltr" value="{{ $filters['from'] }}" placeholder="1405/09/01"></div>
        <div><label for="to">تا تاریخ</label><input id="to" name="to" class="ltr" value="{{ $filters['to'] }}" placeholder="1405/09/30"></div>
        <div>
            <button>جستجو</button>
            @if ($active)<a class="btn plain" href="{{ route('gateway.payments', array_filter(['status' => $status])) }}">پاک کردن</a>@endif
        </div>
    </form>

    @if ($badDate)<div class="note bad" role="alert">تاریخ را به شکل 1405/09/25 وارد کنید.</div>@endif

    <nav class="tabs" aria-label="وضعیت">
        @foreach ($tabs as $key => [$label, $count])
            <a href="{{ route('gateway.payments', array_filter($active + ['status' => $key], 'strlen')) }}" @if ($status === (string) $key) aria-current="page" @endif>{{ $label }} ({{ number_format((int) $count) }})</a>
        @endforeach
    </nav>

    <div class="card scroll">
        @if ($payments->isEmpty())
            <p class="pad muted" style="text-align: center">تراکنشی پیدا نشد.</p>
        @else
            <table>
                <thead><tr><th>تاریخ</th><th>مبلغ (تومان)</th><th>وضعیت</th><th>تایید درگاه</th><th></th><th>شماره سفارش</th><th>کاربر</th><th>کد رهگیری</th><th>کارت</th></tr></thead>
                <tbody>
                @foreach ($payments as $payment)
                    @php [$label, $class] = $labels[$payment->status]; @endphp
                    <tr>
                        <td><bdi class="ltr">{{ \App\Support\JalaliDate::format($payment->created_at) }}</bdi></td>
                        <td>{{ number_format($payment->toman()) }}</td>
                        <td><span class="badge {{ $class }}">{{ $label }}</span></td>
                        <td>@include('gateway.verified')</td>
                        <td><a href="{{ route('gateway.payment', $payment->id) }}">جزئیات</a></td>
                        <td><bdi>{{ $payment->order_id }}</bdi></td>
                        <td><bdi>{{ $payment->user_id ?? '-' }}</bdi></td>
                        <td><bdi>{{ $payment->ref ?? '-' }}</bdi></td>
                        <td><bdi class="ltr">{{ $payment->card ?? '-' }}</bdi></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if ($payments->hasPages())
        <nav class="row" style="justify-content: center" aria-label="صفحه‌ها">
            @if ($payments->previousPageUrl())<a href="{{ $payments->previousPageUrl() }}">قبلی</a>@endif
            <span class="muted">صفحه {{ $payments->currentPage() }} از {{ $payments->lastPage() }}</span>
            @if ($payments->nextPageUrl())<a href="{{ $payments->nextPageUrl() }}">بعدی</a>@endif
        </nav>
    @endif
</main>
@endsection
