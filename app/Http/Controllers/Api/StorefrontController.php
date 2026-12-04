<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Blog;
use App\Models\Category;
use App\Models\Comment;
use App\Models\GoogleVoice;
use App\Services\AccountCategories;
use App\Services\AccountOrders;
use App\Services\VerificationOrders;
use App\Services\AppleIds;
use App\Services\BlogHtml;
use App\Services\BlogTopics;
use Carbon\Carbon;
use App\Services\GoogleVoiceNumbers;
use App\Services\PageSeo;
use App\Services\VirtualServiceOrders;
use App\Models\Currency;
use App\Models\Pages;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Virtual_Country;
use App\Models\Virtual_Products;
use App\Models\Virtual_Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/*
 * Read-only JSON endpoints for the Next.js storefront (frontend/).
 * Prices are computed here with the same helpers the Blade pages use,
 * so the frontend never re-implements pricing.
 */
class StorefrontController extends Controller
{
    use ApiResponse;

    /* صفحه اصلی */
    public function home(): JsonResponse
    {
        $Blogs = Blog::where('status', 2)->where('type', 'blog')->orderby('id', 'DESC')
            ->select('title', 'slug', 'short_detail', 'image_big', 'created_at')->take(12)->get()
            ->map(fn($blog) => [
                'title' => $blog->title,
                'slug' => $blog->slug,
                'excerpt' => strip_tags((string)$blog->short_detail),
                'image' => $this->assetPath($blog->image_big),
                'created_at' => optional($blog->created_at)->toIso8601String(),
            ]);

        $Categories = $this->serviceCategories();

        return $this->success([
            'categories' => $Categories,
            'featured' => $Categories->flatMap(fn($category) => array_slice($category['services'], 0, 2))->take(8)->values(),
            'blogs' => $Blogs,
        ]);
    }

    /* لندینگ خدمات مجازی */
    public function virtualServices(): JsonResponse
    {
        $Page = Pages::find(6);

        return $this->success([
            'page' => is_null($Page) ? null : [
                'title' => $Page->title,
                'h1' => $Page->h1,
                'content' => $Page->long_detail,
                'seo' => $this->decode($Page->seo),
                'faq' => $this->decode($Page->faq),
            ],
            'categories' => $this->serviceCategories(true),
        ]);
    }

    /*
     * Subscriptions (/accounts): every live product of type "accounts" that has a live plan, with its plans in
     * toman, the fields the buyer fills in and the notes beside the order (App\Services\AccountOrders).
     */
    public function accounts(AccountOrders $Accounts): JsonResponse
    {
        $Products = Product::where('type', 'accounts')->where('status', 1)
            ->orderByRaw('sort IS NULL')->orderBy('sort')->orderByDesc('id')->get();
        $Plans = $Accounts->plansFor($Products);
        $Rate = $Accounts->rate();

        return $this->success([
            'accounts' => $Products->map(fn($Product) => $Accounts->product($Product, $Plans->get($Product->id, collect()), $Rate))
                ->filter()->values(),
            // The shelves on /accounts, in the admin's order (admin › دسته‌بندی‌ها).
            'categories' => collect(AccountCategories::all())->map(fn($c) => [
                'id' => $c['slug'], 'name' => $c['name'], 'name_en' => $c['name_en'], 'icon' => $c['icon'], 'description' => $c['description'],
            ])->values(),
        ]);
    }

    /* One subscription's own page (/accounts/{slug}): the same plus its text and SEO. */
    public function account($slug, AccountOrders $Accounts): JsonResponse
    {
        $Product = Product::where('type', 'accounts')->where('status', 1)->where('slug', (string)$slug)->first();
        $Data = $Product ? $Accounts->product($Product, $Accounts->plansFor(collect([$Product]))->get($Product->id, collect()), $Accounts->rate(), true) : null;
        if (is_null($Data)) {
            return $this->error('اشتراک مورد نظر یافت نشد.', 404);
        }
        return $this->success(['account' => $Data]);
    }

    /* Verification products (/verify): ready verified accounts and verifying the buyer's own account. */
    public function verifications(VerificationOrders $Verification): JsonResponse
    {
        $Products = Product::where('type', VerificationOrders::PRODUCT_TYPE)->where('status', 1)
            ->orderByRaw('sort IS NULL')->orderBy('sort')->orderByDesc('id')->get();
        $Plans = $Verification->plansFor($Products);
        return $this->success([
            'products' => $Products->map(fn($Product) => $Verification->product($Product, $Plans->get($Product->id, collect())))->filter()->values(),
        ]);
    }

