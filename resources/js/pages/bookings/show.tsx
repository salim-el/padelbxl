import { BackButton } from '@/components/back-button';
import InvoiceLinks from '@/components/invoice-links';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { euros, SHARE_LABELS, ucfirst } from '@/lib/money';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CalendarDays, Clock, Receipt, RotateCcw, Users } from 'lucide-react';
import { useState } from 'react';

type Booking = {
    id: string;
    court: string;
    date: string;
    time: string;
    status: string;
    price_cents: number;
    free_cancellation_until: string;
    refundable: boolean;
    cancellable: boolean;
};
type Props = {
    booking: Booking;
    qr: string | null;
    qr_window: string | null;
    movable: boolean;
    date_local: string;
    items: { name: string; quantity: number; total_cents: number }[];
    invoices: { number: string; total_cents: number; vat_cents: number; ubl: boolean; credit_notes: string[] }[];
    players: {
        id: number;
        name: string | null;
        is_organizer: boolean;
        open: boolean;
        declined: boolean;
        taken: boolean;
        share_cents: number;
        status: string;
        coverable: boolean;
    }[];
};

export default function Show({ booking, qr, qr_window, movable, date_local, items, invoices, players }: Props) {
    const t = useT();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    // Un double clic n'envoie pas deux fois la même action (paiement Stripe, revanche, annulation).
    const [busy, setBusy] = useState(false);
    const send = (url: string) => router.post(url, {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    const cancel = () => {
        if (confirm(t('Annuler cette réservation ?'))) send(`/bookings/${booking.id}/cancel`);
    };

    return (
        <AppLayout
            breadcrumbs={[
                { title: t('Mes réservations'), href: '/bookings' },
                { title: booking.court, href: '#' },
            ]}
        >
            <Head title={t('Réservation')} />
            <div className="mx-auto flex w-full max-w-lg flex-col gap-5 p-4">
                {errors.booking && (
                    <p role="alert" className="rounded-lg border border-[#9E2833]/30 bg-[#FCE6E8] p-3 text-sm text-[#9E2833]">
                        {errors.booking}
                    </p>
                )}
                <BackButton href="/bookings">{t('Mes réservations')}</BackButton>

                {/* Billet : en-tête marine, QR code au centre, facture en pied. */}
                <article className="overflow-hidden rounded-2xl border bg-white text-[#0E1B2C] shadow-lg">
                    <header className="relative overflow-hidden bg-[#0E1B2C] px-6 py-5 text-[#F7F6F1]">
                        <img src="/images/hero-800.webp" alt="" aria-hidden className="absolute inset-0 h-full w-full object-cover opacity-20" />
                        <div className="relative">
                            <div className="flex items-center justify-between gap-3">
                                <p className="font-mono text-xs font-bold tracking-widest text-[#F7F6F1] uppercase">{t('Partie classique')}</p>
                                <StatusBadge status={booking.status} />
                            </div>
                            <h1 className="mt-1 text-[34px] font-bold uppercase">{booking.court}</h1>
                            <p className="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                                <span className="flex items-center gap-1.5">
                                    <CalendarDays className="size-5" aria-hidden /> {ucfirst(booking.date)}
                                </span>
                                <span className="flex items-center gap-1.5">
                                    <Clock className="size-5" aria-hidden /> {booking.time}
                                </span>
                            </p>
                        </div>
                    </header>

                    {qr ? (
                        <div className="flex flex-col items-center px-6 py-6 text-center">
                            <img src={qr} alt={t('QR code d’accès au terrain')} className="size-56 rounded-lg border p-2" />
                            <p className="mt-3 text-sm font-semibold">{t('Votre QR code personnel')}</p>
                            <p className="text-sm text-[#5F6B78]">
                                {t('Valable de :window, pour ce terrain uniquement.', { window: qr_window ?? '' })}
                            </p>
                        </div>
                    ) : (
                        <p className="px-6 py-6 text-center text-sm text-[#5F6B78]">{t('Aucun QR code actif pour cette réservation.')}</p>
                    )}

                    {/* Découpe du billet. */}
                    <div className="relative border-t-2 border-dashed border-[#DAD7CC]" aria-hidden>
                        <span className="bg-background absolute -top-3 -left-3 size-6 rounded-full" />
                        <span className="bg-background absolute -top-3 -right-3 size-6 rounded-full" />
                    </div>

                    <footer className="space-y-1 px-6 py-4 text-sm">
                        {items.map((i) => (
                            <p key={i.name} className="flex justify-between gap-3 text-[#5F6B78]">
                                <span>
                                    {i.quantity} × {i.name}
                                </span>
                                <span>{euros(i.total_cents)}</span>
                            </p>
                        ))}
                        {invoices.length > 0 ? (
                            invoices.map((i) => (
                                <p key={i.number} className="flex items-center justify-between gap-3">
                                    <span className="flex flex-wrap items-center gap-2">
                                        <Receipt className="size-5 text-[#1D5C7A]" aria-hidden /> {t('Facture :number', { number: i.number })}
                                        <InvoiceLinks booking={booking.id} invoice={i.number} creditNotes={i.credit_notes} />
                                        {i.ubl && (
                                            <a
                                                href={`/bookings/${booking.id}/invoices/${i.number}/ubl`}
                                                download
                                                className="text-[#1D5C7A] underline"
                                            >
                                                {t('Facture électronique (UBL)')}
                                            </a>
                                        )}
                                    </span>
                                    <span>
                                        <strong>{euros(i.total_cents)}</strong>{' '}
                                        <span className="text-[#5F6B78]">{t('dont TVA :vat', { vat: euros(i.vat_cents) })}</span>
                                    </span>
                                </p>
                            ))
                        ) : (
                            <p className="flex justify-between">
                                <span>{t('Prix')}</span>
                                <strong>{euros(booking.price_cents)}</strong>
                            </p>
                        )}
                    </footer>
                </article>

                {players.length > 0 && (
                    <section className="bg-card rounded-2xl border p-5" aria-labelledby="partage">
                        <h2 id="partage" className="mb-3 flex items-center gap-2 text-[22px] font-bold">
                            <Users className="size-5 text-[#1D5C7A]" aria-hidden /> {t('Prix partagé')}
                        </h2>
                        <ul className="space-y-2 text-sm">
                            {players.map((p, i) => (
                                <li key={i} className="flex items-center justify-between gap-3">
                                    <span className="min-w-0 truncate">
                                        {/* Au foot, une invitation refusée ne devient pas une place ouverte : sa part revient à l'organisateur. */}
                                        {p.declined
                                            ? t('Invitation refusée, part à votre charge')
                                            : p.open
                                              ? t(p.taken ? 'Place ouverte, prise par un membre' : 'Place ouverte, encore libre')
                                              : p.name}{' '}
                                        {p.is_organizer && <span className="text-[#5F6B78]">({t('vous')})</span>}
                                    </span>
                                    <span className="flex shrink-0 items-center gap-2">
                                        <span
                                            className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${p.status === 'invited' ? 'bg-[#E6ECF2] text-[#17304A]' : 'bg-[#EEF4D6] text-[#4E6600]'}`}
                                        >
                                            {t(SHARE_LABELS[p.status] ?? p.status)}
                                        </span>
                                        <strong>{euros(p.share_cents)}</strong>
                                        {/* F10 : la carte de garantie a été refusée, l'organisateur règle la part lui-même. */}
                                        {p.coverable && (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                disabled={busy}
                                                onClick={() => send(`/bookings/${booking.id}/cover/${p.id}`)}
                                            >
                                                {t('Régler cette part')}
                                            </Button>
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                {['confirmed', 'used'].includes(booking.status) && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => send(`/bookings/${booking.id}/rematch`)}
                        className="flex items-center justify-center gap-2 rounded-md bg-[#C8E64A] px-4 py-3 text-[15px] font-bold text-[#0E1B2C] transition hover:bg-[#b5d23c] focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none disabled:opacity-60"
                    >
                        <RotateCcw className="size-5" aria-hidden /> {t('Revanche : même terrain, même heure, la semaine prochaine')}
                    </button>
                )}
                {['confirmed', 'used', 'missed', 'cancelled_unrefunded'].includes(booking.status) && !booking.refundable && (
                    <Link href={`/bookings/${booking.id}/dispute`} className="text-sm font-semibold text-[#1D5C7A] underline">
                        {t('Imprévu grave ? Introduire une demande exceptionnelle')}
                    </Link>
                )}
                {booking.cancellable && (
                    <div className="bg-card flex flex-col gap-3 rounded-2xl border p-5">
                        <p className="text-sm">
                            {booking.refundable
                                ? t('Remboursement complet si vous annulez avant le :date.', { date: booking.free_cancellation_until })
                                : t('Le match commence dans moins de 24 h : une annulation ne sera pas remboursée.')}
                        </p>
                        {movable && (
                            <Link
                                href={`/planning?move=${booking.id}&date=${date_local}`}
                                className="flex items-center justify-center gap-2 rounded-md border border-[#1D5C7A] px-4 py-2.5 text-[15px] font-bold text-[#1D5C7A] transition hover:bg-[#E3F0F7] focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                            >
                                <CalendarDays className="size-5" aria-hidden /> {t('Déplacer vers un autre créneau')}
                            </Link>
                        )}
                        <Button variant="destructive" disabled={busy} onClick={cancel}>
                            {t('Annuler la réservation')}
                        </Button>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
