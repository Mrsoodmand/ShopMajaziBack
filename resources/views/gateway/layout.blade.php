{{-- External gateway panel (/gateway): partner sites see their payments here. --}}
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') - درگاه پرداخت</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/rastikerdar/vazirmatn@v33.003/Vazirmatn-font-face.css">
    <style>
        :root { --bg: #f5f7fa; --card: #fff; --text: #1f2937; --muted: #667085; --line: #e4e7ec; --main: #1d4ed8;
            --ok: #067647; --ok-bg: #ecfdf3; --bad: #b42318; --bad-bg: #fef3f2; --wait: #475467; --wait-bg: #f2f4f7; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.8 Vazirmatn, Tahoma, sans-serif; }
        a { color: var(--main); text-decoration: none; }
        input, select, button, .btn { font: inherit; border-radius: 8px; padding: 7px 12px; }
        input:not([type=checkbox]), select { border: 1px solid #cfd4dc; background: #fff; color: inherit; width: 100%; }
        button, .btn { border: 1px solid var(--main); background: var(--main); color: #fff; cursor: pointer; display: inline-block; }
        .plain { background: transparent; color: var(--text); border-color: var(--line); }
        :focus-visible { outline: 2px solid var(--main); outline-offset: 2px; }
        label { display: block; font-size: 13px; margin-bottom: 4px; }
        h1 { font-size: 18px; margin: 0; }
        .wrap { max-width: 1200px; margin: 0 auto; padding: 16px; }
        .narrow { max-width: 640px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; margin-bottom: 16px; }
        .pad { padding: 20px; }
        .row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .field { margin-bottom: 14px; }
        .big { font-size: 24px; display: block; }
        .muted { color: var(--muted); font-size: 13px; }
        .ltr { direction: ltr; unicode-bidi: isolate; }
        .note { border-radius: 8px; padding: 8px 12px; margin-bottom: 16px; overflow-wrap: anywhere; }
        .badge { border-radius: 99px; padding: 2px 10px; font-size: 12px; white-space: nowrap; }
        .ok { color: var(--ok); background: var(--ok-bg); } .bad { color: var(--bad); background: var(--bad-bg); } .wait { color: var(--wait); background: var(--wait-bg); }
        .filters { display: grid; grid-template-columns: 2fr 1fr 1fr auto; gap: 12px; align-items: end; }
        .tabs { display: flex; gap: 8px; margin-bottom: 12px; flex-wrap: wrap; }
        .tabs a { border: 1px solid var(--line); background: var(--card); color: var(--text); border-radius: 99px; padding: 4px 14px; }
        .tabs a[aria-current] { background: var(--main); border-color: var(--main); color: #fff; }
        .scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; font-variant-numeric: tabular-nums; }
        th, td { text-align: right; padding: 10px 14px; border-bottom: 1px solid var(--line); }
        th { font-weight: 500; color: var(--muted); font-size: 13px; }
        tbody tr:last-child td { border-bottom: 0; }
        @media (max-width: 760px) { .filters { grid-template-columns: 1fr 1fr; } .filters > :first-child, .filters > :last-child { grid-column: 1 / -1; } }
    </style>
</head>
<body>
@yield('body')
</body>
</html>
