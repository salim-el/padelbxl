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
                {disputes.length === 0 && <p className="text-[#5F6B78]">{t('Aucune demande.')}</p>}
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {disputes.map((d) => (
                        <Link
                            key={d.id}
                            href={`/admin/disputes/${d.id}`}
                            className="bg-card flex flex-col gap-2 rounded-2xl border p-4 shadow-sm transition-colors hover:border-[#C8E64A] hover:bg-[#F7F6F1]"
                        >
                            <div className="flex items-center justify-between gap-2">
                                <span className="font-semibold">{d.player}</span>
                                <span
                                    className={`inline-flex shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold ${d.status === 'received' ? 'bg-[#ECEAE3] text-[#5F6B78]' : 'bg-[#E6ECF2] text-[#17304A]'}`}
                                >
                                    {t(DISPUTE_LABELS[d.status] ?? d.status)}
                                </span>
                            </div>
                            <p className="text-sm">
                                {d.court} · {d.starts_at}
                            </p>
                            <p className="text-muted-foreground text-xs">
                                {t('Reçue le')} {d.created_at}
                                {d.is_appeal && ` · ${t('Contestation')}`}
                            </p>
                            <span className="mt-auto text-sm font-semibold text-[#1D5C7A]">{t('Ouvrir')}</span>
                        </Link>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}
