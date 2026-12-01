import { useEffect, useState } from 'react';
import { ArrowDown, ArrowUp } from 'lucide-react';
import { useQuery } from '../../lib/api';
import { useSave } from '../../lib/useSave';
import { EditorLayout } from '../../components/EditorLayout';
import { Field, RowsEditor } from '../../components/form';
import { ErrorState, Panel } from '../../components/ui';
import { EditorSkeleton, problemsFrom } from '../../components/list';
import { count } from '../../lib/format';

// admin › اکانت‌های خارجی › دسته‌بندی‌ها: the shelves on /accounts, top to bottom (AccountCategoryApiController).
// The whole list is saved at once. A removed category's accounts show under «سایر», which can't be removed.
type Category = { slug?: string; name: string; icon: string; description: string; count?: number; builtin?: boolean };
type Data = { categories: Category[]; icons: { id: string; label: string }[] };

const labels: Record<string, string> = { categories: 'دسته‌ها', name: 'نام', icon: 'آیکون', description: 'توضیح' };

export default function AccountCategories() {
    const data = useQuery<Data>('/admin/api/account-categories');
    const save = useSave();
    const [rows, setRows] = useState<Category[]>([]);
    useEffect(() => { if (data.data) setRows(data.data.categories); }, [data.data]);

    if (data.error) return <ErrorState error={data.error} onRetry={data.reload} boxed />;
    if (!data.data) return <EditorSkeleton />;
    const icons = data.data.icons;
    const change = (next: Category[]) => { save.clearSaved(); setRows(next); };
    const move = (i: number, by: number) => {
        const j = i + by;
        if (j < 0 || j >= rows.length) return;
        const next = rows.slice();
        [next[i], next[j]] = [next[j], next[i]];
        change(next);
    };
    const err = (i: number, k: string) => save.errors[`categories.${i}.${k}`];

    async function submit() {
        const res = await save.run<{ success: string }>('/admin/api/account-categories', {
            categories: rows.map(({ slug, name, icon, description }) => ({ slug: slug ?? null, name, icon, description })),
        });
        if (res) data.reload();
    }

    return (
        <EditorLayout
            backTo="/accounts"
            backLabel="اکانت‌های خارجی"
            title="دسته‌بندی اکانت‌ها"
            onSubmit={submit}
            saving={save.saving}
            saveLabel="ذخیره دسته‌بندی‌ها"
            saved={save.saved}
            problems={problemsFrom(save.errors, labels, save.failure)}
            tabbed={false}
        >
            <Panel title="دسته‌ها">
                <p className="mb-4 text-[13px] text-muted">
                    صفحه اشتراک‌ها برای هر دسته یک ردیف نشان می‌دهد، به همین ترتیب. دسته‌ای که اکانتی در آن نباشد نمایش داده نمی‌شود.
                    اگر دسته‌ای را حذف کنید، اکانت‌هایش زیر «سایر» نمایش داده می‌شوند. دسته هر اکانت را در ویرایش اکانت › نمایش در سایت انتخاب کنید.
                </p>
                {save.errors.categories && <p className="mb-3 font-bold text-error">{save.errors.categories}</p>}
                <RowsEditor<Category>
                    rows={rows}
                    onChange={change}
                    make={(): Category => ({ name: '', icon: 'other', description: '' })}
                    addLabel="افزودن دسته"
                    empty="هنوز دسته‌ای نیست."
                    removeLabel={(r) => `حذف دسته ${r.name || 'بی‌نام'}`}
                    canRemove={(r) => !r.builtin}
                    render={(r, update, i) => (
                        <div className="flex items-start gap-3">
                            <div className="flex shrink-0 flex-col gap-1 pt-6">
                                <button type="button" className="btn btn-ghost px-1.5 py-1" onClick={() => move(i, -1)} disabled={i === 0} aria-label={`بردن ${r.name || 'دسته'} به بالا`}><ArrowUp aria-hidden size={16} /></button>
                                <button type="button" className="btn btn-ghost px-1.5 py-1" onClick={() => move(i, 1)} disabled={i === rows.length - 1} aria-label={`بردن ${r.name || 'دسته'} به پایین`}><ArrowDown aria-hidden size={16} /></button>
                            </div>
                            <div className="grid min-w-0 flex-1 gap-3 sm:grid-cols-[minmax(0,1fr)_11rem]">
                                <Field label="نام" error={err(i, 'name')} hint={r.slug ? `${count(r.count ?? 0)} اکانت${r.builtin ? ' · اکانت‌های بدون دسته هم اینجا هستند' : ''}` : 'دسته جدید'}>
                                    {(p) => <input {...p} className="field" value={r.name} onChange={(e) => update({ name: e.target.value })} placeholder="مثلاً سرور و هاست" />}
                                </Field>
                                <Field label="آیکون" error={err(i, 'icon')}>
                                    {(p) => (
                                        <select {...p} className="field" value={r.icon} onChange={(e) => update({ icon: e.target.value })}>
                                            {icons.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
                                        </select>
                                    )}
                                </Field>
                                <div className="sm:col-span-2">
                                    <Field label="توضیح کوتاه" optional error={err(i, 'description')} hint="یک خط زیر عنوان دسته در سایت.">
                                        {(p) => <input {...p} className="field" value={r.description} onChange={(e) => update({ description: e.target.value })} placeholder="یک خط درباره اکانت‌های این دسته" />}
                                    </Field>
                                </div>
                            </div>
                        </div>
                    )}
                />
            </Panel>
        </EditorLayout>
    );
}
