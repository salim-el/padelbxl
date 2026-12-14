import { STATUS_STYLES, StatusBadge } from '@/components/status-badge';
import { useT } from '@/lib/i18n';
import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

// Une réservation dans une case du calendrier : lien (joueur) ou action (gérant).
export type CalendarItem = {
    id: string;
    day: string;
    time: string;
    label: string;
    title: string;
    status: string;
    href?: string;
    onClick?: () => void;
};

// Semaine lundi → dimanche, comme les plannings du club.
const WEEKDAYS = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
// Liseré de gauche : la teinte foncée de chaque état de la charte T10.
const ACCENT: Record<string, string> = {
    pending_payment: 'border-[#17304A]',
    confirmed: 'border-[#C8E64A]',
    used: 'border-[#1D5C7A]',
    cancelled_refunded: 'border-[#5F6B78]',
    cancelled_unrefunded: 'border-[#CC3342]',
    expired: 'border-[#5F6B78]',
    missed: 'border-[#CC3342]',
    frozen: 'border-[#17304A]',
};
const NAV = 'rounded-lg p-1.5 text-white transition hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-[#C8E64A] focus-visible:outline-none';

const isoDate = (y: number, m: number, d: number) => `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;

// Cases du mois : d'abord les jours vides avant le 1er, puis chaque jour avec sa date ISO.
function monthCells(y: number, m: number): ({ day: number; key: string } | null)[] {
    const lead = (new Date(y, m, 1).getDay() + 6) % 7;
    const days = new Date(y, m + 1, 0).getDate();
    const cells: ({ day: number; key: string } | null)[] = Array(lead).fill(null);
    for (let d = 1; d <= days; d++) cells.push({ day: d, key: isoDate(y, m, d) });
    return cells;
}

export function MonthCalendar({
    year,
    month,
    onShift,
    items,
    loading = false,
    maxPerDay = Infinity,
    onMore,
}: {
    year: number;
    month: number;
    onShift: (delta: number) => void;
    items: CalendarItem[];
    loading?: boolean;
    // Au-delà, la case affiche « + N autres » : une journée du club compte vite quinze parties.
    maxPerDay?: number;
    onMore?: (day: string) => void;
}) {
    const t = useT();
    const { locale } = usePage<{ locale: string }>().props;
    const byDay: Record<string, CalendarItem[]> = {};
    for (const it of items) (byDay[it.day] ??= []).push(it);
    const now = new Date();
    const todayKey = isoDate(now.getFullYear(), now.getMonth(), now.getDate());
    const label = new Date(year, month, 1).toLocaleDateString(locale, { month: 'long', year: 'numeric' });

    return (
        <div className="bg-card overflow-hidden rounded-2xl border shadow-sm">
            <div className="flex items-center justify-between bg-[#0E1B2C] px-3 py-2.5 sm:px-4">
                <button type="button" onClick={() => onShift(-1)} aria-label={t('Mois précédent')} className={NAV}>
                    <ChevronLeft className="size-5" aria-hidden />
                </button>
                <span className="text-sm font-bold tracking-wide text-white uppercase sm:text-base">{label}</span>
                <button type="button" onClick={() => onShift(1)} aria-label={t('Mois suivant')} className={NAV}>
                    <ChevronRight className="size-5" aria-hidden />
                </button>
            </div>
            <div className="grid grid-cols-7 border-b bg-[#F7F6F1] text-center text-[11px] font-semibold tracking-wide text-[#5F6B78] uppercase">
                {WEEKDAYS.map((d) => (
                    <span key={d} className="py-2">
                        {t(d)}
                    </span>
                ))}
            </div>
            {loading ? (
                <p className="py-10 text-center text-sm text-[#5F6B78]">{t('Chargement…')}</p>
            ) : (
                <div className="grid grid-cols-7 gap-px bg-[#ECEAE3]">
                    {monthCells(year, month).map((cell, i) => {
                        // Samedi et dimanche légèrement teintés : les journées les plus chargées du club.
                        const weekend = i % 7 >= 5;
                        if (cell === null) return <div key={`vide-${i}`} className="bg-[#F7F6F1]" />;
                        const list = byDay[cell.key] ?? [];
                        const shown = list.slice(0, maxPerDay);
                        const rest = list.length - shown.length;
                        const isToday = cell.key === todayKey;
                        return (
                            <div
                                key={cell.key}
                                className={`flex min-h-16 min-w-0 flex-col gap-0.5 p-1 sm:min-h-24 sm:p-1.5 ${weekend ? 'bg-[#F7F6F1]' : 'bg-card'}`}
                            >
                                <span
                                    aria-current={isToday ? 'date' : undefined}
                                    className={`mb-0.5 inline-flex size-6 items-center justify-center self-end rounded-full text-xs font-semibold ${isToday ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'text-[#5F6B78]'}`}
                                >
                                    {cell.day}
                                </span>
                                {shown.map((it) => {
                                    const cls = `flex w-full min-w-0 items-center gap-1 rounded-md border-l-2 px-1 py-0.5 text-left text-[11px] leading-tight transition hover:brightness-95 focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none ${STATUS_STYLES[it.status] ?? 'bg-[#ECEAE3] text-[#5F6B78]'} ${ACCENT[it.status] ?? 'border-[#5F6B78]'}`;
                                    const body = (
                                        <>
                                            <span className="font-bold">{it.time}</span>
                                            <span className="hidden truncate sm:inline">{it.label}</span>
                                        </>
                                    );
                                    return it.href ? (
                                        <Link key={it.id} href={it.href} title={it.title} className={cls}>
                                            {body}
                                        </Link>
                                    ) : (
                                        <button key={it.id} type="button" onClick={it.onClick} title={it.title} className={cls}>
                                            {body}
                                        </button>
                                    );
                                })}
                                {rest > 0 &&
                                    (onMore ? (
                                        <button
                                            type="button"
                                            onClick={() => onMore(cell.key)}
                                            className="text-left text-[11px] font-semibold text-[#1D5C7A] hover:underline"
                                        >
                                            {t('+ :count autres', { count: rest })}
                                        </button>
                                    ) : (
                                        <span className="text-[11px] font-semibold text-[#5F6B78]">{t('+ :count autres', { count: rest })}</span>
                                    ))}
                            </div>
                        );
                    })}
                </div>
            )}
            <div className="flex flex-wrap items-center gap-2 border-t px-3 py-2">
                {['confirmed', 'pending_payment', 'used', 'missed'].map((s) => (
                    <StatusBadge key={s} status={s} />
                ))}
            </div>
        </div>
    );
}
