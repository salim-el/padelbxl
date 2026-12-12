import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';

type Dispute = {
    id: number;
    is_appeal: boolean;
    appealable: boolean;
    court: string;
    starts_at: string;
    status: string;
    decision_note: string | null;
    refunded_cents: number | null;
    created_at: string;
};

export const DISPUTE_LABELS: Record<string, string> = {
    received: 'Reçue',
    in_review: 'En examen',
    accepted_full: 'Acceptée',
    accepted_partial: 'Acceptée en partie',
    accepted_credit: 'Acceptée en avoir',
    rejected: 'Refusée',
};

const euros = (cents: number) => (cents / 100).toLocaleString('fr-BE', { style: 'currency', currency: 'EUR' });

// Une décision prise se conteste une seule fois. Le formulaire reste replié pour ne pas pousser à contester.
function AppealForm({ id }: { id: number }) {
    const t = useT();
    const [shown, setShown] = useState(false);
    const { data, setData, post, processing, errors } = useForm({ reason: '' });

    if (!shown) {
        return (
            <Button variant="outline" size="sm" className="mt-3" onClick={() => setShown(true)}>
                {t('Contester la décision')}
            </Button>
        );
    }

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(`/disputes/${id}/appeal`, { preserveScroll: true });
            }}
            className="mt-3 flex flex-col gap-2"
        >
            <label className="flex flex-col gap-1 font-medium">
                {t('Pourquoi la décision doit être revue')}
                <textarea
                    required
                    minLength={20}
                    maxLength={2000}
                    rows={3}
                    value={data.reason}
                    onChange={(e) => setData('reason', e.target.value)}
                    className="rounded-lg border border-[#DAD7CC] bg-white p-3 font-normal"
                />
            </label>
            <p className="text-xs text-[#5F6B78]">{t('Une seule contestation, réexaminée par l’administrateur du club.')}</p>
            {errors.reason && (
                <p role="alert" className="text-[#9E2833]">
                    {errors.reason}
                </p>
            )}
            <Button type="submit" size="sm" disabled={processing}>
                {t('Envoyer la contestation')}
            </Button>
        </form>
    );
}

// F17 : le joueur suit l'état de ses demandes : reçue, en examen, acceptée ou refusée.
export default function Disputes({ disputes }: { disputes: Dispute[] }) {
    const t = useT();

    return (
        <AppLayout breadcrumbs={[{ title: t('Mes demandes'), href: '/disputes' }]}>
            <Head title={t('Mes demandes')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Mon compte')} title={t('Mes demandes exceptionnelles')} />
                {disputes.length === 0 ? (
                    <p className="text-sm text-[#5F6B78]">{t('Aucune demande pour le moment. Elle s’introduit depuis une réservation payée.')}</p>
                ) : (
                    <ul className="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
                        {disputes.map((d) => (
                            <li key={d.id} className="bg-card rounded-2xl border p-4 text-sm">
                                <p className="font-semibold">
                                    {d.is_appeal && `${t('Contestation')} · `}
                                    {d.court} · {d.starts_at}
                                </p>
                                <p className="mt-1">
                                    {t('Introduite le :date', { date: d.created_at })} · <strong>{t(DISPUTE_LABELS[d.status] ?? d.status)}</strong>
                                    {d.refunded_cents ? ` · ${t('remboursé :amount', { amount: euros(d.refunded_cents) })}` : ''}
                                </p>
                                {d.decision_note && <p className="mt-2 text-[#5F6B78]">{d.decision_note}</p>}
                                {d.appealable && <AppealForm id={d.id} />}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </AppLayout>
    );
}
