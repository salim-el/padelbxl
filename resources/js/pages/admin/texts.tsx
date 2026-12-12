import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, Link, router, useForm } from '@inertiajs/react';

type Page = { id: number; slug: string; locale: string; title: string; body: string; updated_at: string };
type Override = { id: number; locale: string; key: string; value: string };
const LOCALES = { fr: 'Français', nl: 'Nederlands', en: 'English' };
const field = 'bg-card mt-1 block w-full rounded-md border px-2 py-1.5';

function LocaleSelect({ value, onChange }: { value: string; onChange: (v: string) => void }) {
    const t = useT();

    return (
        <label>
            {t('Langue')}
            <select value={value} onChange={(e) => onChange(e.target.value)} className={field}>
                {Object.entries(LOCALES).map(([code, name]) => (
                    <option key={code} value={code}>
                        {name}
                    </option>
                ))}
            </select>
        </label>
    );
}

// F35 : l'administrateur écrit les pages publiques et corrige les traductions, sans toucher au code.
export default function Texts({ pages, overrides }: { pages: Page[]; overrides: Override[] }) {
    const t = useT();
    const page = useForm({ slug: '', locale: 'fr', title: '', body: '' });
    const tr = useForm({ locale: 'nl', key: '', value: '' });
    const remove = (url: string, question: string) => confirm(question) && router.delete(url, { preserveScroll: true });

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Tableau de bord'), href: '/admin' },
                { title: t('Textes'), href: '/admin/texts' },
            ]}
        >
            <Head title={t('Textes')} />
            <div className="flex flex-col gap-8 p-4">
                <PageHeader eyebrow={t('Administration')} title={t('Textes et traductions')} />

                <section>
                    <h2 className="text-[22px] font-bold">{t('Pages publiques')}</h2>
                    <p className="mb-2 text-sm text-[#5F6B78]">
                        {t('Une page s’ouvre à l’adresse /pages/ suivie de son identifiant. Une ligne vide sépare deux paragraphes.')}
                    </p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            page.put('/admin/texts/pages', { preserveScroll: true, onSuccess: () => page.reset() });
                        }}
                        className="grid gap-2 text-sm md:grid-cols-3"
                    >
                        <label>
                            {t('Identifiant')}
                            <input
                                required
                                maxLength={60}
                                pattern="[a-z0-9]+(-[a-z0-9]+)*"
                                placeholder="a-propos"
                                value={page.data.slug}
                                onChange={(e) => page.setData('slug', e.target.value.toLowerCase())}
                                className={field}
                            />
                        </label>
                        <LocaleSelect value={page.data.locale} onChange={(v) => page.setData('locale', v)} />
                        <label>
                            {t('Titre')}
                            <input
                                required
                                maxLength={120}
                                value={page.data.title}
                                onChange={(e) => page.setData('title', e.target.value)}
                                className={field}
                            />
                        </label>
                        <label className="md:col-span-3">
                            {t('Texte')}
                            <textarea
                                required
                                rows={8}
                                value={page.data.body}
                                onChange={(e) => page.setData('body', e.target.value)}
                                className={field}
                            />
                        </label>
                        {(page.errors.slug || page.errors.title || page.errors.body) && (
                            <p role="alert" className="text-[#9E2833] md:col-span-3">
                                {page.errors.slug ?? page.errors.title ?? page.errors.body}
                            </p>
                        )}
                        <div>
                            <Button type="submit" disabled={page.processing}>
                                {t('Enregistrer la page')}
                            </Button>
                        </div>
                    </form>
                    <table className="mt-4 w-full text-left text-sm">
                        <thead>
                            <tr className="border-b">
                                <th className="py-2">{t('Page')}</th>
                                <th>{t('Langue')}</th>
                                <th>{t('Titre')}</th>
                                <th>
                                    <span className="sr-only">{t('Actions')}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {pages.length === 0 && (
                                <tr>
                                    <td colSpan={4} className="py-2 text-[#5F6B78]">
                                        {t('Aucune page pour l’instant.')}
                                    </td>
                                </tr>
                            )}
                            {pages.map((p) => (
                                <tr key={p.id} className="border-b">
                                    <td className="py-2">
                                        <Link href={`/pages/${p.slug}`} className="underline">
                                            /pages/{p.slug}
                                        </Link>
                                    </td>
                                    <td>{LOCALES[p.locale as keyof typeof LOCALES]}</td>
                                    <td>{p.title}</td>
                                    <td className="flex gap-2 py-1">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => page.setData({ slug: p.slug, locale: p.locale, title: p.title, body: p.body })}
                                        >
                                            {t('Modifier')}
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => remove(`/admin/texts/pages/${p.id}`, t('Supprimer cette page ?'))}
                                        >
                                            {t('Supprimer')}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>

                <section>
                    <h2 className="text-[22px] font-bold">{t('Traductions corrigées')}</h2>
                    <p className="mb-2 text-sm text-[#5F6B78]">
                        {t(
                            'Recopiez le texte français tel qu’il apparaît, puis sa traduction. Elle remplace celle du logiciel. La supprimer rétablit l’originale.',
                        )}
                    </p>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            tr.put('/admin/texts/translations', { preserveScroll: true, onSuccess: () => tr.reset('key', 'value') });
                        }}
                        className="grid gap-2 text-sm md:grid-cols-3"
                    >
                        <LocaleSelect value={tr.data.locale} onChange={(v) => tr.setData('locale', v)} />
                        <label>
                            {t('Texte français')}
                            <input
                                required
                                maxLength={150}
                                value={tr.data.key}
                                onChange={(e) => tr.setData('key', e.target.value)}
                                className={field}
                            />
                        </label>
                        <label>
                            {t('Traduction')}
                            <input
                                required
                                maxLength={1000}
                                value={tr.data.value}
                                onChange={(e) => tr.setData('value', e.target.value)}
                                className={field}
                            />
                        </label>
                        {(tr.errors.key || tr.errors.value) && (
                            <p role="alert" className="text-[#9E2833] md:col-span-3">
                                {tr.errors.key ?? tr.errors.value}
                            </p>
                        )}
                        <div>
                            <Button type="submit" disabled={tr.processing}>
                                {t('Enregistrer la traduction')}
                            </Button>
                        </div>
                    </form>
                    <table className="mt-4 w-full text-left text-sm">
                        <thead>
                            <tr className="border-b">
                                <th className="py-2">{t('Langue')}</th>
                                <th>{t('Texte français')}</th>
                                <th>{t('Traduction')}</th>
                                <th>
                                    <span className="sr-only">{t('Actions')}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {overrides.length === 0 && (
                                <tr>
                                    <td colSpan={4} className="py-2 text-[#5F6B78]">
                                        {t('Aucune traduction corrigée. Le logiciel utilise les siennes.')}
                                    </td>
                                </tr>
                            )}
                            {overrides.map((o) => (
                                <tr key={o.id} className="border-b">
                                    <td className="py-2">{LOCALES[o.locale as keyof typeof LOCALES]}</td>
                                    <td>{o.key}</td>
                                    <td>{o.value}</td>
                                    <td className="flex gap-2 py-1">
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => tr.setData({ locale: o.locale, key: o.key, value: o.value })}
                                        >
                                            {t('Modifier')}
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => remove(`/admin/texts/translations/${o.id}`, t('Supprimer cette traduction ?'))}
                                        >
                                            {t('Supprimer')}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            </div>
        </AppLayout>
    );
}
