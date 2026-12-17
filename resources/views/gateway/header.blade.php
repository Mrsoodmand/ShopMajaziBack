<header class="card" style="border-radius: 0; border-width: 0 0 1px">
    <div class="wrap row">
        <h1>{{ $site->name }}</h1>
        <form method="post" action="{{ route('gateway.logout') }}">@csrf<button class="plain">خروج</button></form>
    </div>
</header>
