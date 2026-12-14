import { MonthCalendar } from '@/components/month-calendar';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { buttonVariants } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { euros, SHARE_LABELS, shortMonth, ucfirst } from '@/lib/money';
import { Head, Link, usePage } from '@inertiajs/react';
import { Ticket } from 'lucide-react';
import { useState } from 'react';

type Booking = { id: string; court: string; date: string; day: string; time: string; status: string; price_cents: number };
type Invitation = Booking & { organizer: string; share_cents: number; share_status: string };

type StoreCredit = { cents: number; first_expires: string | null };

export default function Index({
    bookings,
    invitations,
    store_credit,
}: {
    bookings: Booking[];
    invitations: Invitation[];
    store_credit: StoreCredit;
}) {
    const t = useT();
    // Retour de Stripe impossible à relire : le message arrive ici.
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [view, setView] = useState<'list' | 'calendar'>('list');
    // Le calendrier s'ouvre sur le mois du jour.
    const today = new Date();
    const [cursor, setCursor] = useState({ y: today.getFullYear(), m: today.getMonth() });
    const shiftMonth = (delta: number) => {
        const d = new Date(cursor.y, cursor.m + delta, 1);
        setCursor({ y: d.getFullYear(), m: d.getMonth() });
    };
    return (
        <AppLayout breadcrumbs={[{ title: t('Mes réservations'), href: '/bookings' }]}>
            <Head title={t('Mes réservations')} />
            <div className="flex flex-col gap-5 p-4">
                {errors.booking && (
                    <p role="alert" className="rounded-lg border border-[#9E2833]/30 bg-[#FCE6E8] p-3 text-sm text-[#9E2833]">
                        {errors.booking}
                    </p>
                )}
                <PageHeader eyebrow={t('Mon espace')} title={t('Mes réservations')}>
                    <Link
                        href="/planning"
                        className="rounded-md bg-[#C8E64A] px-4 py-2 text-[15px] font-bold text-[#0E1B2C] transition hover:bg-[#b5d23c]"
                    >
                        {t('Réserver un terrain')}
                    </Link>
                </PageHeader>

                {store_credit.cents > 0 && (
                    <section aria-labelledby="avoir" className="flex items-center gap-4 rounded-2xl border border-[#4E6600]/30 bg-[#EEF4D6] p-4">
                        <div className="min-w-0 flex-1">
                            <h2 id="avoir" className="text-[22px] font-bold">
                                {t('Votre avoir : :amount', { amount: euros(store_credit.cents) })}
                            </h2>
                            <p className="text-sm text-[#5F6B78]">
                                {t('Il se déduit en priorité de votre prochain paiement. Le premier expire le :date.', {
                                    date: store_credit.first_expires ?? '',
                                })}
                            </p>
                        </div>
                    </section>
                )}

                {invitations.length > 0 && (
                    <section aria-labelledby="invitations" className="flex flex-col gap-3">
                        <h2 id="invitations" className="text-[22px] font-bold">
                            {t('Parties où l’on vous invite')}
                        </h2>
                        <ul className="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
                            {invitations.map((b) => (
                                <li key={b.id} className="h-full">
                                    <Link
                                        href={`/bookings/${b.id}/share`}
                                        className="bg-card group flex h-full flex-col gap-4 rounded-2xl border p-4 shadow-sm transition hover:border-[#1D5C7A] hover:shadow-md focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                                    >
                                        <span className="flex w-full items-center gap-4">
                                            <span className="flex size-16 shrink-0 flex-col items-center justify-center rounded-xl bg-[#E3F0F7] text-[#1D5C7A]">
                                                <span className="text-2xl leading-none font-extrabold">{b.date.split(' ')[1]}</span>
                                                <span className="text-[11px] font-semibold uppercase">{shortMonth(b.date.split(' ')[2])}</span>
                                            </span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block font-bold">
                                                    {b.court} · {t('Invitation de :name', { name: b.organizer })}
                                                </span>
                                                <span className="block text-sm text-[#5F6B78]">
                                                    {ucfirst(b.date)} · {b.time}
                                                </span>
                                                <span className="mt-1 flex items-center gap-3 text-sm">
                                                    <span
                                                        className={`rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap ${b.share_status === 'invited' ? 'bg-[#E6ECF2] text-[#17304A]' : 'bg-[#EEF4D6] text-[#4E6600]'}`}
                                                    >
                                                        {t(SHARE_LABELS[b.share_status] ?? b.share_status)}
                                                    </span>
                                                    <span className="font-semibold">{euros(b.share_cents)}</span>
                                                </span>
                                            </span>
                                        </span>
                                        <span className={buttonVariants({ variant: 'secondary', size: 'sm', className: 'mt-auto self-end' })}>
                                            {t('Voir la partie')}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {bookings.length === 0 ? (
                    <div className="bg-card flex flex-col items-center gap-3 rounded-2xl border border-dashed p-10 text-center">
                        <Ticket className="size-6 text-[#1D5C7A]" aria-hidden />
                        <p className="font-semibold">{t('Aucune réservation pour l’instant.')}</p>
                        <Link href="/planning" className="text-sm font-semibold underline">
                            {t('Voir les créneaux libres')}
                        </Link>
                    </div>
                ) : (
                    <section aria-labelledby="mes-reservations" className="flex flex-col gap-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 id="mes-reservations" className="text-[22px] font-bold">
                                {t('Vos réservations')}
                            </h2>
                            <div className="bg-card inline-flex rounded-lg border p-0.5 text-sm" role="group" aria-label={t('Affichage')}>
                                <button
                                    type="button"
                                    onClick={() => setView('list')}
                                    aria-pressed={view === 'list'}
                                    className={`rounded-md px-3 py-1 font-semibold transition ${view === 'list' ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'text-[#5F6B78] hover:bg-[#EEF4D6]'}`}
                                >
                                    {t('Liste')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setView('calendar')}
                                    aria-pressed={view === 'calendar'}
                                    className={`rounded-md px-3 py-1 font-semibold transition ${view === 'calendar' ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'text-[#5F6B78] hover:bg-[#EEF4D6]'}`}
                                >
                                    {t('Calendrier')}
                                </button>
                            </div>
                        </div>
                        {view === 'calendar' ? (
                            <MonthCalendar
                                year={cursor.y}
                                month={cursor.m}
                                onShift={shiftMonth}
                                items={bookings.map((b) => ({
                                    id: b.id,
                                    day: b.day,
                                    time: b.time.split(' ')[0],
                                    label: b.court,
                                    title: `${b.court} · ${b.time}`,
                                    status: b.status,
                                    href: b.status === 'pending_payment' ? `/bookings/${b.id}/checkout` : `/bookings/${b.id}`,
                                }))}
                            />
                        ) : (
                            <ul className="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
                                {bookings.map((b) => {
                                    // « samedi 24 octobre 2026 » : on garde le jour et le mois pour la pastille.
                                    const [, day, month] = b.date.split(' ');
                                    return (
                                        <li key={b.id} className="h-full">
                                            <Link
                                                href={b.status === 'pending_payment' ? `/bookings/${b.id}/checkout` : `/bookings/${b.id}`}
                                                className="bg-card group flex h-full flex-col gap-4 rounded-2xl border p-4 shadow-sm transition hover:border-[#1D5C7A] hover:shadow-md focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                                            >
                                                <span className="flex w-full items-center gap-4">
                                                    <span
                                                        className={`flex size-16 shrink-0 flex-col items-center justify-center rounded-xl bg-[#E3F0F7] text-[#1D5C7A]`}
                                                    >
                                                        <span className="text-2xl leading-none font-extrabold">{day}</span>
                                                        <span className="text-[11px] font-semibold uppercase">{shortMonth(month)}</span>
                                                    </span>
                                                    <span className="min-w-0 flex-1">
                                                        <span className="flex flex-wrap items-center gap-2">
                                                            <span className="font-bold">{b.court}</span>
                                                        </span>
                                                        <span className="block text-sm text-[#5F6B78]">
                                                            {ucfirst(b.date)} · {b.time}
                                                        </span>
                                                        <span className="mt-1 flex items-center gap-3">
                                                            <StatusBadge status={b.status} />
                                                            <span className="text-sm font-semibold">{euros(b.price_cents)}</span>
                                                        </span>
                                                    </span>
                                                </span>
                                                <span className={buttonVariants({ variant: 'secondary', size: 'sm', className: 'mt-auto self-end' })}>
                                                    {t(b.status === 'pending_payment' ? 'Finir le paiement' : 'Voir la réservation')}
                                                </span>
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
