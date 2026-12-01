<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AdminApi;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Product;
use App\Services\AccountCategories;
use App\Services\AccountOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Foreign accounts and subscriptions for the React admin: products of type "accounts" with their plans
 * (plans.type = accounts). Saved in the old admin's shapes: `detail` JSON (name, type 1 = with plans, price_type
 * 1 = dollar / 0 = toman, texts, meta, image_gallery, seo), `filds` [{type text|select_box, title, col, filed_name,
 * select_value}], `notes` {label: value}. The old site (v2\AccountsController, site-v2/accounts) reads them unchanged.
 */
class AccountApiController extends Controller
{
    public const MENU_LIMIT = 6;

    use AdminApi;

    public function index(Request $request)
    {
        $search = trim((string) $request->input('q', ''));
        $query = Product::where('type', 'accounts');
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('faName', 'LIKE', "%$search%")->orWhere('slug', 'LIKE', "%$search%"));
        }
        $products = $query->orderByDesc('status')->orderByDesc('id')->get();
        $plans = Plan::where('type', 'accounts')->whereIn('product_id', $products->pluck('id'))
            ->select('product_id', DB::raw('count(*) as total'), DB::raw('sum(status = 1) as live'))->groupBy('product_id')->get()->keyBy('product_id');

        return response()->json([
            'accounts' => $products->map(function (Product $p) use ($plans) {
                $d = $this->decode($p->detail);
                return [
                    'id' => $p->id,
                    'name' => (string) ($d['name'] ?? $p->faName),
                    'slug' => (string) $p->slug,
                    'image' => $d['image_gallery'] ?? null,
                    'live' => (int) $p->status === 1,
                    'currency' => (string) ($d['price_type'] ?? '1') === '0' ? 'toman' : 'dollar',
                    'plans' => (int) ($plans[$p->id]->total ?? 0),
                    'livePlans' => (int) ($plans[$p->id]->live ?? 0),
                    'updatedAt' => $this->jdate($p->updated_at),
                ];
            })->values(),
        ]);
    }

    /** What a new account's editor needs before its first save: the rates its price previews and «مبلغ دلخواه» use. */
    public function defaults()
    {
        return response()->json(['account' => $this->rates()]);
    }

    /** The rates the editor previews prices with, and the currencies «مبلغ دلخواه» may offer. */
    private function rates(): array
    {
        return [
            // The category select (admin › دسته‌بندی‌ها); '' = «سایر».
            'categories' => collect(AccountCategories::all())->map(fn ($c) => ['slug' => $c['slug'], 'name' => $c['name']])->values(),
            'amountCurrencies' => collect(AccountOrders::AMOUNT_CURRENCIES)->map(fn ($c, $id) => [
                'id' => $id, 'name' => $c['name'], 'sign' => $c['sign'], 'market' => (int) round(\App\Services\Pricing::market($id)),
                'profit' => (float) \App\Services\Pricing::currencyProfit($id),
            ])->values(),
            'pricing' => [
                'marketDollar' => (int) round(\App\Services\Pricing::market(\App\Services\Pricing::DOLLAR)),
                'dollarProfit' => (float) \App\Services\Pricing::currencyProfit(\App\Services\Pricing::DOLLAR),
            ],
        ];
    }

    public function show($id)
    {
        $p = Product::where('type', 'accounts')->find($id);
        if (!$p) {
            return $this->missing('این اکانت پیدا نشد.');
        }
        $d = $this->decode($p->detail);
        $notes = $this->decode($p->notes);

        return response()->json(['account' => $this->rates() + [
            'id' => $p->id,
            'name' => (string) ($d['name'] ?? $p->faName),
            'slug' => (string) $p->slug,
            'live' => (int) $p->status === 1,
            'withPlans' => (string) ($d['type'] ?? '1') !== '0',
            // «مبلغ دلخواه» (plans off): the currencies the buyer may pick, each with its min and max.
            'amount' => collect(AccountOrders::amountRules($d))->map(fn ($r) => [
                'currency' => $r['currency'], 'min' => $this->plain($r['min']), 'max' => $this->plain($r['max']),
            ])->values(),
            'currency' => (string) ($d['price_type'] ?? '1') === '0' ? 'toman' : 'dollar',
            'commission' => $p->commission !== null ? (string) $p->commission : '',
            // Its own profit on the market dollar ('' = the dollar's profit), and what the editor previews with.
            'profit' => $p->profit_percent !== null ? rtrim(rtrim((string) $p->profit_percent, '0'), '.') : '',
            'short' => (string) ($d['short_detail'] ?? ''),
            'content' => (string) ($d['long_detail'] ?? ''),
            'image' => (string) ($d['image_gallery'] ?? ''),
            'metaTitle' => (string) ($d['meta_title'] ?? ''),
            'metaDesc' => (string) ($d['meta_desc'] ?? ''),
            'headHtml' => (string) ($d['seo'] ?? ''),
            // What the storefront (/accounts) shows; empty = AccountOrders guesses from the old fields.
            'enName' => (string) ($d['en_name'] ?? ''),
            'tagline' => (string) ($d['tagline'] ?? ''),
            'taglineEn' => (string) ($d['tagline_en'] ?? ''),
            'category' => (string) ($d['category'] ?? ''),
            'color' => (string) ($d['color'] ?? ''),
            'activation' => (string) ($d['activation'] ?? ''),
            'delivery' => (string) ($d['delivery'] ?? ''),
            'deliveryEn' => (string) ($d['delivery_en'] ?? ''),
            'popular' => !empty($d['popular']),
            'inMenu' => (bool) $p->in_menu,
            'onHome' => (bool) $p->on_home,
            'sort' => $p->sort !== null ? (string) $p->sort : '',
            'fields' => collect($this->decode($p->filds))->map(fn ($f) => [
                'name' => (string) ($f['filed_name'] ?? ''),
                'title' => (string) ($f['title'] ?? ''),
                'type' => ($f['type'] ?? 'text') === 'select_box' ? 'select' : 'text',
                'options' => ($f['type'] ?? '') === 'select_box'
                    ? array_values(array_filter(array_map('trim', explode(',', (string) ($f['select_value'] ?? ''))))) : [],
                'width' => (string) ($f['col'] ?? ''),
            ])->values(),
            'notes' => collect($notes)->map(fn ($v, $k) => ['label' => (string) $k, 'value' => (string) $v])->values(),
            // Add-on questions (AccountOrders::addons): amounts as typed, in 'usd' or 'toman'.
            'addons' => collect(\App\Services\AccountOrders::addons($p))->map(fn ($a) => [
                'id' => $a['id'], 'question' => $a['question'], 'questionEn' => $a['question_en'],
                'options' => collect($a['options'])->map(fn ($o) => [
                    'id' => $o['id'], 'label' => $o['label'], 'labelEn' => $o['label_en'],
                    'amount' => $o['amount'] > 0 ? rtrim(rtrim(number_format($o['amount'], 2, '.', ''), '0'), '.') : '', 'currency' => $o['currency'],
                ])->values(),
            ])->values(),
            'plans' => Plan::where('product_id', $p->id)->where('type', 'accounts')->orderBy('sort')->orderBy('id')->get()->map(fn (Plan $pl) => [
                'id' => $pl->id,
                'name' => (string) $pl->name,
                'enName' => (string) $pl->en_name,
                'months' => $pl->months !== null ? (string) $pl->months : '',
                'popular' => (bool) $pl->popular,
                'price' => $pl->price !== null ? (string) $pl->price : '',
                'discount' => $pl->discount !== null ? (string) $pl->discount : '',
                'profit' => $pl->profit_percent !== null ? rtrim(rtrim((string) $pl->profit_percent, '0'), '.') : '', // '' = the account's, else the dollar's
                'count' => $pl->count !== null ? (string) $pl->count : '',
                'live' => (int) $pl->status === 1,
            ])->values(),
        ]]);
    }

    public function save(Request $request, $id = null)
    {
        $p = $id ? Product::where('type', 'accounts')->find($id) : new Product();
        if (!$p) {
            return $this->missing('این اکانت پیدا نشد.');
        }
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'max:190', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/',
                Rule::unique('products', 'slug')->where('type', 'accounts')->ignore($p->id)],
            'live' => 'boolean',
            'withPlans' => 'boolean',
            'amount' => 'array|max:' . count(AccountOrders::AMOUNT_CURRENCIES),
            'amount.*.currency' => ['required', 'integer', 'distinct', Rule::in(array_keys(AccountOrders::AMOUNT_CURRENCIES))],
            'amount.*.min' => 'required|numeric|gt:0|max:100000000',
            'amount.*.max' => 'required|numeric|gte:amount.*.min|max:100000000',
            'currency' => ['required', Rule::in(['dollar', 'toman'])],
            'commission' => 'nullable|numeric|min:0|max:100',
            'profit' => 'nullable|numeric|min:-50|max:1000',
            'addons' => 'array|max:10',
            'addons.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,31}$/i', 'distinct'],
            'addons.*.question' => 'required|string|max:190',
            'addons.*.questionEn' => 'nullable|string|max:190',
            'addons.*.options' => 'required|array|min:2|max:8',
            'addons.*.options.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,31}$/i'],
            'addons.*.options.*.label' => 'required|string|max:120',
            'addons.*.options.*.labelEn' => 'nullable|string|max:120',
            'addons.*.options.*.amount' => 'nullable|numeric|min:0|max:500000000',
            'addons.*.options.*.currency' => ['required', Rule::in(['usd', 'toman'])],
            'short' => 'required|string',
            'content' => 'required|string',
            'image' => 'nullable|string|max:500',
            'metaTitle' => 'required|string|max:255',
            'metaDesc' => 'required|string|max:1000',
            'headHtml' => 'nullable|string',
            'enName' => 'nullable|string|max:120',
            'tagline' => 'nullable|string|max:160',
            'taglineEn' => 'nullable|string|max:160',
            'category' => ['nullable', Rule::in(array_merge([''], AccountCategories::slugs()))],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'activation' => ['nullable', Rule::in(array_merge([''], AccountOrders::ACTIVATIONS))],
            'delivery' => 'nullable|string|max:80',
            'deliveryEn' => 'nullable|string|max:80',
            'popular' => 'boolean',
            'inMenu' => 'boolean',
            'onHome' => 'boolean',
            'sort' => 'nullable|integer|min:0|max:100000',
            'fields' => 'array',
            'fields.*.name' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z][A-Za-z0-9_]*$/', 'distinct'],
            'fields.*.title' => 'required|string|max:255',
            'fields.*.type' => ['required', Rule::in(['text', 'select'])],
            'fields.*.options' => 'array',
            'fields.*.options.*' => 'string|max:100',
            'fields.*.width' => 'nullable|string|max:10',
            'notes' => 'array',
            'notes.*.label' => 'required|string|max:255|distinct',
            'notes.*.value' => 'required|string|max:255',
            'plans' => 'array',
            'plans.*.id' => 'nullable|integer',
            'plans.*.name' => 'required|string|max:255',
            'plans.*.enName' => 'nullable|string|max:200',
            'plans.*.months' => 'nullable|integer|min:1|max:120',
            'plans.*.price' => 'required|numeric|min:0',
            'plans.*.discount' => 'nullable|numeric|min:0',
            'plans.*.profit' => 'nullable|numeric|min:-50|max:1000',
            'plans.*.count' => 'nullable|integer|min:0',
            'plans.*.live' => 'boolean',
            'plans.*.popular' => 'boolean',
        ], $this->messages() + [
            'fields.*.name.regex' => 'نام فنی فقط حروف انگلیسی، عدد و _ (مثل email).',
            'addons.*.options.min' => 'هر سؤال افزودنی دست‌کم دو گزینه لازم دارد.',
            'addons.*.question.required' => 'متن سؤال افزودنی را بنویسید.',
            'addons.*.options.*.label.required' => 'نام گزینه را بنویسید.',
            'color.regex' => 'رنگ را به شکل #10a37f بنویسید.',
            'profit.numeric' => 'سود اختصاصی باید عدد باشد (یا خالی بماند).',
            'plans.*.profit.numeric' => 'سود پلن باید عدد باشد (یا خالی بماند).',
            'plans.*.profit.min' => 'سود پلن نمی‌تواند کمتر از ۵۰- درصد باشد.',
            'plans.*.profit.max' => 'سود پلن حداکثر ۱۰۰۰ درصد است.',
            'profit.min' => 'سود اختصاصی نمی‌تواند کمتر از -۵۰ باشد.',
            'profit.max' => 'سود اختصاصی نمی‌تواند بیشتر از ۱۰۰۰ باشد.',
            'amount.*.min.required' => 'کمترین مبلغ را بنویسید.',
            'amount.*.min.gt' => 'کمترین مبلغ باید بیشتر از صفر باشد.',
            'amount.*.max.required' => 'بیشترین مبلغ را بنویسید.',
            'amount.*.max.gte' => 'بیشترین مبلغ نباید از کمترین مبلغ کمتر باشد.',
        ]);
        // Sold by amount (plans off) needs at least one currency to be buyable.
        if (!($data['withPlans'] ?? true) && empty($data['amount'])) {
            return response()->json(['message' => 'ارز', 'errors' => ['amount' => ['دست‌کم یک ارز برای مبلغ دلخواه انتخاب کنید.']]], 422);
        }
        foreach ($data['fields'] ?? [] as $i => $f) {
            if ($f['type'] === 'select' && empty($f['options'])) {
                return response()->json(['message' => 'گزینه', 'errors' => ["fields.$i.options" => ['دست‌کم یک گزینه بنویسید.']]], 422);
            }
        }

        // The header menu holds at most MENU_LIMIT accounts (Api\StorefrontController::picks).
        if (!empty($data['inMenu'])) {
            $others = Product::where('type', 'accounts')->where('in_menu', 1)->when($p->id, fn ($q) => $q->where('id', '!=', $p->id))->pluck('faName');
            if ($others->count() >= self::MENU_LIMIT) {
                return response()->json(['message' => 'منو پر است', 'errors' => ['inMenu' => [
                    'منو حداکثر ' . self::MENU_LIMIT . ' اکانت دارد؛ اول یکی را از منو بردارید: ' . $others->implode('، '),
                ]]], 422);
            }
        }

        DB::transaction(function () use ($p, $data) {
            $detail = array_merge($this->decode($p->detail), [
                'name' => $data['name'],
                'type' => ($data['withPlans'] ?? true) ? '1' : '0',
                'amount' => ($data['withPlans'] ?? true) ? null : collect($data['amount'] ?? [])->map(fn ($r) => [
                    'currency' => (int) $r['currency'], 'min' => (float) $r['min'], 'max' => (float) $r['max'],
                ])->values()->all(),
                'price_type' => $data['currency'] === 'toman' ? '0' : '1',
                'short_detail' => $data['short'],
                'long_detail' => $data['content'],
                'slug' => $data['slug'],
                'meta_title' => $data['metaTitle'],
                'meta_desc' => $data['metaDesc'],
                'image_gallery' => $data['image'] ?? null,
                'seo' => $data['headHtml'] ?? null,
                'en_name' => $data['enName'] ?? null,
                'tagline' => $data['tagline'] ?? null,
                'tagline_en' => $data['taglineEn'] ?? null,
                'category' => ($data['category'] ?? '') ?: null,
                'color' => isset($data['color']) && $data['color'] !== '' ? strtolower($data['color']) : null,
                'activation' => ($data['activation'] ?? '') ?: null,
                'delivery' => $data['delivery'] ?? null,
                'delivery_en' => $data['deliveryEn'] ?? null,
                'popular' => !empty($data['popular']),
            ]);
            $fields = collect($data['fields'] ?? [])->map(fn ($f) => [
                'type' => $f['type'] === 'select' ? 'select_box' : 'text',
                'title' => $f['title'],
                'col' => ($f['width'] ?? '') ?: '6',
                'filed_name' => $f['name'],
                'select_value' => $f['type'] === 'select' ? implode(',', $f['options']) : 'null',
            ])->values()->all();
            $notes = collect($data['notes'] ?? [])->mapWithKeys(fn ($n) => [$n['label'] => $n['value']])->all();

            $p->forceFill([
                'type' => 'accounts',
                'faName' => $data['name'],
                'slug' => $data['slug'],
                'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'price' => 0,
                'filds' => json_encode($fields, JSON_UNESCAPED_UNICODE),
                'notes' => json_encode((object) $notes, JSON_UNESCAPED_UNICODE),
                'commission' => $data['commission'] ?? null,
                'profit_percent' => isset($data['profit']) && $data['profit'] !== '' ? $data['profit'] : null,
                'addons' => empty($data['addons']) ? null : json_encode(collect($data['addons'])->map(fn ($a) => [
                    'id' => $a['id'], 'question' => trim($a['question']), 'question_en' => trim((string) ($a['questionEn'] ?? '')),
                    'options' => collect($a['options'])->map(fn ($o) => [
                        'id' => $o['id'], 'label' => trim($o['label']), 'label_en' => trim((string) ($o['labelEn'] ?? '')),
                        'amount' => (float) ($o['amount'] ?? 0), 'currency' => $o['currency'],
                    ])->values()->all(),
                ])->values()->all(), JSON_UNESCAPED_UNICODE),
                'status' => ($data['live'] ?? false) ? 1 : 0,
                'sort' => ($data['sort'] ?? '') === '' ? null : (int) $data['sort'],
                'in_menu' => !empty($data['inMenu']),
                'on_home' => !empty($data['onHome']),
            ])->save();

            $keep = [];
            $popularTaken = false; // «محبوب‌ترین»: one plan per product, the first one marked
            foreach (array_values($data['plans'] ?? []) as $i => $row) {
                $popular = !$popularTaken && ($row['popular'] ?? false);
                $popularTaken = $popularTaken || $popular;
                $plan = !empty($row['id']) ? Plan::where('product_id', $p->id)->where('type', 'accounts')->find($row['id']) : null;
                $plan ??= new Plan();
                $plan->forceFill([
                    'product_id' => $p->id,
                    'type' => 'accounts',
                    'name' => $row['name'],
                    'en_name' => ($row['enName'] ?? '') === '' ? null : $row['enName'],
                    'months' => ($row['months'] ?? '') === '' ? null : (int) $row['months'],
                    'popular' => $popular ? 1 : 0,
                    'price' => $row['price'],
                    'discount' => ($row['discount'] ?? '') === '' ? null : $row['discount'],
                    'profit_percent' => ($row['profit'] ?? '') === '' ? null : $row['profit'], // Pricing::planRate
                    'count' => ($row['count'] ?? '') === '' ? null : $row['count'],
                    'status' => ($row['live'] ?? true) ? 1 : 0,
                    'sort' => $i + 1,
                ])->save();
                $keep[] = $plan->id;
            }
            Plan::where('product_id', $p->id)->where('type', 'accounts')->whereNotIn('id', $keep)->delete();
        });
        // The header menu and home window show the account's name, logo and description (storefront "picks"
        // section, cached until a save like this one) and its cheapest plan: show the change now.
        app(\App\Services\CacheManager::class)->refreshPicks();

        return response()->json(['success' => $id ? 'تغییرات ذخیره شد.' : 'اکانت ساخته شد.', 'id' => $p->id]);
    }

    public function upload(Request $request)
    {
        return $this->storeImage($request, 'accounts');
    }

    // 5.0 → "5", 12.50 → "12.5": an amount as the editor shows it.
    private function plain(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
