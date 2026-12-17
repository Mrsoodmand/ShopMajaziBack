@extends('gateway.layout')
@section('title', 'ورود')

@section('body')
<main class="wrap" style="max-width: 400px; padding-top: 18vh">
    <form class="card pad" method="post" action="{{ route('gateway.login') }}">
        @csrf
        <h1>پنل درگاه پرداخت</h1>
        <p class="muted">برای دیدن تراکنش‌های سایت خود وارد شوید.</p>
        @include('gateway.notes')
        <div class="field">
            <label for="username">نام کاربری</label>
            <input id="username" name="username" class="ltr" value="{{ old('username') }}" autocomplete="username" required autofocus>
        </div>
        <div class="field">
            <label for="password">رمز عبور</label>
            <input id="password" name="password" type="password" class="ltr" autocomplete="current-password" required>
        </div>
        <button style="width: 100%">ورود</button>
    </form>
</main>
@endsection