    /* One verification product's page (/verify/{slug}): the same plus its text and SEO. */
    public function verification($slug, VerificationOrders $Verification): JsonResponse
    {
        $Product = Product::where('type', VerificationOrders::PRODUCT_TYPE)->where('status', 1)->where('slug', (string)$slug)->first();
        $Data = $Product ? $Verification->product($Product, $Verification->plansFor(collect([$Product]))->get($Product->id, collect()), true) : null;
        if (is_null($Data)) {
            return $this->error('محصول مورد نظر یافت نشد.', 404);
        }
        return $this->success(['product' => $Data]);
    }

    /* لندینگ شماره مجازی: سرویس ها و کشورها به همراه تعداد و کمترین قیمت */
    public function virtualNumbers(): JsonResponse
    {
        $Page = Pages::find(1);
        $Services = Virtual_Service::where('status', 1)->orderby('sort', 'ASC')->get(['id', 'faName', 'image', 'special']);
        $Offers = $this->numberOffers()->whereIn('service_id', $Services->pluck('id'))
            ->get(['service_id', 'country_id', 'countryName', 'countryImage', 'country_sort', 'type', 'dollar_price'])
            ->each(fn($row) => $row->shown_price = $this->offerPrice($row));
        $Countries = Virtual_Country::whereIn('id', $Offers->pluck('country_id')->unique())->get(['id', 'faName'])->keyBy('id');

        $summary = fn($rows, $key) => [
            'count' => $rows->pluck($key)->unique()->count(),
            'min_price' => (int)$rows->min('shown_price'),
        ];

        $ServiceList = $Services->map(function ($service) use ($Offers, $summary) {
            $rows = $Offers->where('service_id', $service->id);
            return $rows->isEmpty() ? null : [
                'id' => $service->id,
                'name' => $this->numberName($service->faName),
                'image' => $this->assetPath($service->image),
                'special' => (bool)$service->special,
            ] + $summary($rows, 'country_id');
        })->filter()->values();

        $CountryList = $Offers->groupBy('country_id')->map(function ($rows, $countryId) use ($Countries, $summary) {
            $first = $rows->first();
            return [
                'id' => (int)$countryId,
                'name' => $this->numberName(optional($Countries->get($countryId))->faName ?? $first->countryName),
                'image' => $this->assetPath($first->countryImage),
                'sort' => (int)$first->country_sort,
            ] + $summary($rows, 'service_id');
        })->sortBy('sort')->values()->map(fn($country) => collect($country)->except('sort')->all());

        return $this->success([
            'page' => is_null($Page) ? null : [
                'title' => $Page->title,
                'h1' => $Page->h1,
                'content' => $Page->long_detail,
                'seo' => $this->decode($Page->seo),
                'faq' => $this->decode($Page->faq),
            ],
            'services' => $ServiceList,
            'countries' => $CountryList,
        ]);
    }

    /* شماره های قابل خرید یک سرویس یا یک کشور (یک ردیف برای هر سرور) */
    public function virtualNumberOffers(Request $request): JsonResponse
    {
        if (!$request->filled('service') && !$request->filled('country')) {
            return $this->error('service or country is required', 422, [
                'service' => ['service or country is required'],
            ]);
        }

        $query = $this->numberOffers()->whereIn('service_id', Virtual_Service::where('status', 1)->pluck('id'));
        if ($request->filled('service')) {
            $query->where('service_id', intval($request->input('service')));
        } else {
            $query->where('country_id', intval($request->input('country')));
        }

        $servers = ['pva' => 1, 'man' => 2, 'active' => 3];
        $Offers = $query->orderby('country_sort', 'ASC')->get(['id', 'service_id', 'country_id', 'type', 'dollar_price'])
            ->map(fn($product) => [
                'id' => $product->id,
                'service_id' => $product->service_id,
                'country_id' => $product->country_id,
                'server' => $servers[$product->type] ?? 1,
                'price' => $this->offerPrice($product),
            ]);

        return $this->success(['offers' => $Offers]);
    }

