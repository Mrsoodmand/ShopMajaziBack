import { useEffect, useState } from 'react';
import { CheckCheck, Link2, Mail, MailOpen, Phone, Trash2 } from 'lucide-react';
import { ApiError, postJson, useQuery } from '../../lib/api';
import { useBoot } from '../../lib/boot';
import { refreshMenuCounts } from '../../components/Shell';
import { Badge } from '../../components/Status';
import { CopyButton, ErrorState, FilterTabs, Notice, SkeletonRows } from '../../components/ui';
import { ConfirmButton, PageHeader, useListParams } from '../../components/list';
import { FilterBar, ListEmpty, ListPager, isFiltered, type FilterDef } from '../../components/DataList';

/** Messages from the site's /contact-us form (Admin\ContactMessageApiController). */
type Message = {
    id: number;
    name: string;
    mobile: string | null;
    email: string | null;
    subject: string;
    message: string;
    read: boolean;
    hasLink: boolean;
    createdAt: string | null;
};
type MessagesPage = { page: number; lastPage: number; total: number; perPage: number; counts: Record<string, number>; messages: Message[] };

const API = '/admin/api/contact-messages';
const filters = [
    { id: 'unread', label: 'خوانده‌نشده' },
    { id: 'read', label: 'خوانده‌شده' },
    { id: 'all', label: 'همه' },
];
const filterDefs: FilterDef[] = [{ type: 'dates', label: 'تاریخ ارسال' }];
const sorts = [
    { value: '', label: 'جدیدترین' },
    { value: 'oldest', label: 'قدیمی‌ترین' },
];

export default function ContactMessagesPage() {
    const { csrfToken } = useBoot();
    const list = useListParams({ status: 'unread', q: '', sort: '', per: '', from: '', to: '' });
    const { data, error, loading, reload } = useQuery<MessagesPage>(`${API}?${list.query}`);
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [notice, setNotice] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    // A new page of results starts with nothing selected.
    useEffect(() => setSelected(new Set()), [list.query]);

    async function act(url: string, payload: unknown) {
        setBusy(true);
        try {
            const res = await postJson<{ success: string }>(url, csrfToken, payload);
            setNotice(res.success);
            setSelected(new Set());
            reload();
            refreshMenuCounts();
        } catch (e) {
            setNotice((e as ApiError).message);
        } finally {
            setBusy(false);
        }
    }

    const rows = data?.messages ?? [];
    const allOnPage = rows.length > 0 && rows.every((m) => selected.has(m.id));
    const toggle = (id: number) => {
        const next = new Set(selected);
        if (next.has(id)) next.delete(id);
        else next.add(id);
        setSelected(next);
    };
    const bulk = (action: 'read' | 'unread' | 'delete') => act(`${API}/bulk`, { ids: [...selected], action });
    const unread = data?.counts.unread ?? 0;

    return (
        <div className="mx-auto max-w-[1280px]">
            <PageHeader
                title="پیام‌های تماس با ما"
                subtitle="پیام‌هایی که از فرم صفحه تماس با ما فرستاده شده‌اند."
                actions={
                    list.values.status === 'unread' && unread > 0 ? (
                        <ConfirmButton
                            label="همه خوانده شد"
                            confirmLabel="بله، همه"
                            question={`همه ${unread.toLocaleString('fa-IR')} پیام خوانده‌نشده، خوانده‌شده علامت بخورند؟`}
                            icon={<CheckCheck aria-hidden size={16} />}
                            busy={busy}
                            onConfirm={() => act(`${API}/bulk`, { all: true, action: 'read' })}
                        />
                    ) : null
                }
            />

            <FilterBar
                views={<FilterTabs label="وضعیت پیام" items={filters} value={list.values.status} counts={data?.counts} attention="unread" onChange={(status) => list.update({ status })} />}
                search={{ label: 'جستجوی پیام', placeholder: 'نام، موبایل، ایمیل، موضوع یا متن' }}
                filters={filterDefs}
                sort={{ options: sorts }}
                values={list.values}
                onChange={list.update}
                total={data?.total}
                noun="پیام"
                loading={loading}
                onRefresh={reload}
            />

            {notice && (
                <div className="mb-4">
                    <Notice>{notice}</Notice>
                </div>
            )}

            {rows.length > 0 && (
                <div className="sticky top-16 z-[5] mb-3 flex flex-wrap items-center gap-2 rounded-xl border border-stroke bg-surface/95 px-4 py-2.5 backdrop-blur">
                    <label className="flex cursor-pointer items-center gap-2 font-medium">
                        <input
                            type="checkbox"
                            className="size-4 accent-[var(--primary)]"
                            checked={allOnPage}
                            onChange={() => setSelected(allOnPage ? new Set() : new Set(rows.map((m) => m.id)))}
                        />
                        {selected.size ? <span className="num">{selected.size} انتخاب‌شده</span> : 'انتخاب همه در این صفحه'}
                    </label>
                    {selected.size > 0 && (
                        <div className="ms-auto flex flex-wrap items-center gap-2">
                            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => bulk('read')}>
                                <MailOpen aria-hidden size={16} />
                                خوانده شد
                            </button>
                            <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => bulk('unread')}>
                                <Mail aria-hidden size={16} />
                                خوانده‌نشده
                            </button>
                            <ConfirmButton
                                label="حذف"
                                confirmLabel="حذف همیشگی"
                                question={`${selected.size} پیام حذف شود؟`}
                                icon={<Trash2 aria-hidden size={16} />}
                                busy={busy}
                                className="btn btn-secondary text-error"
                                onConfirm={() => bulk('delete')}
                            />
                        </div>
                    )}
                </div>
            )}

            <section aria-label="فهرست پیام‌ها" aria-busy={loading}>
                {error ? (
                    <ErrorState error={error} onRetry={reload} boxed />
                ) : !data ? (
                    <div className="rounded-xl border border-stroke bg-surface shadow-card">
                        <SkeletonRows />
                    </div>
                ) : rows.length === 0 ? (
                    <div className="rounded-xl border border-stroke bg-surface shadow-card">
                        <ListEmpty filtered={isFiltered(list.values, ['status'])} onClear={() => list.update({ q: '', from: '', to: '' })}>
                            {list.values.status === 'unread' ? 'پیام خوانده‌نشده‌ای نیست.' : 'پیامی در این فهرست نیست.'}
                        </ListEmpty>
                    </div>
                ) : (
                    <ul className={`space-y-3 transition-opacity ${loading ? 'opacity-60' : ''}`}>
                        {rows.map((m) => (
                            <MessageCard key={m.id} message={m} selected={selected.has(m.id)} onToggle={() => toggle(m.id)} busy={busy} act={act} />
                        ))}
                    </ul>
                )}
            </section>
            {data && (
                <ListPager
                    page={data.page}
                    lastPage={data.lastPage}
                    total={data.total}
                    perPage={data.perPage}
                    noun="پیام"
                    onPage={(p) => list.update({ page: String(p) })}
                    onPer={(n) => list.update({ per: String(n) })}
                />
            )}
        </div>
    );
}

