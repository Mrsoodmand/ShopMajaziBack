import { useEffect, useState } from 'react';
import { count, parseDecimal } from '../../lib/format';
import { useNavigate, useParams } from 'react-router';
import { useQuery } from '../../lib/api';
import { useSave } from '../../lib/useSave';
import { EditorLayout } from '../../components/EditorLayout';
import { Field, ImageField, RowsEditor, Switch } from '../../components/form';
import { RichText } from '../../components/RichText';
import { PriceReceipt, usd } from '../../components/PriceReceipt';
import { ErrorState, Panel } from '../../components/ui';
import { EditorSkeleton, problemsFrom } from '../../components/list';

// profit: the plan's own profit ('' = the account's, else the dollar's; Pricing::planRate).
type Plan = { id?: number; name: string; enName: string; months: string; price: string; discount: string; profit: string; count: string; live: boolean; popular: boolean };
// An add-on question the buyer answers at checkout; each option may add an amount (dollars or Toman) to the price.
type AddonOption = { id: string; label: string; labelEn: string; amount: string; currency: 'usd' | 'toman' };
type Addon = { id: string; question: string; questionEn: string; options: AddonOption[] };
// Letter-first ids keep them string keys on the server (AccountOrders::addonId).
const newId = () => 'a' + Math.random().toString(36).slice(2, 9);
const newOption = (label = '', amount = ''): AddonOption => ({ id: newId(), label, labelEn: '', amount, currency: 'usd' });
// «مبلغ دلخواه» (plans off): a currency the buyer may type an amount in, with its limits (AccountOrders::amountRules).
type AmountRow = { currency: number; min: string; max: string };
type AmountCurrency = { id: number; name: string; sign: string; market: number; profit: number };
type OrderField = { name: string; title: string; type: 'text' | 'select'; options: string[]; width: string };
type Account = {
    name: string;
    slug: string;
    live: boolean;
    withPlans: boolean;
    amount: AmountRow[];
    amountCurrencies?: AmountCurrency[];
    categories?: { slug: string; name: string }[];
    currency: 'dollar' | 'toman';
    commission: string;
    // Its own profit on the market dollar; '' = the dollar's profit (admin › ارزها و سود).
    profit: string;
    pricing?: { marketDollar: number; dollarProfit: number };
    short: string;
    content: string;
    image: string;
    metaTitle: string;
    metaDesc: string;
    headHtml: string;
    // Storefront (/accounts). Empty = guessed from the fields above.
    enName: string;
    tagline: string;
    taglineEn: string;
    category: string;
    color: string;
    activation: '' | 'own' | 'login' | 'ready';
    delivery: string;
    deliveryEn: string;
    popular: boolean;
    // Header menu (at most 6 accounts) and the home page's shop window; none chosen = the site's built-in lists.
    inMenu: boolean;
    onHome: boolean;
    sort: string;
    fields: OrderField[];
    notes: { label: string; value: string }[];
    addons: Addon[];
    plans: Plan[];
};

const blank: Account = {
    name: '',
    slug: '',
    live: false,
    withPlans: true,
    amount: [],
    currency: 'dollar',
    commission: '',
    profit: '',
    short: '',
    content: '',
    image: '',
    metaTitle: '',
    metaDesc: '',
    headHtml: '',
    enName: '',
    tagline: '',
    taglineEn: '',
    category: '',
    color: '',
    activation: '',
    delivery: '',
    deliveryEn: '',
    popular: false,
    inMenu: false,
    onHome: false,
    sort: '',
    fields: [{ name: 'email', title: 'ایمیل حساب', type: 'text', options: [], width: '6' }],
    notes: [],
    addons: [],
    plans: [],
};

