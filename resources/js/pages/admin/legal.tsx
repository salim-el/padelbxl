import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { brusselsToday } from '@/lib/utils';
import { Head, useForm } from '@inertiajs/react';

type Version = { type: 'terms' | 'privacy'; version: string; published_at: string; consents: number };
const TYPES = { terms: 'Conditions générales', privacy: 'Politique de confidentialité' };
const LOCALES = { fr: 'Français', nl: 'Nederlands', en: 'English' } as const;
const field = 'bg-card mt-1 block w-full rounded-md border px-2 py-1.5';

// F35 : l'administrateur publie une nouvelle version des documents légaux. Une version publiée ne change plus.
export default function Legal({ versions }: { versions: Version[] }) {
    const t = useT();
    const today = brusselsToday();
    const form = useForm({ type: 'terms', version: '', published_at: today, content: { fr: '', nl: '', en: '' } });
    const errors = form.errors as Record<string, string>;
    const firstError = Object.values(errors)[0];

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Tableau de bord'), href: '/admin' },
                { title: t('Documents légaux'), href: '/admin/legal' },
            ]}
        >
            <Head title={t('Documents légaux')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Administration')} title={t('Documents légaux')} />
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b">
                            <th className="py-2">{t('Document')}</th>
                            <th>{t('Version')}</th>
                            <th>{t('En vigueur depuis le')}</th>
                            <th>{t('Joueurs qui l’ont acceptée')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {versions.map((v) => (
                            <tr key={`${v.type}-${v.version}`} className="border-b">
                                <td className="py-2">{t(TYPES[v.type])}</td>
                                <td>{v.version}</td>
                                <td>{new Date(v.published_at).toLocaleDateString('fr-BE')}</td>
                                <td>{v.consents}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>

                <section>
                    <h2 className="text-[22px] font-bold">{t('Publier une nouvelle version')}</h2>
                    <p className="mb-2 max-w-3xl text-sm text-[#5F6B78]">
                        {t(
                            'Le texte s’écrit dans les trois langues. À la date choisie, chaque joueur devra l’accepter avant sa prochaine réservation.',
                        )}
                    </p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!confirm(t('Publier cette version ? Elle ne pourra plus être modifiée.'))) return;
                            form.post('/admin/legal', { preserveScroll: true, onSuccess: () => form.reset() });
                        }}
                        className="grid gap-2 text-sm md:grid-cols-3"
                    >
                        <label>
                            {t('Document')}
                            <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={field}>
                                <option value="terms">{t(TYPES.terms)}</option>
                                <option value="privacy">{t(TYPES.privacy)}</option>
                            </select>
                        </label>
                        <label>
                            {t('Version')}
                            <input
                                required
                                pattern="\d{4}\.\d{1,3}"
                                placeholder="2027.1"
                                value={form.data.version}
                                onChange={(e) => form.setData('version', e.target.value)}
                                className={field}
                            />
                        </label>
                        <label>
                            {t('En vigueur le')}
                            <input
                                type="date"
                                required
                                min={today}
                                value={form.data.published_at}
                                onChange={(e) => form.setData('published_at', e.target.value)}
                                className={field}
                            />
                        </label>
                        {(Object.keys(LOCALES) as (keyof typeof LOCALES)[]).map((l) => (
                            <label key={l} className="md:col-span-3">
                                {t('Texte en :lang', { lang: LOCALES[l] })}
                                <textarea
                                    required
                                    rows={8}
                                    value={form.data.content[l]}
                                    onChange={(e) => form.setData('content', { ...form.data.content, [l]: e.target.value })}
                                    className={field}
                                />
                            </label>
                        ))}
                        {firstError && (
                            <p role="alert" className="text-[#9E2833] md:col-span-3">
                                {firstError}
                            </p>
                        )}
                        <div>
                            <Button type="submit" disabled={form.processing}>
                                {t('Publier')}
                            </Button>
                        </div>
                    </form>
                </section>
            </div>
        </AppLayout>
    );
}
