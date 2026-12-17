import { useState, type FormEvent } from 'react';
import { KeyRound, Network, Pencil, Plus } from 'lucide-react';
import { postJson, useQuery } from '../../lib/api';
import { useSave } from '../../lib/useSave';
import { jalali } from '../../lib/dates';
import { Field, Switch } from '../../components/form';
import { CopyButton, ErrorState, Notice, Panel } from '../../components/ui';

// Admin › سایت‌های درگاه (super-admin; Admin\GatewaySiteApiController, config/external_gateway.php): websites that
// take payments through this site. Each gets a panel login (/gateway) and an API key, shown once. A site is switched
// off, never deleted, so its payment history stays complete.

type Site = {
    id: number; name: string; domain: string; gateway: string; username: string; active: boolean;
    paidCount: number; paidToman: number; lastLoginAt: string | null; createdAt: string | null;
};
type Gateway = { key: string; label: string; ready: boolean };
type Data = { sites: Site[]; gateways: Gateway[]; loginUrl: string; apiBase: string };
type Draft = { id?: number; name: string; domain: string; gateway: string; username: string; password: string; active: boolean };
type KeyAnswer = { success?: string; apiKey: string; site: string };

const API = '/admin/api/gateway-sites';
const fa = (n: number) => n.toLocaleString('fa-IR');

