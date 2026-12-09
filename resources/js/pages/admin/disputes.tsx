import { PageHeader } from '@/components/page-header';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { DISPUTE_LABELS } from '@/pages/disputes/index';
import { Head, Link } from '@inertiajs/react';

type Dispute = { id: number; is_appeal: boolean; player: string; court: string; starts_at: string; status: string; created_at: string };

// F27 : demandes exceptionnelles, les ouvertes d'abord.
export default function AdminDisputes({ disputes }: { disputes: Dispute[] }) {
    const t = useT();

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Tableau de bord'), href: '/admin' },
                { title: t('Demandes'), href: '/admin/disputes' },
            ]}
        >
            <Head title={t('Demandes exceptionnelles')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Espace gérant')} title={t('Demandes exceptionnelles')} />
                <div className="bg-card overflow-x-auto rounded-xl border">
                    <table className="w-full text-sm">
                        <caption className="sr-only">{t('Demandes exceptionnelles, les ouvertes d’abord')}</caption>
                        <thead>
                            <tr className="border-b text-left">
                                <th className="p-2">{t('Reçue le')}</th>
                                <th className="p-2">{t('Joueur')}</th>
                                <th className="p-2">{t('Réservation')}</th>
                                <th className="p-2">{t('État')}</th>
                                <th className="p-2">
                                    <span className="sr-only">{t('Ouvrir')}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {disputes.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="p-3 text-[#5F6B78]">
                                        {t('Aucune demande.')}
                                    </td>
                                </tr>
                            )}
                            {disputes.map((d) => (
                                <tr key={d.id} className="border-b last:border-0">
                                    <td className="p-2">{d.created_at}</td>
                                    <td className="p-2">{d.player}</td>
                                    <td className="p-2">
                                        {d.court} · {d.starts_at}
                                    </td>
                                    <td className="p-2">
                                        {t(DISPUTE_LABELS[d.status] ?? d.status)}
                                        {d.is_appeal && ` · ${t('Contestation')}`}
                                    </td>
                                    <td className="p-2">
                                        <Link href={`/admin/disputes/${d.id}`} className="font-semibold text-[#1D5C7A] underline">
                                            {t('Ouvrir')}
                                        </Link>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
