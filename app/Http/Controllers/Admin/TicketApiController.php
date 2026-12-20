<?php

namespace App\Http\Controllers\Admin;

use App\Admin;
use App\Http\Controllers\Admin\Concerns\AdminApi;
use App\Http\Controllers\Controller;
use App\Models\History;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\Ticket_Detail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Support tickets for the React admin. Stored status: User-Ticket (new), User-answer (the user wrote again),
 * Admin-answer (answered), close. Messages are `ticket_details` rows (type user|admin); files live in public/tickets.
 */
class TicketApiController extends Controller
{
    use AdminApi;

    const PER_PAGE = 30;
    const WAITING = ['User-Ticket', 'User-answer'];

    public function index(Request $request)
    {
        $filter = $request->input('filter', 'waiting');
        $search = trim((string) $request->input('q', ''));

        $base = Ticket::query();
        if ($search !== '') {
            $base->where(function ($q) use ($search) {
                $q->where('subject', 'LIKE', "%$search%")
                    ->orWhereHas('User', fn ($u) => $u->where('name', 'LIKE', "%$search%")->orWhere('mobile', 'LIKE', "%$search%"));
                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search)->orWhere('order_id', (int) $search);
                }
            });
        }
        if ($department = (string) $request->input('department', '')) {
            $base->where('service', $department);
        }
        if ($request->boolean('unread')) {
            $base->where('new_for_admin', 1);
        }
        if ($request->boolean('order')) {
            $base->whereNotNull('order_id')->where('order_id', '>', 0);
        }
        $this->filterDays($base, $request);

        $counts = [
            'waiting' => (clone $base)->whereIn('status', self::WAITING)->count(),
            'answered' => (clone $base)->where('status', 'Admin-answer')->count(),
            'closed' => (clone $base)->where('status', 'close')->count(),
            'all' => (clone $base)->count(),
        ];
        $list = (clone $base)->with('User:id,name,mobile');
        match ($filter) {
            'waiting' => $list->whereIn('status', self::WAITING),
            'answered' => $list->where('status', 'Admin-answer'),
            'closed' => $list->where('status', 'close'),
            default => null,
        };
        match ((string) $request->input('sort', '')) {
            'updated_asc' => $list->orderBy('updated_at'),
            'newest' => $list->orderByDesc('id'),
            'oldest' => $list->orderBy('id'),
            default => $list->orderByDesc('updated_at'), // latest update first, every view
        };
        $page = $list->paginate($this->perPage($request, self::PER_PAGE));
        $last = Ticket_Detail::whereIn('id', Ticket_Detail::whereIn('ticket_id', $page->getCollection()->pluck('id'))
            ->selectRaw('max(id)')->groupBy('ticket_id'))->get()->keyBy('ticket_id');

        return response()->json($this->pageMeta($page) + [
            'counts' => $counts,
            'departments' => $this->departments(),
            'tickets' => $page->getCollection()->map(fn (Ticket $t) => $this->summary($t) + [
                'preview' => Str::limit(trim(strip_tags((string) ($last[$t->id]->detail ?? ''))), 120),
            ])->values(),
        ]);
    }

    public function show($id)
    {
        $ticket = Ticket::with('User:id,name,mobile,email')->find($id);
        if (!$ticket) {
            return $this->missing('این تیکت پیدا نشد.');
        }
        if ($ticket->new_for_admin) {
            $ticket->new_for_admin = false;
            $ticket->timestamps = false; // reading it must not move it in the queue
            $ticket->save();
        }
        $messages = Ticket_Detail::where('ticket_id', $ticket->id)->orderBy('id')->get();
        // Edits (update / updateMessage), oldest first.
        $edits = History::where('type', 'ticket_message')->whereIn('post_id', $messages->pluck('id'))->orderBy('id')->get()->groupBy('post_id');
        $ticketEdits = History::where('type', 'ticket')->where('post_id', $ticket->id)->orderByDesc('id')->get();
        $operators = Admin::whereIn('id', $messages->pluck('operator_id')->concat($edits->flatten(1)->pluck('admin_id'))->concat($ticketEdits->pluck('admin_id'))->filter()->unique())->get()
            ->mapWithKeys(fn ($a) => [$a->id => $a->full_name ?: $a->name ?: 'پشتیبان']);

        return response()->json([
            'ticket' => $this->summary($ticket) + [
                'user' => $ticket->User ? ['id' => $ticket->User->id, 'name' => $ticket->User->name, 'mobile' => $ticket->User->mobile, 'email' => $ticket->User->email] : null,
                'departmentValue' => (string) $ticket->service,
            ],
            'departments' => $this->departments(),
            'edits' => $ticketEdits->map(fn ($h) => [
                'id' => $h->id,
                'changes' => $this->describeEdit($this->decode($h->detail)),
                'by' => $operators[$h->admin_id] ?? null,
                'at' => $this->jdate($h->created_at),
            ])->values(),
            'messages' => $messages->map(fn (Ticket_Detail $m) => [
                'id' => $m->id,
                'from' => $m->type === 'admin' ? 'admin' : 'user',
                'operator' => $m->type === 'admin' ? ($operators[$m->operator_id] ?? 'پشتیبان') : null,
                'text' => (string) $m->detail,
                'file' => $m->file ? '/' . ltrim($m->file, '/') : null,
                'createdAt' => $this->jdate($m->created_at),
                'edited' => isset($edits[$m->id]) ? [
                    'original' => (string) ($this->decode($edits[$m->id]->first()->detail)['old'] ?? ''),
                    'by' => $operators[$edits[$m->id]->last()->admin_id] ?? null,
                    'at' => $this->jdate($edits[$m->id]->last()->created_at),
                ] : null,
            ])->values(),
        ]);
    }

    /** Subject, department and related order. The customer is not told, and the ticket keeps its place in the queue. */
    public function update(Request $request, $id)
    {
        $data = $request->validate([
            'subject' => 'required|string|max:150',
            'department' => 'required|in:' . implode(',', array_keys(__('all.Ticket-Type'))),
            'order_id' => 'nullable|integer',
        ], $this->messages() + [
            'subject.required' => 'عنوان تیکت را بنویسید.',
            'department.required' => 'دپارتمان را انتخاب کنید.',
            'order_id.integer' => 'شماره سفارش را فقط با عدد بنویسید.',
        ]);
        $ticket = Ticket::find($id);
        if (!$ticket) {
            return $this->missing('این تیکت پیدا نشد.');
        }
        $orderId = ((int) ($data['order_id'] ?? 0)) ?: null;
        if ($orderId && $orderId !== (int) $ticket->order_id && !Order::where('id', $orderId)->where('user_id', $ticket->user_id)->exists()) {
            return $this->fieldError('order_id', 'این سفارش مال این کاربر نیست.');
        }

        $new = ['subject' => trim($data['subject']), 'service' => (string) $data['department'], 'order_id' => $orderId];
        $old = ['subject' => (string) $ticket->subject, 'service' => (string) $ticket->service, 'order_id' => ((int) $ticket->order_id) ?: null];
        $changed = array_filter($new, fn ($v, $k) => $v !== $old[$k], ARRAY_FILTER_USE_BOTH);
        if (!$changed) {
            return response()->json(['success' => 'چیزی عوض نشده بود.']);
        }
        DB::transaction(function () use ($ticket, $changed, $old) {
            $ticket->forceFill($changed);
            $ticket->timestamps = false; // an edit must not move it in the queue
            $ticket->save();
            $this->logEdit('ticket', $ticket->id, ['old' => array_intersect_key($old, $changed), 'new' => $changed]);
        });

        return response()->json(['success' => 'تیکت ویرایش شد.']);
    }

    /** The text of one message, the customer's or support's. The text before the edit stays in histories (type ticket_message). */
    public function updateMessage(Request $request, $id, $messageId)
    {
        $message = Ticket_Detail::where('ticket_id', $id)->find($messageId);
        if (!$message) {
            return $this->missing('این پیام پیدا نشد.');
        }
        // A message that has an attachment may be left without text.
        $request->validate(['message' => ($message->file ? 'nullable' : 'required') . '|string|max:10000'],
            $this->messages() + ['message.required' => 'متن پیام را بنویسید.']);
        $text = trim((string) $request->input('message'));
        $old = (string) $message->detail;
        if ($text === trim($old)) {
            return response()->json(['success' => 'چیزی عوض نشده بود.']);
        }
        DB::transaction(function () use ($message, $text, $old) {
            $message->detail = $text;
            $message->save();
            $this->logEdit('ticket_message', $message->id, ['old' => $old]);
        });

        return response()->json(['success' => 'پیام ویرایش شد.']);
    }

    private function logEdit(string $type, int $id, array $detail): void
    {
        $history = new History();
        $history->type = $type;
        $history->post_id = $id;
        $history->detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
        $history->admin_id = Auth::guard('admin')->id();
        $history->save();
    }

    /** One readable line per changed field of a ticket edit. */
    private function describeEdit(array $d): array
    {
        $show = fn ($key, $v) => match (true) {
            $v === null || $v === '' => '—',
            $key === 'service' => $this->departments()->firstWhere('value', (string) $v)['label'] ?? (string) $v,
            $key === 'order_id' => "#$v",
            default => "«{$v}»",
        };
        $labels = ['subject' => 'عنوان', 'service' => 'دپارتمان', 'order_id' => 'سفارش'];
        $lines = [];
        foreach ($d['new'] ?? [] as $key => $v) {
            $lines[] = ($labels[$key] ?? $key) . ': از ' . $show($key, $d['old'][$key] ?? null) . ' به ' . $show($key, $v);
        }
        return $lines;
    }

    private function departments()
    {
        return collect(__('all.Ticket-Type'))->map(fn ($label, $id) => ['value' => (string) $id, 'label' => (string) $label])->values();
    }

    private function fieldError(string $field, string $message)
    {
        return response()->json(['error' => [$message], 'errors' => [$field => [$message]]], 422);
    }

    public function reply(Request $request, $id)
    {
        $request->validate([
            'message' => 'required|string|max:10000',
            'file' => 'nullable|file|mimes:png,jpg,jpeg,webp,pdf|max:2048',
            'close' => 'nullable|boolean',
        ], $this->messages() + [
            'message.required' => 'متن پاسخ را بنویسید.',
            'file.mimes' => 'فقط تصویر (PNG، JPG، WebP) یا PDF پیوست کنید.',
            'file.max' => 'حجم پیوست حداکثر ۲ مگابایت باشد.',
        ]);
        $ticket = Ticket::find($id);
        if (!$ticket) {
            return $this->missing('این تیکت پیدا نشد.');
        }
        $detail = new Ticket_Detail();
        $detail->forceFill([
            'ticket_id' => $ticket->id,
            'operator_id' => Auth::guard('admin')->id(),
            'detail' => $request->input('message'),
            'type' => 'admin',
        ]);
        if ($request->hasFile('file')) {
            $detail->file = $this->UploadUserTicketImage($request->file('file'));
        }
        $detail->save();

        $ticket->status = $request->boolean('close') ? 'close' : 'Admin-answer';
        $ticket->new_for_user = true;
        $ticket->new_for_admin = false;
        $ticket->save();
        // «پاسخ تیکت» pattern from admin › پیامک; sends nothing until it has a template id.
        app(\App\Services\Sms::class)->notifyUser($ticket->user_id, 'ticket_answer', ['NUM' => $ticket->id]);

        return response()->json(['success' => $request->boolean('close') ? 'پاسخ ارسال و تیکت بسته شد.' : 'پاسخ ارسال شد.']);
    }

    public function setStatus(Request $request, $id)
    {
        $request->validate(['open' => 'required|boolean'], $this->messages());
        $ticket = Ticket::find($id);
        if (!$ticket) {
            return $this->missing('این تیکت پیدا نشد.');
        }
        $ticket->status = $request->boolean('open') ? 'User-answer' : 'close';
        $ticket->save();

        return response()->json(['success' => $request->boolean('open') ? 'تیکت دوباره باز شد.' : 'تیکت بسته شد.']);
    }

    /** Closes the tickets ticked in the list (the «بستن همه» bulk action). */
    public function bulkClose(Request $request)
    {
        $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer'], $this->messages());
        $n = Ticket::whereIn('id', $request->input('ids'))->where('status', '!=', 'close')->update(['status' => 'close']);

        return response()->json(['success' => $n ? "$n تیکت بسته شد." : 'تیکت‌های انتخاب‌شده از قبل بسته بودند.', 'closed' => $n]);
    }

    private function summary(Ticket $t): array
    {
        return [
            'id' => $t->id,
            'subject' => (string) $t->subject,
            'department' => __('all.Ticket-Type.' . $t->service) !== 'all.Ticket-Type.' . $t->service ? __('all.Ticket-Type.' . $t->service) : null,
            'status' => match ($t->status) {
                'Admin-answer' => 'answered',
                'close' => 'closed',
                default => 'waiting',
            },
            'statusLabel' => __('all.tickets.' . $t->status) !== 'all.tickets.' . $t->status ? __('all.tickets.' . $t->status) : (string) $t->status,
            'unread' => (bool) $t->new_for_admin,
            'orderId' => $t->order_id ? (int) $t->order_id : null,
            'userName' => $t->User?->name,
            'userMobile' => $t->User?->mobile,
            'createdAt' => $this->jdate($t->created_at),
            'updatedAt' => $this->jdate($t->updated_at),
            'updatedTs' => $t->updated_at ? strtotime((string) $t->updated_at) : null,
        ];
    }
}