export default function GatewaySitesPage() {
    const { data, error, reload } = useQuery<Data>(API);
    const save = useSave();
    const [draft, setDraft] = useState<Draft | null>(null);
    const [key, setKey] = useState<KeyAnswer | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [failed, setFailed] = useState<string | null>(null);

    if (error) return <ErrorState error={error} onRetry={reload} boxed />;
    if (!data) return <div className="skeleton mx-auto h-96 max-w-[960px] rounded-xl" />;

    const label = (g: string) => data.gateways.find((x) => x.key === g)?.label ?? g;
    const set = (patch: Partial<Draft>) => setDraft((d) => (d ? { ...d, ...patch } : d));
    const open = (d: Draft) => { save.clearSaved(); setNotice(null); setFailed(null); setKey(null); setDraft(d); };

    async function submit(e: FormEvent) {
        e.preventDefault();
        if (!draft) return;
        const res = await save.run<{ success?: string; apiKey?: string; site?: string }>(draft.id ? `${API}/${draft.id}` : API, draft);
        if (res) {
            if (res.apiKey) setKey({ apiKey: res.apiKey, site: res.site ?? draft.name });
            setNotice(res.success ?? 'ذخیره شد.');
            setDraft(null);
            reload();
        }
    }

    async function renewKey(s: Site) {
        if (!window.confirm(`کلید فعلی «${s.name}» فوراً از کار می‌افتد. ادامه می‌دهید؟`)) return;
        setNotice(null);
        setFailed(null);
        try {
            const res = await postJson<KeyAnswer>(`${API}/${s.id}/key`, save.csrfToken, {});
            setKey(res);
            setNotice(res.success ?? null);
        } catch (err) {
            setFailed((err as Error).message);
        }
    }

    const notReady = data.gateways.filter((g) => !g.ready);

    return (
        <div className="mx-auto grid max-w-[960px] gap-5">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="text-xl font-bold">سایت‌های درگاه</h1>
                    <p className="mt-1 text-muted">سایت‌هایی که پرداخت‌هایشان را از درگاه این سایت می‌گیرند. هر سایت یک کلید API برای پرداخت و یک نام کاربری برای پنل خودش دارد.</p>
                </div>
                {!draft && (
                    <button type="button" className="btn btn-primary" onClick={() => open({ name: '', domain: '', gateway: data.gateways[0]?.key ?? 'zarinpal', username: '', password: '', active: true })}>
                        <Plus aria-hidden size={16} />
                        افزودن سایت
                    </button>
                )}
            </div>

            {notice && <Notice>{notice}</Notice>}
            {failed && <p role="alert" className="rounded-xl bg-error-soft px-3 py-2.5 font-medium text-error">{failed}</p>}
            {notReady.length > 0 && (
                <p role="status" className="rounded-xl bg-surface-2 px-3 py-2.5 text-[13px]">
                    مرچنت {notReady.map((g) => g.label).join(' و ')} تنظیم نشده است؛ سایت‌هایی که این درگاه را دارند تا تنظیم آن در «درگاه‌های پرداخت» نمی‌توانند پرداخت باز کنند.
                </p>
            )}

            {key && (
                <Panel title={`کلید API ${key.site}`}>
                    <p className="text-[13px] text-muted">همین حالا آن را برای برنامه‌نویس سایت بفرستید. این کلید دیگر نمایش داده نمی‌شود.</p>
                    <p className="mt-2 flex flex-wrap items-center gap-2">
                        <code dir="ltr" className="num break-all rounded-lg bg-surface-2 px-3 py-2">{key.apiKey}</code>
                        <CopyButton value={key.apiKey} label="کلید API" />
                    </p>
                </Panel>
            )}

            {draft && (
                <Panel title={draft.id ? 'ویرایش سایت' : 'سایت جدید'}>
                    <form onSubmit={submit} className="grid gap-4" noValidate autoComplete="off">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field label="نام" error={save.errors.name}>
                                {(p) => <input {...p} className="field" value={draft.name} onChange={(e) => set({ name: e.target.value })} maxLength={150} />}
                            </Field>
                            <Field label="دامنه" hint="مثل example.com؛ مشتری بعد از پرداخت فقط به همین دامنه و زیردامنه‌هایش برمی‌گردد." error={save.errors.domain}>
                                {(p) => <input {...p} dir="ltr" className="field" value={draft.domain} onChange={(e) => set({ domain: e.target.value })} maxLength={190} placeholder="example.com" />}
                            </Field>
                            <Field label="درگاه" error={save.errors.gateway}>
                                {(p) => (
                                    <select {...p} className="field" value={draft.gateway} onChange={(e) => set({ gateway: e.target.value })}>
                                        {data.gateways.map((g) => <option key={g.key} value={g.key}>{g.label}{g.ready ? '' : ' (مرچنت تنظیم نشده)'}</option>)}
                                    </select>
                                )}
                            </Field>
                            <Field label="نام کاربری پنل" error={save.errors.username}>
                                {(p) => <input {...p} dir="ltr" className="field" value={draft.username} onChange={(e) => set({ username: e.target.value })} maxLength={100} />}
                            </Field>
                            <Field label="رمز عبور پنل" hint={draft.id ? 'خالی بگذارید تا تغییر نکند. تغییر آن، ورودهای باز را می‌بندد.' : 'دست‌کم ۸ کاراکتر.'} error={save.errors.password}>
                                {(p) => <input {...p} dir="ltr" type="password" autoComplete="new-password" className="field" value={draft.password} onChange={(e) => set({ password: e.target.value })} maxLength={200} />}
                            </Field>
                        </div>
                        <Switch label="فعال" hint="سایت غیرفعال نه پرداخت تازه باز می‌کند و نه وارد پنل می‌شود." checked={draft.active} onChange={(active) => set({ active })} />
                        {save.failure && <p role="alert" className="font-medium text-error">{save.failure}</p>}
                        <div className="flex flex-wrap gap-2">
                            <button type="submit" className="btn btn-primary" disabled={save.saving}>{save.saving ? 'در حال ذخیره…' : 'ذخیره سایت'}</button>
                            <button type="button" className="btn btn-secondary" onClick={() => setDraft(null)}>انصراف</button>
                        </div>
                    </form>
                </Panel>
            )}

            <Panel title="سایت‌ها">
                {data.sites.length === 0 ? (
                    <p className="text-muted">هنوز سایتی اضافه نشده است.</p>
                ) : (
                    <ul className="m-0 grid list-none gap-3 p-0">
                        {data.sites.map((s) => (
                            <li key={s.id} className={`rounded-xl border border-stroke p-4 ${s.active ? '' : 'opacity-60'}`}>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="flex items-center gap-2 font-bold">
                                            <Network aria-hidden size={16} className="text-muted" />
                                            {s.name}
                                            {!s.active && <span className="rounded-full bg-surface-2 px-2 py-0.5 text-[12px] font-normal text-muted">غیرفعال</span>}
                                        </p>
                                        <p className="mt-1 text-[13px] text-muted">
                                            <bdi dir="ltr">{s.domain}</bdi> · {label(s.gateway)} · کاربر <bdi dir="ltr">{s.username}</bdi>
                                        </p>
                                        <p className="mt-1 text-[13px] text-muted">
                                            <span className="num">{fa(s.paidCount)}</span> پرداخت موفق · <span className="num">{fa(s.paidToman)}</span> تومان
                                            {' · '}آخرین ورود {s.lastLoginAt ? <span className="num">{jalali(new Date(s.lastLoginAt))}</span> : '—'}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap gap-1">
                                        <button type="button" className="btn btn-secondary h-8 px-3" onClick={() => open({ id: s.id, name: s.name, domain: s.domain, gateway: s.gateway, username: s.username, password: '', active: s.active })}>
                                            <Pencil aria-hidden size={14} />
                                            ویرایش
                                        </button>
                                        <button type="button" className="btn btn-ghost h-8 px-3" onClick={() => renewKey(s)}>
                                            <KeyRound aria-hidden size={14} />
                                            کلید تازه
                                        </button>
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>

            <Panel title="برای سایت‌ها">
                <div className="grid gap-2 text-[13px]">
                    <p className="flex flex-wrap items-center gap-2">ورود به پنل: <bdi dir="ltr" className="num">{data.loginUrl}</bdi> <CopyButton value={data.loginUrl} label="نشانی ورود" /></p>
                    <p className="flex flex-wrap items-center gap-2">نشانی API: <bdi dir="ltr" className="num">{data.apiBase}</bdi> <CopyButton value={data.apiBase} label="نشانی API" /></p>
                    <p className="text-muted">
                        هر درخواست سرور سایت سربرگ <bdi dir="ltr">Authorization: Bearer &lt;کلید API&gt;</bdi> دارد:
                        {' '}<bdi dir="ltr">POST /step-one</bdi> با price (تومان)، paymentId و callback برای باز کردن پرداخت، و
                        {' '}<bdi dir="ltr">GET /verify?id=…</bdi> برای تایید. اولین پاسخ «پرداخت‌شده» data.status = 1 دارد و بعدی‌ها 2.
                    </p>
                </div>
            </Panel>
        </div>
    );
}