const labels: Record<string, string> = {
    inMenu: 'نمایش در منو', onHome: 'نمایش در صفحه اول',
    name: 'نام', slug: 'نامک', currency: 'واحد قیمت', commission: 'پورسانت', profit: 'سود اختصاصی', short: 'توضیح کوتاه', content: 'متن صفحه', image: 'تصویر',
    amount: 'مبلغ دلخواه', 'amount.min': 'کمترین مبلغ', 'amount.max': 'بیشترین مبلغ', 'amount.currency': 'ارز',
    metaTitle: 'عنوان سئو', metaDesc: 'توضیح سئو', fields: 'فیلدهای سفارش', notes: 'نکات', plans: 'پلن‌ها', addons: 'افزودنی‌ها', 'addons.question': 'سؤال', 'addons.options': 'گزینه‌ها',
    enName: 'نام انگلیسی', tagline: 'شعار فارسی', taglineEn: 'شعار انگلیسی', category: 'دسته', color: 'رنگ', activation: 'نحوه تحویل', delivery: 'زمان تحویل', deliveryEn: 'زمان تحویل انگلیسی', sort: 'ترتیب',
    'plans.name': 'نام', 'plans.enName': 'نام انگلیسی', 'plans.months': 'مدت', 'plans.price': 'قیمت', 'plans.discount': 'قیمت با تخفیف', 'plans.profit': 'سود پلن', 'plans.count': 'تعداد',
    'fields.name': 'نام فنی', 'fields.title': 'عنوان', 'fields.options': 'گزینه‌ها', 'notes.label': 'عنوان', 'notes.value': 'مقدار',
};

// The category select: admin › دسته‌بندی‌ها ('' and 'other' are both «سایر»).
const categoryOptions = (form: Account): [string, string][] => {
    const list = form.categories ?? [];
    const other = list.find((c) => c.slug === 'other')?.name ?? 'سایر';
    return [['', other], ...list.filter((c) => c.slug !== 'other').map((c): [string, string] => [c.slug, c.name])];
};
const ACTIVATIONS: [string, string][] = [
    ['', 'خودکار (از فیلدها)'],
    ['own', 'روی حساب خریدار، بدون رمز'],
    ['login', 'روی حساب خریدار، با ایمیل و رمز'],
    ['ready', 'اکانت آماده تحویل می‌دهیم'],
];

// The months the storefront reads from a plan's name when «ماه» is empty (same rule as AccountOrders::months).
const MONTH_WORDS: Record<string, number> = { دوازده: 12, یازده: 11, هیجده: 18, هجده: 18, یک: 1, دو: 2, سه: 3, چهار: 4, پنج: 5, شش: 6, شیش: 6, هفت: 7, هشت: 8, نه: 9, ده: 10 };
function guessMonths(name: string): string {
    const n = name.replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
    const w = Object.keys(MONTH_WORDS).join('|');
    let m = n.match(/(\d{1,2})\s*-?\s*(ماه|month)/i);
    if (m) return m[1];
    m = n.match(new RegExp(`(?:^|[^\\p{L}])(${w})\\s*ماه`, 'u'));
    if (m) return String(MONTH_WORDS[m[1]]);
    m = n.match(/(\d{1,2})\s*-?\s*(سال|year)/i);
    if (m) return String(+m[1] * 12);
    m = n.match(new RegExp(`(?:^|[^\\p{L}])(${w})\\s*سال`, 'u'));
    if (m) return String(MONTH_WORDS[m[1]] * 12);
    return '';
}