    /*
     * همه مقالات و اخبار منتشر شده، جدیدترین اول (?type=blog|news فقط یکی از آن دو، ?q= جستجو در عنوان).
     * فهرست کوچک است، پس سایت فیلتر موضوع، جستجو و صفحه بندی را خودش انجام می دهد.
     */
    public function blog(Request $request): JsonResponse
    {
        $query = $this->publishedPosts();
        if (in_array($request->input('type'), ['blog', 'news'], true)) {
            $query->where('type', $request->input('type'));
        }
        if ($request->filled('q')) {
            $query->where('title', 'like', '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr(trim($request->input('q')), 0, 60)) . '%');
        }

        return $this->success([
            'posts' => $query->get()->map(fn($post) => $this->postSummary($post))->values(),
        ]);
    }

    /* جزئیات یک مقاله یا خبر: متن تمیز شده با فهرست سرفصل ها، مطالب هم موضوع و مطلب بعدی */
    public function blogPost($slug): JsonResponse
    {
        $Blog = Blog::where('status', 2)->where('slug', $slug)->orderby('id')->first();
        if (is_null($Blog)) {
            return $this->error('مطلب مورد نظر یافت نشد.', 404);
        }

        $Comments = Comment::where('type', 'blog')->where('post_id', $Blog->id)->where('status', 1)
            ->orderby('id', 'DESC')->take(50)->get(['id', 'parent_id', 'name', 'text', 'created_at']);

        $Body = BlogHtml::clean($Blog->detail);
        $Topic = BlogTopics::of($Blog);
        // Newest first, like the list; "next" is the one after this post there (the newest after the oldest).
        $All = $this->publishedPosts()->get();
        $Others = $All->where('id', '!=', $Blog->id)->values();
        $Related = $Others->filter(fn($post) => BlogTopics::of($post) === $Topic)->take(3);
        $Related = $Related->concat($Others->whereNotIn('id', $Related->pluck('id'))->take(3 - $Related->count()));
        $At = $All->search(fn($post) => $post->id === $Blog->id);
        $Next = $Others->isEmpty() ? null : ($All->get($At + 1) ?? $All->first());

        return $this->success([
            // The summary from the list query, so the reading time matches the list.
            'post' => $this->postSummary($All->firstWhere('id', $Blog->id) ?? $Blog) + [
                'id' => $Blog->id,
                'html' => $Body['html'],
                'toc' => $Body['toc'],
                'meta_title' => $Blog->meta_title,
                'meta_desc' => $Blog->meta_desc,
                'faq' => collect($this->decode($Blog->faq) ?? [])->map(fn($item) => [
                    'q' => $item['question'] ?? $item['q'] ?? null,
                    'a' => $item['answer'] ?? $item['a'] ?? null,
                ])->filter(fn($item) => $item['q'] && $item['a'])->values(),
            ],
            'related' => $Related->map(fn($post) => $this->postSummary($post))->values(),
            'next' => $Next ? $this->postSummary($Next) : null,
            'comments' => $Comments->map(fn($comment) => [
                'id' => $comment->id,
                'parent_id' => $comment->parent_id ? (int)$comment->parent_id : null,
                'name' => $comment->name,
                'text' => $comment->text,
                'created_at' => optional($comment->created_at)->toIso8601String(),
            ]),
        ]);
    }

    /*
     * شمارش بازدید (صفحات Next.js کش می شوند، پس بازدید از سمت مرورگر ثبت می شود).
     * toBase: بازدید نباید updated_at (تاریخ آخرین ویرایش) را عوض کند.
     */
    public function blogView($slug): JsonResponse
    {
        Blog::where('status', 2)->where('slug', $slug)->toBase()->increment('view');
        return $this->success(null);
    }

    /* صفحه دسته بندی خدمات مجازی */
    public function serviceCategory($slug): JsonResponse
    {
        $Category = Category::where('type', 'product')->where('slug', $slug)->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 1))->first(); // hidden in admin: no page
        if (is_null($Category)) {
            return $this->error('دسته بندی مورد نظر یافت نشد.', 404);
        }

        $Currency = \App\Services\Pricing::servicesRate();
        $Products = Product::where('type', 'service')->where('status', 1)->where('country_id', $Category->id)->where(fn($q) => $q->whereNull('slug')->orWhere('slug', '!=', \App\Services\TelegramStars::SLUG))->orderby('id', 'DESC')->get();
        $Plans = Plan::whereIn('product_id', $Products->pluck('id'))->where('status', 1)->orderby('count', 'ASC')->get()->groupBy('product_id');

        $Services = $Products->map(fn($product) => $this->categoryService($product, $Category, $Plans, $Currency))->values();

