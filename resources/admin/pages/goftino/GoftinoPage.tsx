import { useEffect, useState } from 'react';
import { PlugZap } from 'lucide-react';
import { postJson, useQuery } from '../../lib/api';
import { useSave } from '../../lib/useSave';
import { jalali } from '../../lib/dates';
import { count } from '../../lib/format';
import { EditorLayout } from '../../components/EditorLayout';
import { Field } from '../../components/form';
import { AttentionBar } from '../../components/list';
import { CopyButton, ErrorState, Panel } from '../../components/ui';

// Admin › گفتینو و ربات‌ها (Admin\GoftinoApiController, packages/goftino-bridge): the Goftino key and the Telegram and
// Bale bot tokens. Saving a token connects the bot to this site; only Goftino's own webhook is pasted by hand.

type Source = 'panel' | 'env' | null;
type Bot = { platform: 'telegram' | 'bale'; label: string; token: string | null; source: Source; connected: boolean; username: string | null; connectedAt: string | null };
type State = {
    goftino: { key: string | null; source: Source; webhook: string };
    bots: Bot[];
    messages: { sent: number; pending: number; failed: number };
};
type Taken = { platform: Bot['platform']; username: string; host: string };
type Answer = { success: string } & State & { taken?: Taken[] };
type Name = 'goftino_key' | 'telegram_token' | 'bale_token';

const API = '/admin/api/goftino';
const LABELS: Record<Name, string> = { goftino_key: 'کلید گفتینو', telegram_token: 'توکن تلگرام', bale_token: 'توکن بله' };

