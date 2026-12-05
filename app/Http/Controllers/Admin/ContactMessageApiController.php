<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AdminApi;
use App\Http\Controllers\Controller;
use App\Models\ContactUs;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Messages from the /contact-us form (Api\StorefrontContactController, table contact_us) for the React admin.
 * Stored status: null or 0 unread, 1 read.
 */
class ContactMessageApiController extends Controller
{
    use AdminApi;

    const PER_PAGE = 30;

    /** Unread messages, for the sidebar badge (ReactAppController::menuCounts). */
    public static function unreadCount(): int
    {
        return self::unread(ContactUs::query())->count();
    }

    public function index(Request $request)
    {
        $status = $request->input('status', 'unread');
        $search = trim($this->westernDigits((string) $request->input('q', '')));

        $base = ContactUs::query();
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $base->where(fn ($q) => $q->where('name', 'LIKE', $like)->orWhere('mobile', 'LIKE', $like)->orWhere('email', 'LIKE', $like)
                ->orWhere('subject', 'LIKE', $like)->orWhere('message', 'LIKE', $like));
        }
        $this->filterDays($base, $request);

        $counts = [
            'unread' => self::unread(clone $base)->count(),
            'read' => (clone $base)->where('status', 1)->count(),
            'all' => (clone $base)->count(),
        ];
        $list = match ($status) {
            'read' => (clone $base)->where('status', 1),
            'all' => clone $base,
            default => self::unread(clone $base),
        };
        $page = ($request->input('sort') === 'oldest' ? $list->orderBy('id') : $list->orderByDesc('id'))
            ->paginate($this->perPage($request, self::PER_PAGE));

        return response()->json($this->pageMeta($page) + [
            'counts' => $counts,
            'messages' => $page->getCollection()->map(fn (ContactUs $m) => $this->row($m))->values(),
        ]);
    }

    public function setStatus(Request $request, $id)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['read', 'unread'])]]);
        $message = ContactUs::find($id);
        if (!$message) {
            return $this->missing('این پیام پیدا نشد.');
        }
        $message->status = $data['status'] === 'read' ? 1 : 0;
        $message->save();

        return response()->json(['success' => $data['status'] === 'read' ? 'پیام خوانده‌شده علامت خورد.' : 'پیام خوانده‌نشده علامت خورد.']);
    }

    /** Mark read / unread or delete the chosen messages; `all: true` marks every unread message read. */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'all' => 'boolean',
            'ids' => 'required_without:all|array|max:200',
            'ids.*' => 'integer',
            'action' => ['required', Rule::in(['read', 'unread', 'delete'])],
        ], ['ids.required_without' => 'هیچ پیامی انتخاب نشده است.']);

        if (!empty($data['all'])) {
            if ($data['action'] !== 'read') {
                return $this->refuse('این کار فقط برای پیام‌های انتخاب‌شده ممکن است.');
            }
            $n = self::unread(ContactUs::query())->update(['status' => 1]);
            return response()->json(['success' => $n . ' پیام خوانده‌شده علامت خورد.', 'count' => $n]);
        }

        $ids = ContactUs::whereIn('id', $data['ids'] ?? [])->pluck('id');
        if ($ids->isEmpty()) {
            return $this->refuse('هیچ پیامی انتخاب نشده است.');
        }
        if ($data['action'] === 'delete') {
            ContactUs::whereIn('id', $ids)->delete();
            return response()->json(['success' => count($ids) . ' پیام حذف شد.', 'count' => count($ids)]);
        }
        ContactUs::whereIn('id', $ids)->update(['status' => $data['action'] === 'read' ? 1 : 0]);

        return response()->json(['success' => count($ids) . ' پیام به‌روز شد.', 'count' => count($ids)]);
    }

    /* ---------- Helpers ---------- */

    private static function unread($query)
    {
        return $query->where(fn ($q) => $q->whereNull('status')->orWhere('status', 0));
    }

    private function row(ContactUs $m): array
    {
        return [
            'id' => $m->id,
            'name' => (string) $m->name,
            'mobile' => $m->mobile ?: null,
            'email' => $m->email ?: null,
            'subject' => (string) $m->subject,
            'message' => (string) $m->message,
            'read' => (int) $m->status === 1,
            // Spam is mostly links; flag them so the list can warn.
            'hasLink' => (bool) preg_match('~https?://|www\.|<a\s~i', $m->subject . ' ' . $m->message),
            'createdAt' => $this->jdate($m->created_at),
        ];
    }
}
