import { useEffect, useState } from 'react';
import { useQuery } from '../../lib/api';
import { useSave } from '../../lib/useSave';
import { EditorLayout } from '../../components/EditorLayout';
import { Switch } from '../../components/form';
import { ErrorState, Panel } from '../../components/ui';

// Admin › دستیار هوشمند (Admin\ChatbotApiController, App\Services\Chatbot\ChatSwitch): turns the storefront's
// shopping assistant on or off. Off, the widget leaves the site within a moment and the chat API politely declines.

type State = { enabled: boolean; configured: boolean; model: string; dailyBudget: number };

const API = '/admin/api/chatbot';

export default function ChatbotPage() {
    const state = useQuery<State>(API);
    const save = useSave();
    const [enabled, setEnabled] = useState<boolean | null>(null);

    useEffect(() => {
        if (state.data) setEnabled(state.data.enabled);
    }, [state.data]);

    if (state.error) return <ErrorState error={state.error} onRetry={state.reload} boxed />;
    if (!state.data || enabled === null) {
        return (
            <div className="mx-auto max-w-[1280px]" aria-label="در حال بارگذاری">
                <div className="skeleton mb-6 h-7 w-64" />
                <div className="skeleton h-48 rounded-xl" />
            </div>
        );
    }

    const { configured, model, dailyBudget } = state.data;
    async function submit() {
        const res = await save.run(API, { enabled });
        if (res) state.reload();
    }
    const problems = [
        ...Object.values(save.errors).map((message) => ({ label: 'وضعیت دستیار', message })),
        ...(save.failure ? [{ label: 'ذخیره', message: save.failure }] : []),
    ];
    const live = state.data.enabled && configured;

    return (
        <EditorLayout
            backTo="/"
            backLabel="داشبورد"
            title="دستیار هوشمند"
            subtitle="دستیار خرید سایت که به مشتریان در پیدا کردن محصول مناسب کمک می‌کند."
            onSubmit={submit}
            saving={save.saving}
            saveLabel="ذخیره"
            saved={save.saved}
            problems={problems}
            tabbed={false}
            side={
                <dl className="m-0 space-y-1.5">
                    {[
                        ['وضعیت روی سایت', live ? 'فعال' : 'غیرفعال'],
                        ['کلید و تنظیمات سرور', configured ? 'آماده' : 'تنظیم نشده'],
                        ['مدل', model],
                        ['سقف هزینه روزانه', `${dailyBudget} دلار`],
                    ].map(([label, value]) => (
                        <div key={label} className="flex items-baseline justify-between gap-3">
                            <dt className="text-muted">{label}</dt>
                            <dd className="m-0" dir={label === 'مدل' ? 'ltr' : undefined}>{value}</dd>
                        </div>
                    ))}
                </dl>
            }
        >
            {!configured && (
                <p className="rounded-xl bg-warn-soft px-4 py-3 text-[13px]">
                    کلید هوش مصنوعی روی سرور تنظیم نشده است، پس دستیار حتی با روشن بودن این گزینه هم روی سایت دیده نمی‌شود. برای راه‌اندازی،{' '}
                    <span dir="ltr" className="latin">ANTHROPIC_API_KEY</span> را در .env بک‌اند بگذارید.
                </p>
            )}

            <Panel title="نمایش روی سایت">
                <Switch
                    label="دستیار هوشمند روشن باشد"
                    hint={
                        enabled
                            ? 'مشتریان می‌توانند از دستیار درباره محصولات بپرسند و پیشنهاد بگیرند.'
                            : 'دستیار از سایت برداشته می‌شود و گفتگوهای باز هم با پیامی محترمانه به پشتیبانی راهنمایی می‌شوند. هر وقت خواستید دوباره روشنش کنید.'
                    }
                    checked={enabled}
                    onChange={(v) => {
                        save.clearSaved();
                        setEnabled(v);
                    }}
                />
            </Panel>
        </EditorLayout>
    );
}
