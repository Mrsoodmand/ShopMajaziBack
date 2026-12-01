<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AccountCategories;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * admin › اکانت‌های خارجی › دسته‌بندی‌ها: the /accounts categories (App\Services\AccountCategories) as one list that is
 * saved whole, in its order. A category left out is removed and its accounts show under «سایر».
 */
class AccountCategoryApiController extends Controller
{
    public function index()
    {
        $counts = AccountCategories::counts();
        return response()->json([
            'categories' => collect(AccountCategories::all())->map(fn ($c) => [
                'slug' => $c['slug'], 'name' => $c['name'], 'icon' => $c['icon'], 'description' => (string) $c['description'],
                'count' => $counts[$c['slug']] ?? 0, 'builtin' => $c['slug'] === AccountCategories::OTHER,
            ])->values(),
            'icons' => collect(AccountCategories::ICONS)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'categories' => 'present|array|max:40',
            'categories.*.slug' => 'nullable|string|max:40',
            'categories.*.name' => 'required|string|max:60',
            'categories.*.icon' => ['required', Rule::in(array_keys(AccountCategories::ICONS))],
            'categories.*.description' => 'nullable|string|max:200',
        ], [
            'categories.*.name.required' => 'نام دسته را بنویسید.',
            'categories.*.name.max' => 'نام دسته حداکثر ۶۰ حرف است.',
            'categories.*.icon.*' => 'یک آیکون انتخاب کنید.',
            'categories.*.description.max' => 'توضیح حداکثر ۲۰۰ حرف است.',
        ]);
        $names = collect($data['categories'])->map(fn ($c) => mb_strtolower(trim($c['name'])));
        if ($names->duplicates()->isNotEmpty()) {
            return response()->json(['message' => 'دو دسته هم‌نام هستند.', 'errors' => ['categories' => ['دو دسته هم‌نام هستند.']]], 422);
        }
        AccountCategories::save($data['categories']);
        return response()->json(['success' => 'دسته‌بندی‌ها ذخیره شد.']);
    }
}
