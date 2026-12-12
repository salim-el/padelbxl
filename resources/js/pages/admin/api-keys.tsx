import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, router, useForm } from '@inertiajs/react';

type Key = { id: number; name: string; owner: string | null; created_at: string; last_used_at: string | null; expires_at: string | null };
const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString('fr-BE') : '—');

// F35 : clés d'API des appareils du club. La clé en clair ne s'affiche qu'une fois, juste après sa création.
export default function ApiKeys({ keys, created }: { keys: Key[]; created: string | null }) {
    const t = useT();
    const form = useForm({ name: '' });

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Tableau de bord'), href: '/admin' },
                { title: t('Clés d’API'), href: '/admin/api-keys' },
            ]}
        >
            <Head title={t('Clés d’API')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Administration')} title={t('Clés d’API des appareils')} />
                <p className="max-w-3xl text-sm text-[#5F6B78]">
                    {t('Une clé donne à un appareil du club, comme la borne ou l’écran d’un terrain, l’accès à l’API pendant un an.')}
                </p>
                {created && (
                    <div role="status" className="rounded-md border border-[#c8e64a] bg-[#f4fadc] p-3 text-sm">
                        <p className="font-semibold">{t('Copiez cette clé maintenant. Elle ne sera plus affichée.')}</p>
                        <code className="mt-2 block break-all select-all">{created}</code>
                    </div>
                )}
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/admin/api-keys', { preserveScroll: true, onSuccess: () => form.reset() });
                    }}
                    className="flex flex-wrap items-end gap-2 text-sm"
                >
                    <label>
                        {t('Nom de l’appareil')}
                        <input
                            required
                            maxLength={100}
                            placeholder={t('écran terrain 1')}
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            className="bg-card mt-1 block w-64 rounded-md border px-2 py-1.5"
                        />
                    </label>
                    <Button type="submit" disabled={form.processing}>
                        {t('Créer une clé')}
                    </Button>
                    {form.errors.name && (
                        <p role="alert" className="w-full text-[#9E2833]">
                            {form.errors.name}
                        </p>
                    )}
                </form>
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b">
                            <th className="py-2">{t('Appareil')}</th>
                            <th>{t('Créée par')}</th>
                            <th>{t('Créée le')}</th>
                            <th>{t('Dernier usage')}</th>
                            <th>{t('Expire le')}</th>
                            <th>
                                <span className="sr-only">{t('Actions')}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {keys.length === 0 && (
                            <tr>
                                <td colSpan={6} className="py-2 text-[#5F6B78]">
                                    {t('Aucune clé pour l’instant.')}
                                </td>
                            </tr>
                        )}
                        {keys.map((k) => (
                            <tr key={k.id} className="border-b">
                                <td className="py-2">{k.name}</td>
                                <td>{k.owner ?? '—'}</td>
                                <td>{date(k.created_at)}</td>
                                <td>{date(k.last_used_at)}</td>
                                <td>{date(k.expires_at)}</td>
                                <td>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            confirm(t('Révoquer la clé de :name ? L’appareil perdra l’accès tout de suite.', { name: k.name })) &&
                                            router.delete(`/admin/api-keys/${k.id}`, { preserveScroll: true })
                                        }
                                    >
                                        {t('Révoquer')}
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AppLayout>
    );
}