function MessageCard({
    message: m,
    selected,
    onToggle,
    busy,
    act,
}: {
    message: Message;
    selected: boolean;
    onToggle: () => void;
    busy: boolean;
    act: (url: string, payload: unknown) => Promise<void>;
}) {
    const replySubject = encodeURIComponent(`پاسخ: ${m.subject}`);
    return (
        <li className={`rounded-xl border bg-surface p-4 sm:p-5 ${selected ? 'border-primary' : 'border-stroke'}`}>
            <div className="flex gap-3">
                <input type="checkbox" className="mt-1 size-4 shrink-0 accent-[var(--primary)]" checked={selected} onChange={onToggle} aria-label={`انتخاب پیام ${m.name}`} />
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div className="min-w-0">
                            <p dir="auto" className={`flex items-center gap-2 break-words text-[15px] ${m.read ? 'font-medium' : 'font-bold'}`}>
                                {!m.read && <span aria-hidden className="size-2 shrink-0 rounded-full bg-primary" />}
                                {m.subject || 'بی‌موضوع'}
                            </p>
                            <p className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px] text-muted">
                                <span className="font-medium text-body">{m.name || 'بی‌نام'}</span>
                                {m.mobile && (
                                    <span className="inline-flex items-center gap-1">
                                        <a href={`tel:${m.mobile}`} dir="ltr" className="num hover:underline">{m.mobile}</a>
                                        <CopyButton value={m.mobile} label="کپی موبایل" />
                                    </span>
                                )}
                                {m.email && (
                                    <span className="inline-flex items-center gap-1">
                                        <a href={`mailto:${m.email}`} dir="ltr" className="break-all hover:underline">{m.email}</a>
                                        <CopyButton value={m.email} label="کپی ایمیل" />
                                    </span>
                                )}
                                <span dir="ltr" className="num">{m.createdAt}</span>
                                {m.hasLink && (
                                    <span className="inline-flex items-center gap-1 rounded-full bg-warn-soft px-2 py-0.5 text-[12px] font-medium text-warn">
                                        <Link2 aria-hidden size={12} />
                                        دارای لینک
                                    </span>
                                )}
                            </p>
                        </div>
                        {m.read ? <Badge tone="neutral" icon={MailOpen} label="خوانده‌شده" /> : <Badge tone="info" icon={Mail} label="جدید" />}
                    </div>

                    {/* Plain text: messages are not trusted HTML. */}
                    <p dir="auto" className="mt-3 break-words whitespace-pre-wrap">{m.message}</p>

                    <div className="mt-3 flex flex-wrap gap-2">
                        <button
                            type="button"
                            className="btn btn-secondary min-h-9"
                            disabled={busy}
                            onClick={() => act(`${API}/${m.id}/status`, { status: m.read ? 'unread' : 'read' })}
                        >
                            {m.read ? <Mail aria-hidden size={16} /> : <MailOpen aria-hidden size={16} />}
                            {m.read ? 'خوانده‌نشده' : 'خوانده شد'}
                        </button>
                        {m.mobile && (
                            <a href={`tel:${m.mobile}`} className="btn btn-ghost min-h-9">
                                <Phone aria-hidden size={16} />
                                تماس
                            </a>
                        )}
                        {m.email && (
                            <a href={`mailto:${m.email}?subject=${replySubject}`} className="btn btn-ghost min-h-9">
                                <Mail aria-hidden size={16} />
                                پاسخ با ایمیل
                            </a>
                        )}
                        <ConfirmButton
                            label="حذف"
                            confirmLabel="حذف همیشگی"
                            question="این پیام حذف شود؟"
                            icon={<Trash2 aria-hidden size={16} />}
                            busy={busy}
                            className="btn btn-ghost min-h-9 text-error"
                            onConfirm={() => act(`${API}/bulk`, { ids: [m.id], action: 'delete' })}
                        />
                    </div>
                </div>
            </div>
        </li>
    );
}