        return $this->success([
            'category' => [
                'id' => $Category->id,
                'slug' => $Category->slug,
                'name' => $Category->name,
                'en_name' => $Category->enName,
                'tagline' => $Category->tagline,
                'tagline_en' => $Category->tagline_en,
                'color' => $Category->color,
                'image' => $this->assetPath($Category->image),
                'short_detail' => $Category->short_detail,
                'content' => $Category->long_detail,
                'seo' => ['meta_title' => $Category->meta_title, 'meta_desc' => $Category->meta_desc],
            ],
            'services' => $Services,
        ]);
    }

    /* صفحه یک سرویس مجازی */
    public function serviceDetail($category, $slug): JsonResponse
    {
        $Category = Category::where('type', 'product')->where('slug', $category)->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 1))->first();
        $Product = is_null($Category) ? null : Product::where('type', 'service')->where('status', 1)
            ->where('country_id', $Category->id)->where('slug', $slug)->where(fn($q) => $q->whereNull('slug')->orWhere('slug', '!=', \App\Services\TelegramStars::SLUG))->first();
        if (is_null($Product)) {
            return $this->error('سرویس مورد نظر یافت نشد.', 404);
        }

        $Currency = \App\Services\Pricing::servicesRate();
        $Siblings = Product::where('type', 'service')->where('status', 1)->where('country_id', $Category->id)
            ->where('id', '!=', $Product->id)->where(fn($q) => $q->whereNull('slug')->orWhere('slug', '!=', \App\Services\TelegramStars::SLUG))->orderby('id', 'DESC')->take(8)->get();
        $Plans = Plan::whereIn('product_id', $Siblings->pluck('id')->push($Product->id))->where('status', 1)->orderby('count', 'ASC')->get()->groupBy('product_id');
        $Detail = $this->decode($Product->detail) ?? [];
        $Comments = Comment::where('type', 'service')->where('post_id', $Product->id)->where('status', 1)
            ->orderby('id', 'DESC')->take(50)->get(['id', 'parent_id', 'name', 'text', 'created_at']);

        return $this->success([
            'category' => ['id' => $Category->id, 'slug' => $Category->slug, 'name' => $Category->name],
            'service' => $this->categoryService($Product, $Category, $Plans, $Currency) + [
                'short_detail' => $Detail['short_detail'] ?? null,
                'content' => $Detail['detail'] ?? null,
                'seo' => ['meta_title' => $Detail['meta_title'] ?? null, 'meta_desc' => $Detail['meta_desc'] ?? null],
                'faq' => collect($this->decode($Product->faq) ?? [])->map(fn($item) => [
                    'q' => $item['question'] ?? $item['q'] ?? null,
                    'a' => $item['answer'] ?? $item['a'] ?? null,
                ])->filter(fn($item) => $item['q'] && $item['a'])->values(),
            ],
            'related' => $Siblings->map(fn($product) => $this->categoryService($product, $Category, $Plans, $Currency))->values(),
            'comments' => $Comments->map(fn($comment) => [
                'id' => $comment->id,
                'parent_id' => $comment->parent_id ? (int)$comment->parent_id : null,
                'name' => $comment->name,
                'text' => $comment->text,
                'created_at' => optional($comment->created_at)->toIso8601String(),
            ]),
        ]);
    }

    /* گوگل ویس: شماره های موجود و قیمت */
    /*
     * For the Persian site, which shows every price in Toman: the dollar rate (currencies #1, sell) to convert
     * prices that are still in dollars, and the real lowest price (Toman) of each live service, keyed by its page.
     * Computed on every call (the storefront keeps it 10 minutes): prices follow the dollar rate and plan prices.
     * The admin's menu and home items are picks() below.
     */
    public function prices(AppleIds $Apple, AccountOrders $Accounts): JsonResponse
    {
        $From = [];
        // Subscriptions: each one's cheapest plan (its own profit included), keyed by its page.
        $Products = Product::where('type', 'accounts')->where('status', 1)->get();
        $Plans = $Accounts->plansFor($Products);
        foreach ($Products as $Product) {
            $Row = $Accounts->product($Product, $Plans->get($Product->id, collect()), 0);
            $Min = $Row ? collect($Row['plans'] ?? [])->pluck('price')->filter()->min() : null;
            if ($Min) {
                $From['/accounts/' . $Product->slug] = (int) $Min;
                $From['/accounts'] = min($From['/accounts'] ?? PHP_INT_MAX, (int) $Min);
                if ($Product->slug === 'telegram-premium') {
                    $From['/telegram/premium'] = (int) $Min;
                }
            }
        }
        // Verification (/verify): each live product's cheapest plan.
        $Verification = app(VerificationOrders::class);
        $VProducts = Product::where('type', VerificationOrders::PRODUCT_TYPE)->where('status', 1)->get();
        $VPlans = $Verification->plansFor($VProducts);
        foreach ($VProducts as $Product) {
            $Row = $Verification->product($Product, $VPlans->get($Product->id, collect()));
            $Min = $Row ? collect($Row['plans'])->pluck('price')->filter()->min() : null;
            if ($Min) {
                $From['/verify/' . $Product->slug] = (int)$Min;
                $From['/verify'] = min($From['/verify'] ?? PHP_INT_MAX, (int)$Min);
            }
        }
        $Prices = $Apple->prices();
        if ($Prices['ready'] > 0) {
            $From['/apple-id/usa'] = $From['/apple-id'] = $Prices['ready'];
        }
        if ($Prices['custom'] > 0) {
            $From['/apple-id/custom'] = $Prices['custom'];
            $From['/apple-id'] = min($From['/apple-id'] ?? PHP_INT_MAX, $Prices['custom']);
        }
        $Cheapest = $this->numberOffers()->orderBy('toman_price')->first(['type', 'dollar_price']);
        if ($Cheapest) {
            $From['/virtual-number'] = $From['/virtual-numbers'] = $this->offerPrice($Cheapest);
        }
        try {
            $Service = app(GoogleVoiceNumbers::class);
            $Gv = $Service->enabled() ? array_column($Service->list(), 'price') : [];
            if ($Gv) {
                $From['/google-voice'] = (int)min($Gv);
            }
        } catch (\Throwable $e) {
            report($e); // Numberland down: the storefront falls back to the converted dollar price
        }
        // Social platforms on the home page: the cheapest Toman per 1,000, keyed by the platform's page. Only worked
        // out while some platform is on the home page (the built-in cards keep their own prices otherwise).
        if (Category::where('type', 'product')->where('on_home', 1)->exists()) {
            foreach ($this->serviceCategories() as $Category) {
                if ($Category['from_per_1000']) {
                    $From['/virtual-service/' . $Category['slug']] = (int)$Category['from_per_1000'];
                }
            }
        }

        return $this->success([
            'usd' => (int)round(\App\Services\Pricing::servicesRate()), // dollar + profit, for prices still in dollars
            'from' => $From,
        ]);
    }

    /*
     * The accounts, social platforms and verification products the admin put in the header menu and on the home
     * page's shop window. No prices (those are prices() › from, by href), so this stays cached until the admin
     * saves one of them (CacheManager::refreshPicks drops it here and in the storefront); a day at most.
     * Empty lists = the storefront keeps its built-in menu and home items.
     */
    public function picks(): JsonResponse
    {
        return $this->success(\Illuminate\Support\Facades\Cache::remember(
            \App\Services\CacheManager::PICKS_KEY, 86400, fn() => $this->buildPicks()
        ));
    }

    private function buildPicks(): array
    {
        $Picks = ['menu' => ['subs' => [], 'social' => [], 'verify' => []], 'home' => ['subs' => [], 'social' => [], 'verify' => []]];
        $Item = fn(string $Href, array $Row, ?string $Image) => [
            'href' => $Href, 'name' => $Row['name'], 'name_en' => $Row['en_name'],
            'desc' => $Row['tagline'], 'desc_en' => $Row['tagline_en'], 'image' => $Image, 'color' => $Row['color'],
        ];

        // Subscriptions: the admin-chosen accounts for the header menu (at most 6) and the home page's shop window.
        $Accounts = app(AccountOrders::class);
        $Products = Product::where('type', 'accounts')->where('status', 1)
            ->where(fn($q) => $q->where('in_menu', 1)->orWhere('on_home', 1))
            ->orderByRaw('sort IS NULL')->orderBy('sort')->orderByDesc('id')->get();
        $Plans = $Accounts->plansFor($Products);
        foreach ($Products as $Product) {
            $Row = $Accounts->product($Product, $Plans->get($Product->id, collect()), 0);
            if (!$Row) {
                continue;
            }
            $One = $Item('/accounts/' . $Product->slug, $Row, $Row['image']);
            if ($Product->in_menu && count($Picks['menu']['subs']) < \App\Http\Controllers\Admin\AccountApiController::MENU_LIMIT) {
                $Picks['menu']['subs'][] = $One;
            }
            if ($Product->on_home) {
                $Picks['home']['subs'][] = $One;
            }
        }

        // Verification (/verify): live products (with a priced plan). The home page's tab shows the ones the admin put
        // on the home page (admin › وریفای › نمایش در صفحه اول), or with none chosen every live product (up to 8);
        // the header menu only the ones switched on (admin › وریفای › نمایش در منو).
        $Verification = app(VerificationOrders::class);
        $VProducts = Product::where('type', VerificationOrders::PRODUCT_TYPE)->where('status', 1)
            ->orderByRaw('sort IS NULL')->orderBy('sort')->orderByDesc('id')->get();
        $VPlans = $Verification->plansFor($VProducts);
        $Home = [];
        foreach ($VProducts as $Product) {
            $Row = $Verification->product($Product, $VPlans->get($Product->id, collect()));
            if (!$Row || !collect($Row['plans'])->pluck('price')->filter()->min()) {
                continue;
            }
            $One = $Item('/verify/' . $Product->slug, $Row, $Row['image']);
            $Home[] = [$One, (bool)$Product->on_home];
            if ($Product->in_menu && count($Picks['menu']['verify']) < \App\Http\Controllers\Admin\VerificationApiController::MENU_LIMIT) {
                $Picks['menu']['verify'][] = $One;
            }
        }
        $Chosen = array_filter($Home, fn($h) => $h[1]);
        $Picks['home']['verify'] = array_slice(array_column($Chosen ?: $Home, 0), 0, \App\Http\Controllers\Admin\VerificationApiController::HOME_LIMIT);

        // Social platforms (with at least one live service) chosen for the menu (at most 4) and the home page.
        $Flags = Category::where('type', 'product')->where(fn($q) => $q->where('in_menu', 1)->orWhere('on_home', 1))->get()->keyBy('id');
        if ($Flags->isNotEmpty()) {
            foreach ($this->serviceCategories() as $Category) {
                $Flag = $Flags->get($Category['id']);
                if (!$Flag) {
                    continue;
                }
                $One = $Item('/virtual-service/' . $Category['slug'], $Category, $Category['logo']);
                if ($Flag->in_menu && count($Picks['menu']['social']) < \App\Http\Controllers\Admin\ServiceApiController::MENU_LIMIT) {
                    $Picks['menu']['social'][] = $One;
                }
                if ($Flag->on_home) {
                    $Picks['home']['social'][] = $One;
                }
            }
        }

        return $Picks;
    }

    /*
     * H1, meta title, meta description and share image the admin set per page (React admin › SEO), keyed like
     * PageSeo::PAGES. Only what was set comes back; the storefront keeps its own text for the rest.
     */
    public function seo(PageSeo $Seo): JsonResponse
    {
        $Pages = $Seo->all();
        $Row = $Seo->row('verify');
        $Pages['verify']['content'] = $Row?->long_detail ?: null;

        return $this->success([
            'pages' => (object)collect($Pages)
                ->map(fn($Page) => array_filter(['image' => $this->assetPath($Page['image'])] + $Page, fn($Value) => $Value !== null))
                ->filter()->all(),
        ]);
    }

    /* Apple ID prices (Toman, admin › Apple ID) and how many ready ones are in stock. */
    public function appleId(AppleIds $Apple): JsonResponse
    {
        $Prices = $Apple->prices();
        return $this->success([
            'ready_price' => $Prices['ready'],
            'custom_price' => $Prices['custom'],
            'stock' => $Apple->stock(),
            'max_qty' => AppleIds::MAX_QTY,
            'packs' => AppleIds::PACKS,
        ]);
    }

    /* Telegram Stars for /telegram/stars (App\Services\TelegramStars): plans, the any-amount range and per-Star pricing. */
    public function telegramStars(\App\Services\TelegramStars $Stars): JsonResponse
    {
        $Data = $Stars->storefront();
        // Off answers 200 too, so the storefront's cached copy is replaced (Next.js keeps the old one on an error).
        return $this->success($Data ? ['enabled' => true] + $Data : ['enabled' => false]);
    }

    /* Seconds the storefront caches each section for, where an admin changed them (admin › Cache); others keep Front's own. */
    public function cacheTimes(\App\Services\CacheManager $Cache): JsonResponse
    {
        return $this->success(['times' => (object)$Cache->times()]);
    }

    public function googleVoice(): JsonResponse
    {
        $Page = Pages::find(4);
        $Service = app(GoogleVoiceNumbers::class);
        $Unavailable = false;
        $Disabled = !$Service->enabled(); // switched off in admin › Google Voice: show no numbers
        try {
            $Numbers = $Disabled ? [] : array_map(fn($n) => ['id' => $n['id'], 'number' => $n['number'], 'price' => $n['price'], 'round' => $n['round']], $Service->list());
        } catch (\Throwable $e) {
            report($e);
            [$Numbers, $Unavailable] = [[], true];
        }

        return $this->success([
            'page' => is_null($Page) ? null : [
                'title' => $Page->title,
                'h1' => $Page->h1,
                'short_detail' => $Page->short_detail,
                'content' => $Page->long_detail,
                'image' => $this->assetPath($Page->image),
                'seo' => $this->decode($Page->seo),
                'faq' => $this->decode($Page->faq),
            ],
            // Numbers come from Numberland (App\Services\GoogleVoiceNumbers), each with its own price in Toman.
            'numbers' => $Numbers,
            'unavailable' => $Unavailable,
            'disabled' => $Disabled,
            // {price} when the buyer may pre-order (offered when Numberland is down or has nothing to sell), else null.
            'preorder' => $Service->preorderOffer(),
        ]);
    }

    /* یک سرویس به همان شکلی که صفحه دسته و صفحه سرویس استفاده می کنند */
    private function categoryService($product, $Category, $Plans, $Currency): array
    {
        $Detail = $this->decode($product->detail) ?? [];
        $Count = VirtualServiceOrders::countPricing($product, (float)$Currency);
        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $Detail['name'] ?? $product->faName,
            'en_name' => $Detail['enName'] ?? null,
            'url' => '/virtual-service/' . $Category->slug . '/' . $product->slug,
            'image' => $this->assetPath($Detail['image_gallery'] ?? null),
            'price_per_1000' => $Count ? intdiv(1000, $Count['step']) * $Count['price'] : $this->servicePrice($product->price, 1000, $Currency),
            // Any amount: a multiple of `step` between min and max at `price` toman per step; null = packages.
            'count_pricing' => $Count,
            'plans' => $Count ? [] : collect($Plans->get($product->id, []))->map(fn($plan) => [
                'id' => $plan->id,
                'token' => Encode($plan->id), // OrderController::SubmitVirtualService expects the encoded id
                'name' => $plan->name,
                'count' => (int)$plan->count,
                'price' => $this->servicePrice($product->price, $plan->count, $plan->profit_percent !== null ? \App\Services\Pricing::planRate($plan, $product) : $Currency),
            ])->values(),
            'fields' => collect($this->decode($product->filds) ?? [])->map(fn($field) => [
                'name' => $field['filed_name'],
                'title' => $field['title'],
                'type' => $field['type'] == 'select_box' ? 'select' : 'text',
                'options' => $field['type'] == 'select_box' ? array_values(array_filter(array_map('trim', explode(',', (string)$field['select_value'])))) : [],
            ])->values(),
            // Admin › service › notes ("⌛️ مدت تحویل:" → "تحویل آنی"), shown beside the order.
            'notes' => collect(is_array($Notes = $this->decode($product->notes)) ? $Notes : [])
                ->map(fn($value, $key) => ['label' => trim((string)$key), 'value' => trim((string)$value)])
                ->filter(fn($note) => $note['label'] !== '' && $note['value'] !== '')->values(),
        ];
    }

    /* مقالات و اخبار منتشر شده با ستون های لازم برای postSummary، جدیدترین اول */
    private function publishedPosts()
    {
        return Blog::where('status', 2)->orderby('id', 'DESC')
            ->select('id', 'title', 'slug', 'type', 'topic', 'short_detail', 'image', 'image_big', 'view', 'share_at', 'created_at', 'updated_at')
            // Spaces in the HTML ≈ words in the text (Persian joins word parts with ZWNJ, not spaces).
            ->selectRaw("CHAR_LENGTH(detail) - CHAR_LENGTH(REPLACE(detail, ' ', '')) as detail_words");
    }

    private function postSummary($post): array
    {
        // ~200 words a minute
        $words = isset($post->detail_words) ? (int)$post->detail_words : BlogHtml::words($post->detail);
        // The admin's publish date (share_at), else when it was written.
        $published = $post->share_at ? Carbon::parse($post->share_at) : $post->created_at;
        return [
            'title' => $post->title,
            'slug' => $post->slug,
            'type' => $post->type,
            'topic' => BlogTopics::of($post),
            'excerpt' => trim(html_entity_decode(strip_tags((string)$post->short_detail))),
            'image' => $this->assetPath($post->image_big ?: $post->image),
            'thumb' => $this->assetPath($post->image ?: $post->image_big),
            'views' => (int)$post->view,
            'reading_minutes' => max(1, (int)round($words / 200)),
            'published_at' => optional($published)->toIso8601String(),
            'created_at' => optional($post->created_at)->toIso8601String(),
            // Last saved in admin (view counts don't touch it): the post page's dateModified and the sitemap's lastmod.
            'updated_at' => optional($post->updated_at)->toIso8601String(),
        ];
    }

    /* فقط محصولاتی که در صفحه خرید قابل خرید هستند (GetSingleNumberDetail) */
    private function numberOffers()
    {
        return Virtual_Products::where('status', 1)->where('toman_price', '>', 0)->whereIn('type', \App\Services\VirtualNumberOffers::sellingTypes()); // switched-off servers don't sell
    }

    /* قیمت نمایشی یک شماره: همان مبلغی که هنگام پرداخت کسر می شود (Pricing::chargePrice) */
    private function offerPrice(Virtual_Products $product): int
    {
        return \App\Services\Pricing::shownNumberPrice((string)$product->type, (float)$product->dollar_price);
    }

    /* «شماره مجازی تلگرام -1» → «تلگرام» */
    private function numberName($name): string
    {
        return trim(preg_replace('/\s*-\d+$/u', '', str_replace('شماره مجازی', '', (string)$name)));
    }

    /* دسته بندی های خدمات مجازی به همراه سرویس ها، به ترتیب و تنظیمات پنل مدیریت (پنهان ها حذف می شوند) */
    private function serviceCategories(bool $withPlans = false)
    {
        $Currency = \App\Services\Pricing::servicesRate();
        $Categories = Category::where('type', 'product')->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 1))
            ->orderby('sort')->orderby('id')->get();
        $Products = Product::where('type', 'service')->where('status', 1)
            ->whereIn('country_id', $Categories->pluck('id'))->where(fn($q) => $q->whereNull('slug')->orWhere('slug', '!=', \App\Services\TelegramStars::SLUG))->orderby('id', 'DESC')->get();
        $Plans = Plan::whereIn('product_id', $Products->pluck('id'))->where('status', 1)->orderby('count', 'ASC')->get()->groupBy('product_id');

        return $Categories->map(function ($category) use ($Products, $Plans, $Currency, $withPlans) {
            $services = $Products->where('country_id', $category->id)->map(function ($product) use ($category, $Plans, $Currency, $withPlans) {
                $service = $this->categoryService($product, $category, $Plans, $Currency);
                if (!$withPlans) {
                    unset($service['plans'], $service['fields'], $service['notes']);
                }
                return $service;
            })->values()->all();

            return [
                'id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'en_name' => $category->enName,
                'tagline' => $category->tagline,
                'tagline_en' => $category->tagline_en,
                'logo' => $this->assetPath($category->image),
                'color' => $category->color,
                'featured' => (bool)$category->featured,
                'sort' => (int)$category->sort,
                'from_per_1000' => collect($services)->pluck('price_per_1000')->filter()->min(),
                'services' => $services,
            ];
        })->filter(fn($category) => count($category['services']) > 0)->values();
    }

    /* همان محاسبه قیمت OrderController::Factor برای سرویس های مجازی */
    private function servicePrice($productPrice, $count, $Currency): int
    {
        return VirtualServiceOrders::dollarPrice($productPrice, (int)$count, (float)$Currency);
    }

    private function decode($value)
    {
        if (is_array($value) || is_null($value)) {
            return $value;
        }
        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /* مسیر نسبی فایل ها تا از طریق همان دامنه (پروکسی Next.js) لود شوند */
    private function assetPath($path): ?string
    {
        if (empty($path)) {
            return null;
        }
        return preg_match('#^https?://#', $path) ? $path : '/' . ltrim($path, '/');
    }
}