export default function AccountEditor() {
    const { id } = useParams();
    const isNew = id === 'new';
    const navigate = useNavigate();
    const existing = useQuery<{ account: Account & { id: number } }>(isNew ? '/admin/api/accounts/defaults' : `/admin/api/accounts/${id}`); // new: rates only
    const save = useSave();
    const [form, setForm] = useState<Account>(blank);

    useEffect(() => {
        if (existing.data) setForm({ ...blank, ...existing.data.account });
    }, [existing.data]);

    if (existing.error) return <ErrorState error={existing.error} onRetry={existing.reload} boxed />;
    if (!isNew && !existing.data) return <EditorSkeleton />;

    const set = (patch: Partial<Account>) => {
        save.clearSaved();
        setForm((f) => ({ ...f, ...patch }));
    };
    const err = (k: string) => save.errors[k];
    const unit = form.currency === 'dollar' ? 'دلار' : 'تومان';

    async function submit() {
        const res = await save.run<{ success: string; id: number }>(isNew ? '/admin/api/accounts' : `/admin/api/accounts/${id}`, {
            ...form,
            commission: form.commission === '' ? null : form.commission,
            profit: form.profit.trim() === '' ? null : form.profit,
            plans: form.withPlans ? form.plans : [],
            amount: form.withPlans ? [] : form.amount,
        });
        if (res && isNew) navigate(`/accounts/${res.id}`, { replace: true });
        else if (res) existing.reload();
    }

    return (
        <EditorLayout
            backTo="/accounts"
            backLabel="اکانت‌های خارجی"
            title={isNew ? 'اکانت جدید' : form.name || 'ویرایش اکانت'}
            onSubmit={submit}
            saving={save.saving}
            saveLabel={isNew ? 'ساخت اکانت' : 'ذخیره تغییرات'}
            saved={save.saved}
            problems={problemsFrom(save.errors, labels, save.failure)}
            side={
                <div className="space-y-2">
                    <Switch label="فعال در سایت" hint="غیرفعال‌ها در سایت نمایش داده نمی‌شوند." checked={form.live} onChange={(live) => set({ live })} />
                    <Switch label="فروش با پلن" hint="خاموش: مبلغ دلخواه؛ خریدار ارز را انتخاب می‌کند و مبلغ را خودش می‌نویسد." checked={form.withPlans} onChange={(withPlans) => set({ withPlans })} />
                    <Switch label="محبوب" hint="در سایت جدید بالای صفحه اشتراک‌ها نشان داده می‌شود." checked={form.popular} onChange={(popular) => set({ popular })} />
                    <Switch label="نمایش در منو" hint="در منوی بالای سایت؛ حداکثر ۶ اکانت." checked={form.inMenu} onChange={(inMenu) => set({ inMenu })} />
                    {save.errors.inMenu && <p className="text-[13px] font-medium text-error">{save.errors.inMenu}</p>}
                    <Switch label="نمایش در صفحه اول" hint="در ویترین اشتراک‌های صفحه اول." checked={form.onHome} onChange={(onHome) => set({ onHome })} />
                    {form.slug && (
                        <p dir="ltr" className="latin truncate pt-1 text-end text-[12px] text-muted">
                            /accounts/{form.slug}
                        </p>
                    )}
                </div>
            }
        >
            <Panel title="مشخصات">
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="نام" error={err('name')}>
                        {(p) => (
                            <input
                                {...p}
                                className="field"
                                value={form.name}
                                onChange={(e) => set({ name: e.target.value })}
                                placeholder="خرید اشتراک تریدینگ ویو"
                            />
                        )}
                    </Field>
                    <Field label="نامک (آدرس)" error={err('slug')} hint="حروف کوچک انگلیسی، عدد و خط تیره.">
                        {(p) => (
                            <input
                                {...p}
                                dir="ltr"
                                className="field latin"
                                value={form.slug}
                                onChange={(e) => {
                                    set({ slug: e.target.value.toLowerCase() });
                                }}
                                placeholder="trading-view"
                            />
                        )}
                    </Field>
                    <Field label="واحد قیمت پلن‌ها" error={err('currency')}>
                        {(p) => (
                            <select {...p} className="field" value={form.currency} onChange={(e) => set({ currency: e.target.value as Account['currency'] })}>
                                <option value="dollar">دلار (با نرخ روز به تومان)</option>
                                <option value="toman">تومان</option>
                            </select>
                        )}
                    </Field>
                    <Field label="پورسانت معرف (٪)" optional error={err('commission')}>
                        {(p) => <input {...p} inputMode="numeric" dir="ltr" className="field num text-end" value={form.commission} onChange={(e) => set({ commission: e.target.value })} />}
                    </Field>
                    <Field label="سود اختصاصی (٪)" optional error={err('profit')} hint={profitHint(form)}>
                        {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" placeholder={form.pricing ? String(form.pricing.dollarProfit) : ''} value={form.profit} onChange={(e) => set({ profit: e.target.value })} />}
                    </Field>
                    <div className="sm:col-span-2">
                        <ImageField label="تصویر" value={form.image} onChange={(image) => set({ image })} error={err('image')} uploadUrl="/admin/api/uploads/account-image" square noSvg />
                    </div>
                </div>
            </Panel>

            {!form.withPlans && <AmountPanel tabLabel="مبلغ دلخواه" form={form} set={set} err={err} />}

            {form.withPlans && (
                <Panel title="پلن‌ها">
                    {err('plans') && <p className="mb-3 font-bold text-error">{err('plans')}</p>}
                    <RowsEditor
                        rows={form.plans}
                        onChange={(plans) => set({ plans })}
                        make={() => ({ name: '', enName: '', months: '', price: '', discount: '', profit: '', count: '', live: true, popular: false })}
                        addLabel="افزودن پلن"
                        empty="هنوز پلنی ندارد."
                        removeLabel={(r, i) => `حذف پلن ${r.name || i + 1}`}
                        render={(row, update, i) => (
                            // Design 3: the plan's fields beside a small receipt of how its site price is worked out.
                            // Optional fields carry no "(اختیاری)": an empty one shows its default greyed in the box.
                            <div className="grid gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)] xl:items-start">
                                <div className="grid gap-3">
                                    <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_72px] sm:items-end">
                                        <Field label="نام پلن" error={err(`plans.${i}.name`)}>
                                            {(p) => <input {...p} className="field" value={row.name} onChange={(e) => update({ name: e.target.value })} placeholder="یک ماهه" />}
                                        </Field>
                                        <Field label="نام انگلیسی" error={err(`plans.${i}.enName`)}>
                                            {(p) => <input {...p} dir="ltr" className="field latin" value={row.enName ?? ''} onChange={(e) => update({ enName: e.target.value })} placeholder="Pro · 1 month" />}
                                        </Field>
                                        <Field label="ماه" error={err(`plans.${i}.months`)}>
                                            {(p) => <input {...p} inputMode="numeric" dir="ltr" className="field num text-end" value={row.months ?? ''} onChange={(e) => update({ months: e.target.value })} placeholder={guessMonths(row.name)} />}
                                        </Field>
                                    </div>
                                    <div className={`grid grid-cols-2 gap-3 sm:items-end ${form.currency === 'dollar' ? 'sm:grid-cols-4' : 'sm:grid-cols-3'}`}>
                                        <Field label={form.currency === 'dollar' ? 'قیمت $' : 'قیمت (تومان)'} error={err(`plans.${i}.price`)}>
                                            {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" value={row.price} onChange={(e) => update({ price: e.target.value })} />}
                                        </Field>
                                        <Field label={form.currency === 'dollar' ? 'با تخفیف $' : 'با تخفیف'} error={err(`plans.${i}.discount`)}>
                                            {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" value={row.discount} onChange={(e) => update({ discount: e.target.value })} placeholder="—" />}
                                        </Field>
                                        {form.currency === 'dollar' && (
                                            <Field label="سود ٪" error={err(`plans.${i}.profit`)}>
                                                {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" placeholder={String(inheritedProfit(form))} value={row.profit ?? ''} onChange={(e) => update({ profit: e.target.value })} />}
                                            </Field>
                                        )}
                                        <Field label="تعداد" error={err(`plans.${i}.count`)}>
                                            {(p) => <input {...p} inputMode="numeric" dir="ltr" className="field num text-end" value={row.count} onChange={(e) => update({ count: e.target.value })} />}
                                        </Field>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                                        <Switch label="فعال" checked={row.live} onChange={(live) => update({ live })} />
                                        {/* One plan per product: marking this one clears the others. */}
                                        <Switch label="محبوب‌ترین" checked={!!row.popular} onChange={(popular) => set({ plans: form.plans.map((x, j) => ({ ...x, popular: j === i ? popular : popular ? false : x.popular })) })} />
                                    </div>
                                </div>
                                <PlanReceipt form={form} row={row} />
                            </div>
                        )}
                    />
                </Panel>
            )}

            <Panel title="نمایش در سایت">
                <p className="mb-4 text-muted">آنچه صفحه اشتراک‌ها در سایت جدید نشان می‌دهد. هر چه خالی بماند، از نام، فیلدها و نکات حدس زده می‌شود.</p>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="نام انگلیسی" optional error={err('enName')} hint="نام در سایت انگلیسی.">
                        {(p) => <input {...p} dir="ltr" className="field latin" value={form.enName} onChange={(e) => set({ enName: e.target.value })} placeholder="TradingView" />}
                    </Field>
                    <Field label="دسته" optional error={err('category')}>
                        {(p) => (
                            <select {...p} className="field" value={form.category === 'other' ? '' : form.category} onChange={(e) => set({ category: e.target.value })}>
                                {categoryOptions(form).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                            </select>
                        )}
                    </Field>
                    <Field label="شعار فارسی" optional error={err('tagline')} hint="یک خط زیر نام.">
                        {(p) => <input {...p} className="field" value={form.tagline} onChange={(e) => set({ tagline: e.target.value })} placeholder="نمودار و ابزار حرفه‌ای تحلیل بازار" />}
                    </Field>
                    <Field label="شعار انگلیسی" optional error={err('taglineEn')}>
                        {(p) => <input {...p} dir="ltr" className="field latin" value={form.taglineEn} onChange={(e) => set({ taglineEn: e.target.value })} placeholder="Pro charts and market tools" />}
                    </Field>
                    <Field label="نحوه تحویل" optional error={err('activation')}>
                        {(p) => (
                            <select {...p} className="field" value={form.activation} onChange={(e) => set({ activation: e.target.value as Account['activation'] })}>
                                {ACTIVATIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                            </select>
                        )}
                    </Field>
                    <Field label="رنگ برند" optional error={err('color')} hint="کاشی و پس‌زمینه کارت با این رنگ.">
                        {(p) => (
                            <div className="flex gap-2">
                                <input type="color" aria-label="انتخاب رنگ" value={form.color || '#475569'} onChange={(e) => set({ color: e.target.value })} className="h-[38px] w-12 shrink-0 cursor-pointer rounded-[10px] border border-field bg-surface p-1" />
                                <input {...p} dir="ltr" className="field latin" value={form.color} onChange={(e) => set({ color: e.target.value })} placeholder="#10a37f" />
                            </div>
                        )}
                    </Field>
                    <Field label="زمان تحویل" optional error={err('delivery')} hint="خالی: از نکته «زمان تحویل / فعال‌سازی».">
                        {(p) => <input {...p} className="field" value={form.delivery} onChange={(e) => set({ delivery: e.target.value })} placeholder="کمتر از ۴ ساعت کاری" />}
                    </Field>
                    <Field label="زمان تحویل انگلیسی" optional error={err('deliveryEn')}>
                        {(p) => <input {...p} dir="ltr" className="field latin" value={form.deliveryEn} onChange={(e) => set({ deliveryEn: e.target.value })} placeholder="Within 4 working hours" />}
                    </Field>
                    <Field label="ترتیب" optional error={err('sort')} hint="کوچک‌تر، جلوتر.">
                        {(p) => <input {...p} inputMode="numeric" dir="ltr" className="field num text-end" value={form.sort} onChange={(e) => set({ sort: e.target.value })} />}
                    </Field>
                </div>
            </Panel>

            <Panel title="فیلدهای سفارش">
                <p className="mb-3 text-muted">آنچه خریدار هنگام سفارش وارد می‌کند (مثلاً ایمیل حسابی که اشتراک روی آن فعال می‌شود).</p>
                <RowsEditor
                    rows={form.fields}
                    onChange={(fields) => set({ fields })}
                    make={() => ({ name: '', title: '', type: 'text' as const, options: [], width: '6' })}
                    addLabel="افزودن فیلد"
                    empty="بدون فیلد، خریدار چیزی وارد نمی‌کند."
                    removeLabel={(r, i) => `حذف فیلد ${r.title || i + 1}`}
                    render={(row, update, i) => (
                        <div className="grid gap-3 sm:grid-cols-3">
                            <Field label="عنوان برای خریدار" error={err(`fields.${i}.title`)}>
                                {(p) => <input {...p} className="field" value={row.title} onChange={(e) => update({ title: e.target.value })} placeholder="ایمیل حساب" />}
                            </Field>
                            <Field label="نام فنی" error={err(`fields.${i}.name`)}>
                                {(p) => <input {...p} dir="ltr" className="field latin" value={row.name} onChange={(e) => update({ name: e.target.value })} placeholder="email" />}
                            </Field>
                            <Field label="نوع">
                                {(p) => (
                                    <select {...p} className="field" value={row.type} onChange={(e) => update({ type: e.target.value as OrderField['type'] })}>
                                        <option value="text">متن</option>
                                        <option value="select">انتخاب از فهرست</option>
                                    </select>
                                )}
                            </Field>
                            {row.type === 'select' && (
                                <Field label="گزینه‌ها" className="sm:col-span-3" hint="با کاما جدا کنید." error={err(`fields.${i}.options`)}>
                                    {(p) => (
                                        <input
                                            {...p}
                                            className="field"
                                            value={row.options.join('، ')}
                                            onChange={(e) => update({ options: e.target.value.split(/[,،]/).map((o) => o.trim()).filter(Boolean) })}
                                        />
                                    )}
                                </Field>
                            )}
                        </div>
                    )}
                />
            </Panel>

            <Panel title="افزودنی‌ها">
                <p className="mb-3 text-muted">سؤال‌هایی که خریدار هنگام خرید جواب می‌دهد (مثلاً «ورود دو مرحله‌ای فعال شود؟»). گزینه اول پیش‌فرض است؛ مبلغ هر گزینه به قیمت پلن اضافه می‌شود. مبلغ دلاری با نرخ همان پلن (و سودش) به تومان تبدیل می‌شود.</p>
                <RowsEditor
                    rows={form.addons}
                    onChange={(addons) => set({ addons })}
                    make={() => ({ id: newId(), question: '', questionEn: '', options: [newOption('خیر'), newOption('بله', '')] })}
                    addLabel="افزودن سؤال"
                    empty="این اکانت افزودنی ندارد."
                    removeLabel={(r, i) => `حذف سؤال ${r.question || i + 1}`}
                    render={(row, update, i) => (
                        <div className="space-y-3">
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Field label="سؤال" error={err(`addons.${i}.question`)}>
                                    {(p) => <input {...p} className="field" value={row.question} onChange={(e) => update({ question: e.target.value })} placeholder="ورود دو مرحله‌ای فعال شود؟" />}
                                </Field>
                                <Field label="سؤال انگلیسی" optional error={err(`addons.${i}.questionEn`)}>
                                    {(p) => <input {...p} dir="ltr" className="field latin" value={row.questionEn} onChange={(e) => update({ questionEn: e.target.value })} placeholder="Turn on 2-step verification?" />}
                                </Field>
                            </div>
                            {err(`addons.${i}.options`) && <p className="font-bold text-error">{err(`addons.${i}.options`)}</p>}
                            <RowsEditor
                                rows={row.options}
                                onChange={(options) => update({ options })}
                                make={() => newOption()}
                                addLabel="افزودن گزینه"
                                empty="دست‌کم دو گزینه لازم است."
                                removeLabel={(o, j) => `حذف گزینه ${o.label || j + 1}`}
                                render={(o, upd, j) => (
                                    <div className="grid gap-3 sm:grid-cols-[1fr_1fr_120px_110px] sm:items-end">
                                        <Field label={j === 0 ? 'گزینه (پیش‌فرض)' : 'گزینه'} error={err(`addons.${i}.options.${j}.label`)}>
                                            {(p) => <input {...p} className="field" value={o.label} onChange={(e) => upd({ label: e.target.value })} placeholder={j === 0 ? 'خیر' : 'بله'} />}
                                        </Field>
                                        <Field label="گزینه انگلیسی" optional error={err(`addons.${i}.options.${j}.labelEn`)}>
                                            {(p) => <input {...p} dir="ltr" className="field latin" value={o.labelEn} onChange={(e) => upd({ labelEn: e.target.value })} placeholder={j === 0 ? 'No' : 'Yes'} />}
                                        </Field>
                                        <Field label="مبلغ اضافه" optional error={err(`addons.${i}.options.${j}.amount`)} hint={addonHint(form, o)}>
                                            {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" value={o.amount} onChange={(e) => upd({ amount: e.target.value })} placeholder="0" />}
                                        </Field>
                                        <Field label="واحد">
                                            {(p) => (
                                                <select {...p} className="field" value={o.currency} onChange={(e) => upd({ currency: e.target.value as AddonOption['currency'] })}>
                                                    <option value="usd">دلار</option>
                                                    <option value="toman">تومان</option>
                                                </select>
                                            )}
                                        </Field>
                                    </div>
                                )}
                            />
                        </div>
                    )}
                />
            </Panel>

            <Panel title="نکات کنار سفارش">
                <RowsEditor
                    rows={form.notes}
                    onChange={(notes) => set({ notes })}
                    make={() => ({ label: '', value: '' })}
                    addLabel="افزودن نکته"
                    empty="مثل «زمان تحویل: ۲ تا ۶ ساعت»."
                    removeLabel={(r, i) => `حذف نکته ${r.label || i + 1}`}
                    render={(row, update, i) => (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label="عنوان" error={err(`notes.${i}.label`)}>
                                {(p) => <input {...p} className="field" value={row.label} onChange={(e) => update({ label: e.target.value })} />}
                            </Field>
                            <Field label="مقدار" error={err(`notes.${i}.value`)}>
                                {(p) => <input {...p} className="field" value={row.value} onChange={(e) => update({ value: e.target.value })} />}
                            </Field>
                        </div>
                    )}
                />
            </Panel>

            <Panel title="متن صفحه">
                <div className="grid gap-5">
                    <RichText label="توضیح کوتاه (بالای صفحه)" value={form.short} onChange={(short) => set({ short })} error={err('short')} height={200} />
                    <RichText label="متن کامل" value={form.content} onChange={(content) => set({ content })} error={err('content')} height={420} />
                </div>
            </Panel>

            <Panel title="سئو">
                <div className="grid gap-4">
                    <Field label="عنوان سئو" error={err('metaTitle')}>
                        {(p) => <input {...p} className="field" value={form.metaTitle} onChange={(e) => set({ metaTitle: e.target.value })} />}
                    </Field>
                    <Field label="توضیح سئو" error={err('metaDesc')}>
                        {(p) => <textarea {...p} rows={2} className="field" value={form.metaDesc} onChange={(e) => set({ metaDesc: e.target.value })} />}
                    </Field>
                    <Field label="کد HTML اضافه در head" optional hint="مثلاً اسکیما؛ همان «توضیحات سئو» پنل قدیمی.">
                        {(p) => <textarea {...p} rows={4} dir="ltr" className="field font-mono text-[13px]" value={form.headHtml} onChange={(e) => set({ headHtml: e.target.value })} />}
                    </Field>
                </div>
            </Panel>
        </EditorLayout>
    );
}

// What one dollar of this account's plans sells for: market dollar × (1 + its own profit, else the dollar's).
// «مبلغ دلخواه»: tick the currencies the buyer may pick and give each a min and max. The rate line shows what one
// unit costs on the site (market + the account's profit, else that currency's own; Pricing::productCurrencyRate).
// tabLabel: EditorLayout makes a tab only from sections with a title or tabLabel.
function AmountPanel({ form, set, err }: { tabLabel: string; form: Account; set: (p: Partial<Account>) => void; err: (k: string) => string | undefined }) {
    const currencies = form.amountCurrencies ?? [];
    const own = parseDecimal(form.profit);
    const update = (id: number, patch: Partial<AmountRow> | null) => {
        const has = form.amount.some((r) => r.currency === id);
        const next = patch === null ? form.amount.filter((r) => r.currency !== id)
            : has ? form.amount.map((r) => (r.currency === id ? { ...r, ...patch } : r))
            : [...form.amount, { currency: id, min: '', max: '', ...patch }];
        set({ amount: currencies.map((c) => next.find((r) => r.currency === c.id)).filter((r): r is AmountRow => !!r) });
    };
    return (
        <Panel title="مبلغ دلخواه">
            <p className="mb-3 text-[13px] text-muted">خریدار یکی از ارزهای تیک‌خورده را انتخاب می‌کند و مبلغی بین کمترین و بیشترین می‌نویسد؛ قیمت تومانی با نرخ روز حساب می‌شود.</p>
            {err('amount') && <p className="mb-3 font-bold text-error">{err('amount')}</p>}
            {currencies.length === 0 && <p className="text-muted">ذخیره کنید تا ارزها نمایش داده شوند.</p>}
            <div className="divide-y divide-stroke">
                {currencies.map((c) => {
                    const i = form.amount.findIndex((r) => r.currency === c.id);
                    const row = i >= 0 ? form.amount[i] : null;
                    const profit = form.profit.trim() === '' || own === null ? c.profit : own;
                    const rate = Math.round(c.market * (1 + profit / 100));
                    return (
                        <div key={c.id} className="grid gap-3 py-3 sm:grid-cols-[minmax(0,1fr)_120px_120px] sm:items-end">
                            <label className="flex cursor-pointer items-center gap-2 self-center">
                                <input type="checkbox" checked={!!row} onChange={(e) => update(c.id, e.target.checked ? {} : null)} className="h-4 w-4" />
                                <span className="font-bold">{c.name} <span className="latin text-muted">{c.sign}</span></span>
                                <span className="num text-[12px] text-muted">هر ۱ {c.name}: {rate > 0 ? `${count(rate)} تومان` : 'نرخ ندارد'}</span>
                            </label>
                            {row && (
                                <>
                                    <Field label="کمترین مبلغ" error={err(`amount.${i}.min`)}>
                                        {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" value={row.min} onChange={(e) => update(c.id, { min: e.target.value })} placeholder="5" />}
                                    </Field>
                                    <Field label="بیشترین مبلغ" error={err(`amount.${i}.max`)}>
                                        {(p) => <input {...p} inputMode="decimal" dir="ltr" className="field num text-end" value={row.max} onChange={(e) => update(c.id, { max: e.target.value })} placeholder="500" />}
                                    </Field>
                                </>
                            )}
                        </div>
                    );
                })}
            </div>
        </Panel>
    );
}

function profitHint(form: Account): string {
    if (form.currency === 'toman') return 'قیمت پلن‌ها به تومان است؛ سود روی آن‌ها اعمال نمی‌شود.';
    if (!form.pricing) return 'خالی بماند تا سود دلار (ارزها و سود) اعمال شود.';
    const own = parseDecimal(form.profit);
    const profit = form.profit.trim() === '' || own === null ? form.pricing.dollarProfit : own;
    const rate = Math.round(form.pricing.marketDollar * (1 + profit / 100));
    const source = form.profit.trim() === '' ? `سود دلار، ${profit}٪` : `${profit}٪`;
    return `خالی = سود دلار. هر دلار این اکانت: ${count(rate)} تومان (${source}).`;
}

// The profit a plan without its own uses: the account's, else the dollar's.
function inheritedProfit(form: Account): number {
    const own = parseDecimal(form.profit);
    return form.profit.trim() === '' || own === null ? (form.pricing?.dollarProfit ?? 0) : own;
}

// The plan's site price as a receipt: dollar price (discount first) × market dollar × (1 + its profit, empty = the account's).
// Rough: the storefront rounds the same way but reads the dollar at request time. Toman plans just show what is charged.
function PlanReceipt({ form, row }: { form: Account; row: Plan }) {
    const sale = parseDecimal(row.discount) || 0;
    const base = parseDecimal(row.price) || 0;
    const amount = sale > 0 ? sale : base;
    if (form.currency === 'toman') {
        return <PriceReceipt lines={[sale > 0 && base > 0 && { label: 'قیمت اصلی', value: `${count(base)} ت`, strike: true }]} total={amount > 0 ? Math.round(amount) : null} />;
    }
    if (!form.pricing) return <PriceReceipt lines={[]} total={null} empty="نرخ دلار در دسترس نیست" />;
    const own = parseDecimal(row.profit ?? '');
    const inherited = (row.profit ?? '').trim() === '' || own === null;
    const profit = inherited ? inheritedProfit(form) : own;
    return (
        <PriceReceipt
            approx
            lines={[
                sale > 0 && base > 0 && { label: 'قیمت اصلی', value: usd(base), strike: true },
                { label: sale > 0 ? 'قیمت با تخفیف' : 'قیمت دلاری', value: amount > 0 ? usd(amount) : '—' },
                { label: 'دلار بازار', value: `${count(Math.round(form.pricing.marketDollar))} ت` },
                { label: inherited ? 'سود (اکانت)' : 'سود (این پلن)', value: `${profit}٪` },
            ]}
            total={amount > 0 ? Math.round(amount * Math.round(form.pricing.marketDollar * (1 + profit / 100))) : null}
        />
    );
}

// Roughly what a dollar add-on adds in Toman at the account's rate (a plan with its own profit differs a little).
function addonHint(form: Account, o: AddonOption): string | undefined {
    const amount = parseDecimal(o.amount);
    if (!amount || amount <= 0 || o.currency === 'toman' || !form.pricing) return undefined;
    return `≈ ${count(Math.round(amount * form.pricing.marketDollar * (1 + inheritedProfit(form) / 100)))} تومان`;
}