export default function GoftinoPage() {
    const query = useQuery<State>(API);
    const save = useSave();
    const [state, setState] = useState<State | null>(null);
    const [typed, setTyped] = useState<Partial<Record<Name, string>>>({});
    const [remove, setRemove] = useState<Name[]>([]);
    // A bot that works for another site, and what to send again if the admin agrees to take it over.
    const [taken, setTaken] = useState<{ bots: Taken[]; again: () => void } | null>(null);

    useEffect(() => {
        if (query.data) setState(query.data);
    }, [query.data]);

    if (query.error) return <ErrorState error={query.error} onRetry={query.reload} boxed />;
    if (!state) {
        return (
            <div className="mx-auto max-w-[1280px]" aria-label="در حال بارگذاری">
                <div className="skeleton mb-6 h-7 w-64" />
                <div className="skeleton h-96 rounded-xl" />
            </div>
        );
    }

    async function send(url: string, payload: (takeOver: Taken[]) => unknown, takeOver: Taken[], done: () => void) {
        setTaken(null);
        const res = await save.run<Answer>(url, null, () => postJson<Answer>(url, save.csrfToken, payload(takeOver)));
        if (!res) return;
        if (res.taken?.length) {
            const bots = res.taken;
            save.clearSaved(); // nothing was saved yet
            setTaken({ bots, again: () => send(url, payload, [...takeOver, ...bots], done) });
            return;
        }
        setState(res);
        done();
    }

    const submit = () =>
        send(API, (t) => ({ ...typed, remove, take_over: t.map((b) => b.platform) }), [], () => {
            setTyped({});
            setRemove([]);
        });
    const connect = (platform: string) => send(`${API}/${platform}/connect`, (t) => ({ take_over: t.length > 0 }), [], () => {});

    const type = (name: Name, value: string) => {
        save.clearSaved();
        setTaken(null);
        setTyped((t) => ({ ...t, [name]: value }));
        setRemove((r) => r.filter((n) => n !== name));
    };

    const secret = (name: Name, masked: string | null, source: Source, where: string) => {
        const removing = remove.includes(name);
        return (
            <Field
                label={LABELS[name]}
                error={save.errors[name]}
                hint={
                    removing ? (
                        <>
                            با ذخیره‌کردن حذف می‌شود.{' '}
                            <button type="button" className="underline underline-offset-4" onClick={() => setRemove((r) => r.filter((n) => n !== name))}>
                                نگه داشتن
                            </button>
                        </>
                    ) : (
                        <>
                            {source === 'env'
                                ? 'فعلاً از فایل .env سرور خوانده می‌شود؛ با واردکردن مقدار جدید اینجا جایگزین می‌شود.'
                                : masked
                                  ? 'رمزنگاری‌شده ذخیره شده و فقط ۴ کاراکتر آخر نمایش داده می‌شود.'
                                  : where}
                            {source === 'panel' && !typed[name] && (
                                <>
                                    {' '}
                                    <button
                                        type="button"
                                        className="text-error underline-offset-4 hover:underline"
                                        aria-label={`حذف ${LABELS[name]}`}
                                        onClick={() => {
                                            save.clearSaved();
                                            setRemove((r) => [...r, name]);
                                        }}
                                    >
                                        حذف
                                    </button>
                                </>
                            )}
                        </>
                    )
                }
            >
                {(p) => (
                    <input
                        {...p}
                        dir="ltr"
                        autoComplete="off"
                        spellCheck={false}
                        className="field latin"
                        placeholder={masked && !removing ? `${masked} (بدون تغییر)` : ''}
                        value={typed[name] ?? ''}
                        onChange={(e) => type(name, e.target.value)}
                    />
                )}
            </Field>
        );
    };

    const problems = [
        ...Object.entries(save.errors).map(([k, message]) => ({ label: LABELS[k as Name] ?? 'تنظیمات', message })),
        ...(save.failure ? [{ label: 'ذخیره', message: save.failure }] : []),
    ];
    const { goftino, bots, messages } = state;

    return (
        <EditorLayout
            backTo="/"
            backLabel="داشبورد"
            title="گفتینو و ربات‌ها"
            subtitle="پیام مشتریان در تلگرام و بله به گفتینو می‌رسد و پاسخ شما از همان ربات برایشان فرستاده می‌شود."
            onSubmit={submit}
            saving={save.saving}
            saveLabel="ذخیره و اتصال"
            saved={save.saved}
            problems={problems}
            tabbed={false}
            side={
                <dl className="m-0 space-y-1.5">
                    {[
                        ...bots.map((b) => [`ربات ${b.label}`, b.connected ? 'وصل' : b.token ? 'وصل نیست' : 'بدون توکن']),
                        ['پیام‌های ۷ روز اخیر', count(messages.sent)],
                        ['در صف ارسال', count(messages.pending)],
                        ['ارسال‌نشده (۷ روز)', count(messages.failed)],
                    ].map(([label, value]) => (
                        <div key={label} className="flex items-baseline justify-between gap-3">
                            <dt className="text-muted">{label}</dt>
                            <dd className="num m-0">{value}</dd>
                        </div>
                    ))}
                </dl>
            }
        >
            {taken && (
                <AttentionBar
                    action={
                        <div className="flex gap-2">
                            <button type="button" className="btn btn-danger" disabled={save.saving} onClick={taken.again}>
                                قطع از آنجا و اتصال به این سایت
                            </button>
                            <button type="button" className="btn btn-ghost" onClick={() => setTaken(null)}>
                                انصراف
                            </button>
                        </div>
                    }
                >
                    {taken.bots.map((b) => (
                        <span key={b.platform} className="block">
                            ربات <bdi dir="ltr">@{b.username}</bdi> الان به <bdi dir="ltr">{b.host}</bdi> وصل است. اگر به این سایت وصل شود، آنجا دیگر پیامی نمی‌گیرد. هنوز چیزی ذخیره نشده است.
                        </span>
                    ))}
                </AttentionBar>
            )}

            <Panel title="ربات‌ها">
                <div className="space-y-4">
                    {bots.map((b) => (
                        <section key={b.platform} aria-label={`ربات ${b.label}`} className="rounded-xl border border-stroke p-4">
                            <div className="mb-3 flex flex-wrap items-center gap-3">
                                <h3 className="m-0 text-[16px] font-bold">{b.label}</h3>
                                <span className={`rounded-full px-2 py-0.5 text-[12px] ${b.connected ? 'bg-primary/10 text-primary' : b.token ? 'bg-warn-soft text-warn' : 'bg-surface-2 text-muted'}`}>
                                    {b.connected ? 'وصل' : b.token ? 'وصل نیست' : 'بدون توکن'}
                                </span>
                                {b.connected && (
                                    <span className="text-[13px] text-muted">
                                        <bdi dir="ltr">@{b.username}</bdi>
                                        {b.connectedAt && ` · ${jalali(new Date(b.connectedAt))}`}
                                    </span>
                                )}
                                {b.token && (
                                    <button type="button" className="btn btn-secondary ms-auto" disabled={save.saving} onClick={() => connect(b.platform)}>
                                        <PlugZap aria-hidden className="size-4" />
                                        {b.connected ? 'اتصال دوباره' : 'اتصال ربات'}
                                    </button>
                                )}
                            </div>
                            {secret(`${b.platform}_token`, b.token, b.source, b.platform === 'telegram' ? 'توکن را از BotFather در تلگرام بگیرید.' : 'توکن را از BotFather در بله بگیرید.')}
                        </section>
                    ))}
                    <p className="m-0 text-[13px] text-muted">با ذخیره‌کردن توکن تازه، ربات خودش به سایت وصل می‌شود و ربات قبلی قطع می‌شود.</p>
                </div>
            </Panel>

            <Panel title="گفتینو">
                <div className="space-y-4">
                    {secret('goftino_key', goftino.key, goftino.source, 'کلید را از بخش API در تنظیمات گفتینو بردارید.')}
                    <div>
                        <span className="mb-1 block font-medium">
                            آدرس وب‌هوک
                            <CopyButton value={goftino.webhook} label="آدرس وب‌هوک" />
                        </span>
                        <p dir="ltr" className="latin m-0 rounded-lg bg-surface-2 px-3 py-2 text-[13px] break-all">
                            {goftino.webhook}
                        </p>
                        <p className="mt-1.5 text-[13px] text-muted">
                            این آدرس را یک بار در تنظیمات گفتینو، بخش وب‌هوک، بگذارید تا پاسخ‌هایتان به مشتری برسد. گفتینو راهی برای تنظیم خودکارش ندارد. آن را به کسی ندهید.
                        </p>
                    </div>
                </div>
            </Panel>
        </EditorLayout>
    );
}
