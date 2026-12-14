import { MonthCalendar } from '@/components/month-calendar';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { euros, SPORT_LABELS } from '@/lib/money';
import { brusselsToday } from '@/lib/utils';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    CalendarCheck,
    ChevronDown,
    CircleX,
    Euro,
    Gauge,
    MoreHorizontal,
    QrCode,
    ShieldAlert,
    Store,
    Users,
    Wallet,
    Wrench,
    type LucideIcon,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type Stats = {
    bookings_today: number;
    occupancy: number;
    occupancy_7d: number;
    occupancy_30d: number;
    revenue_today_cents: number;
    revenue_month_cents: number;
    cancellations_month: number;
};
type Occupancy = { court: string; sport: string; slots: { time: string; rate: number }[] };
// Quatre paliers de vert, lisibles d'un coup d'œil. Le pourcentage reste écrit pour qui ne voit pas la couleur.
const shade = (rate: number) => (rate >= 75 ? 'bg-[#c8e64a]' : rate >= 50 ? 'bg-[#c8e64a]/70' : rate >= 25 ? 'bg-[#c8e64a]/40' : 'bg-card');
// Le comptable demande le mois écoulé : c'est le choix proposé, au format AAAA-MM du champ mois.
const previousMonth = () => {
    const d = new Date();
    d.setDate(1);
    d.setMonth(d.getMonth() - 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
};
type Row = { id: string; court: string; time: string; player: string; status: string; cancellable: boolean; emergency: boolean };
type Latest = { id: string; day: string; played: string; court: string; player: string; booked_at: string; status: string };
type Flag = {
    id: number;
    type: string;
    details: string | null;
    user: { id: number; name: string; email: string; status: string };
    created_at: string;
};
type Pending = { id: number; user: string; court: string; date: string; status: string };
type Appeal = { id: number; user: string; created_at: string };

// F30 et F18 : motifs des signalements, traduits à l'affichage.
const FLAG_LABELS: Record<string, string> = {
    chargeback: 'Contestation bancaire',
    no_show: 'Absences répétées',
    shared_card: 'Même carte sur plusieurs comptes',
    repeated_cancellations: 'Annulations répétées',
    blocked_identity: 'Identité bloquée',
    late_payment: 'Paiement en retard',
};
const pill = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold';
// Couleur de la discipline d'un terrain, comme sur la maquette : vert pour le padel, bleu pour le foot à 5.
const SPORT_PILL: Record<string, string> = { padel: 'bg-[#EEF4D6] text-[#4E6600]', foot5: 'bg-[#E3F0F7] text-[#1D5C7A]' };

// Bloc repliable : les réglages rares restent fermés, le travail du jour reste visible.
function Fold({ id, title, children }: { id: string; title: string; children: React.ReactNode }) {
    return (
        <details className="group bg-card rounded-2xl border shadow-sm">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-2 p-4 focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none">
                <h2 className="text-[22px] font-bold">{title}</h2>
                <ChevronDown className="size-5 transition group-open:rotate-180" aria-hidden />
            </summary>
            <div id={id} className="flex scroll-mt-4 flex-col gap-3 border-t p-4">
                {children}
            </div>
        </details>
    );
}

const QUICK =
    'group inline-flex w-full items-center gap-3 rounded-xl border bg-card px-3 py-3 text-sm font-semibold shadow-sm transition hover:-translate-y-0.5 hover:border-[#C8E64A] hover:shadow-md focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none';
const QUICK_CHIP = 'inline-flex shrink-0 rounded-lg bg-[#EEF4D6] p-1.5 text-[#0E1B2C] transition group-hover:bg-[#C8E64A]';

// Carte de chiffre reprise de NBLogiTrack : une icône, la valeur, puis le libellé. Avec un lien, la carte mène au détail.
function Stat({ icon: Icon, label, value, detail, href }: { icon: LucideIcon; label: string; value: string; detail?: string; href?: string }) {
    const body = (
        <>
            <span className="inline-flex rounded-lg bg-[#EEF4D6] p-2 text-[#0E1B2C]">
                <Icon className="size-5" aria-hidden />
            </span>
            <p className="mt-3 text-3xl font-extrabold">{value}</p>
            <p className="text-muted-foreground text-sm">{label}</p>
            {detail && <p className="mt-0.5 text-xs text-[#5F6B78]">{detail}</p>}
        </>
    );
    const card = 'bg-card block rounded-2xl border p-5 shadow-sm';
    return href ? (
        <a href={href} className={`${card} transition hover:shadow-md focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none`}>
            {body}
        </a>
    ) : (
        <div className={card}>{body}</div>
    );
}

type Rule = {
    id: number;
    name: string;
    day: number | null;
    sport: string;
    start: string;
    end: string;
    price_cents: number;
    vat_rate: number;
    valid_from: string;
    valid_until: string | null;
    upcoming: boolean;
};

// F24 : heures d'ouverture et durée des créneaux.
function Settings({ settings }: { settings: { opens_at: string; closes_at: string; slot_minutes: number } }) {
    const t = useT();
    const form = useForm({ ...settings, slot_minutes: String(settings.slot_minutes) });
    const field = 'bg-card mt-1 block w-full rounded-md border px-2 py-1.5';
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.put('/admin/settings', { preserveScroll: true });
            }}
            className="grid gap-2 text-sm md:grid-cols-2"
        >
            <label>
                {t('Ouverture')}
                <input type="time" required value={form.data.opens_at} onChange={(e) => form.setData('opens_at', e.target.value)} className={field} />
            </label>
            <label>
                {t('Fermeture')}
                <input
                    type="time"
                    required
                    value={form.data.closes_at}
                    onChange={(e) => form.setData('closes_at', e.target.value)}
                    className={field}
                />
            </label>
            <label>
                {/* Le foot à 5 garde des créneaux d'une heure : ce réglage ne vaut que pour le padel. */}
                {t('Durée d’une partie de padel')}
                <select value={form.data.slot_minutes} onChange={(e) => form.setData('slot_minutes', e.target.value)} className={field}>
                    <option value="60">{t(':n minutes', { n: 60 })}</option>
                    <option value="90">{t(':n minutes', { n: 90 })}</option>
                    <option value="120">{t(':n minutes', { n: 120 })}</option>
                </select>
            </label>
            <div className="flex items-end">
                <Button type="submit" variant="outline" disabled={form.processing} className="w-full">
                    {t('Enregistrer')}
                </Button>
            </div>
            {Object.values(form.errors)[0] && (
                <p role="alert" className="text-[#9E2833] md:col-span-2">
                    {Object.values(form.errors)[0]}
                </p>
            )}
        </form>
    );
}

// Jours de la semaine, 1 = lundi comme en base (ISO 8601).
const DAYS = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

// F24 : nouveau tarif, tout de suite ou à une date future.
function NewRule() {
    const t = useT();
    const today = brusselsToday();
    const form = useForm({
        name: '',
        day_of_week: '',
        sport: 'padel',
        start_time: '09:00',
        end_time: '17:00',
        price: '',
        vat_rate: '6',
        valid_from: today,
    });
    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, day_of_week: d.day_of_week || null, price_cents: Math.round(parseFloat(d.price.replace(',', '.')) * 100) }));
        form.post('/admin/pricing-rules', { preserveScroll: true, onSuccess: () => form.reset('name', 'price') });
    };
    const field = 'bg-card mt-1 block w-full rounded-md border px-2 py-1.5';
    return (
        <form onSubmit={submit} className="mt-4 grid gap-2 border-t pt-4 text-sm md:grid-cols-3">
            <p className="font-semibold md:col-span-3">{t('Nouveau tarif')}</p>
            <label className="md:col-span-2">
                {t('Nom')}
                <input
                    required
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    className={field}
                    placeholder={t('Heures creuses hiver')}
                />
            </label>
            <label>
                {t('Discipline')}
                <select value={form.data.sport} onChange={(e) => form.setData('sport', e.target.value)} className={field}>
                    {Object.entries(SPORT_LABELS).map(([value, label]) => (
                        <option key={value} value={value}>
                            {t(label)}
                        </option>
                    ))}
                </select>
            </label>
            <label>
                {t('Jours')}
                <select value={form.data.day_of_week} onChange={(e) => form.setData('day_of_week', e.target.value)} className={field}>
                    <option value="">{t('Tous les jours')}</option>
                    {DAYS.map((day, i) => (
                        <option key={day} value={i + 1}>
                            {t(day)}
                        </option>
                    ))}
                </select>
            </label>
            <label>
                {t('De')}
                <input
                    type="time"
                    required
                    value={form.data.start_time}
                    onChange={(e) => form.setData('start_time', e.target.value)}
                    className={field}
                />
            </label>
            <label>
                {t('À')}
                <input type="time" required value={form.data.end_time} onChange={(e) => form.setData('end_time', e.target.value)} className={field} />
            </label>
            <label>
                {t('Prix TTC (€)')}
                <input
                    required
                    inputMode="decimal"
                    value={form.data.price}
                    onChange={(e) => form.setData('price', e.target.value)}
                    className={field}
                />
            </label>
            <label>
                {t('TVA')}
                <select value={form.data.vat_rate} onChange={(e) => form.setData('vat_rate', e.target.value)} className={field}>
                    <option value="6">{t('6 % (accès au terrain)')}</option>
                    <option value="21">21 %</option>
                </select>
            </label>
            <label>
                {t('À partir du')}
                <input
                    type="date"
                    required
                    min={today}
                    value={form.data.valid_from}
                    onChange={(e) => form.setData('valid_from', e.target.value)}
                    className={field}
                />
            </label>
            <div className="flex items-end">
                <Button type="submit" disabled={form.processing} className="w-full">
                    {t('Ajouter')}
                </Button>
            </div>
            {Object.values(form.errors)[0] && (
                <p role="alert" className="text-[#9E2833] md:col-span-3">
                    {Object.values(form.errors)[0]}
                </p>
            )}
        </form>
    );
}
type Closure = { id: number; court: string; reason: string; from: string; to: string };

function PriceRow({ rule }: { rule: Rule }) {
    const t = useT();
    const [value, setValue] = useState((rule.price_cents / 100).toFixed(2));
    const save = (e: React.FormEvent) => {
        e.preventDefault();
        router.patch(
            `/admin/pricing-rules/${rule.id}`,
            { price_cents: Math.round(parseFloat(value.replace(',', '.')) * 100) },
            { preserveScroll: true },
        );
    };
    return (
        <form onSubmit={save} className="flex flex-wrap items-center justify-between gap-2 border-b py-2 last:border-0">
            <label htmlFor={`rule-${rule.id}`} className="text-sm">
                <span className="font-semibold">{rule.name}</span> · {rule.day ? `${t(DAYS[rule.day - 1])} · ` : ''}
                {rule.start} – {rule.end} · {t('TVA :rate %', { rate: rule.vat_rate })}
                <span className="text-muted-foreground block text-xs">
                    {rule.upcoming ? t('À partir du :date', { date: rule.valid_from }) : t('Depuis le :date', { date: rule.valid_from })}
                    {rule.valid_until ? ` · ${t('jusqu’au :date', { date: rule.valid_until })}` : ''}
                </span>
            </label>
            <span className="flex items-center gap-2">
                <input
                    id={`rule-${rule.id}`}
                    inputMode="decimal"
                    value={value}
                    onChange={(e) => setValue(e.target.value)}
                    className="bg-card w-24 rounded-md border px-2 py-1 text-right"
                />
                <span className="text-sm">€</span>
                <Button type="submit" variant="outline" size="sm">
                    {t('Enregistrer')}
                </Button>
                {!rule.valid_until && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            const until = prompt(t('Dernier jour de ce tarif (AAAA-MM-JJ) :'), brusselsToday());
                            if (until) router.post(`/admin/pricing-rules/${rule.id}/close`, { valid_until: until }, { preserveScroll: true });
                        }}
                    >
                        {t('Clôturer')}
                    </Button>
                )}
            </span>
        </form>
    );
}

export default function Dashboard({
    stats,
    day,
    today,
    latest,
    courts,
    minutes,
    players,
    rules,
    settings,
    closures,
    flags,
    disputes,
    appeals,
    occupancy_grid,
}: {
    stats: Stats;
    occupancy_grid: Occupancy[];
    day: string;
    today: Row[];
    latest: Latest[];
    courts: { id: number; name: string; sport: string }[];
    minutes: Record<string, number>;
    players: Record<string, number>;
    rules: Rule[];
    settings: { opens_at: string; closes_at: string; slot_minutes: number };
    closures: Closure[];
    flags: Flag[];
    disputes: Pending[];
    appeals: Appeal[];
}) {
    const t = useT();
    const { errors, locale } = usePage<{ errors: Record<string, string>; locale: string }>().props;
    const closure = useForm({ court_id: courts[0]?.id ?? 0, from: '', to: '', reason: '' });

    type CalBooking = { id: string; day: string; court: string; time: string; player: string; status: string };
    // Calendrier mois (tous terrains) : le mois courant se charge dès l'ouverture du tableau de bord,
    // les mois voisins dès qu'on est en vue Mois, et chaque mois reste en mémoire jusqu'au prochain rechargement des données.
    const [dayView, setDayView] = useState<'jour' | 'mois'>('jour');
    const [months, setMonths] = useState<Record<string, CalBooking[]>>({});
    const requested = useRef(new Set<string>());
    // Mois dont le chargement a échoué : ni mis en cache vide, ni redemandés en boucle ; le gérant relance.
    const [failed, setFailed] = useState<string[]>([]);
    const now = new Date();
    const [cursor, setCursor] = useState({ y: now.getFullYear(), m: now.getMonth() });
    const keyOf = (y: number, m: number) => {
        const d = new Date(y, m, 1);
        return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
    };
    const monthKey = keyOf(cursor.y, cursor.m);
    const monthData = months[monthKey] ?? null;
    const shiftMonth = (delta: number) => {
        const d = new Date(cursor.y, cursor.m + delta, 1);
        setCursor({ y: d.getFullYear(), m: d.getMonth() });
    };
    // Une action du gérant recharge les réservations du jour : le cache des mois repart de zéro.
    useEffect(() => {
        requested.current.clear();
        setMonths({});
    }, [today]);
    useEffect(() => {
        const load = (key: string) => {
            if (requested.current.has(key) || failed.includes(key)) return;
            requested.current.add(key);
            fetch(`/admin/bookings/month?month=${key}`, { headers: { Accept: 'application/json' } })
                .then((r) => {
                    if (!r.ok) throw new Error(String(r.status));
                    return r.json();
                })
                .then((list: unknown) => setMonths((all) => ({ ...all, [key]: Array.isArray(list) ? (list as CalBooking[]) : [] })))
                .catch(() => {
                    requested.current.delete(key);
                    setFailed((all) => [...all, key]);
                });
        };
        load(monthKey);
        if (dayView === 'mois') {
            load(keyOf(cursor.y, cursor.m - 1));
            load(keyOf(cursor.y, cursor.m + 1));
        }
    }, [dayView, monthKey, cursor.y, cursor.m, today, failed]);

    // La colonne « En attente de décision » s'arrête au bas du tableau du jour et défile à l'intérieur (desktop seul).
    const dayRef = useRef<HTMLDivElement>(null);
    const listRef = useRef<HTMLUListElement>(null);
    const [listMax, setListMax] = useState<number>();
    useEffect(() => {
        const compute = () => {
            if (window.innerWidth < 1024 || !dayRef.current || !listRef.current) {
                setListMax(undefined);
                return;
            }
            const h = dayRef.current.getBoundingClientRect().bottom - listRef.current.getBoundingClientRect().top;
            // Plancher de 240 px : un bloc de gauche encore court ne déroule pas toute la liste.
            setListMax(Math.max(h, 240));
        };
        compute();
        const ro = new ResizeObserver(compute);
        if (dayRef.current) ro.observe(dayRef.current);
        window.addEventListener('resize', compute);
        return () => {
            ro.disconnect();
            window.removeEventListener('resize', compute);
        };
    }, [today, disputes, appeals, dayView, monthData]);

    const showDay = (value: string) => {
        router.get('/admin', value ? { day: value } : {}, { preserveScroll: true });
    };
    // Annulation par le club : tout est remboursé, le motif part chez les joueurs.
    const cancelBooking = (b: Row) => {
        const reason = prompt(
            t('Annuler la réservation de :player (:court, :time) ?\nTout est remboursé. Motif envoyé aux joueurs, dix caractères au moins :', {
                player: b.player,
                court: b.court,
                time: b.time,
            }),
        );
        if (reason) router.post(`/admin/bookings/${b.id}/cancel`, { reason }, { preserveScroll: true });
    };
    // Borne en panne : code de secours donné au joueur du créneau.
    const emergencyCode = (b: Row) => {
        if (
            confirm(
                t('Borne en panne : donner un code de secours pour :player (:court, :time) ?', { player: b.player, court: b.court, time: b.time }),
            )
        )
            router.post(`/admin/bookings/${b.id}/emergency-code`, {}, { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={[{ title: t('Tableau de bord'), href: '/admin' }]}>
            <Head title={t('Tableau de bord')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader eyebrow={t('Espace gérant')} title={t('Tableau de bord')} />

                {/* Bento : l'occupation du jour pilote la lecture (grande tuile + jauge), les quatre autres chiffres suivent. */}
                <section aria-label={t('Chiffres du jour')} className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <a
                        href="#occupation-mois"
                        className="bg-card col-span-2 flex flex-col gap-3 rounded-2xl border p-5 shadow-sm transition hover:shadow-md focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                    >
                        <div className="flex items-center justify-between">
                            <span className="inline-flex rounded-lg bg-[#EEF4D6] p-2 text-[#0E1B2C]">
                                <Gauge className="size-5" aria-hidden />
                            </span>
                            <span className="text-xs font-semibold text-[#1D5C7A]">{t('Voir le détail')}</span>
                        </div>
                        <div>
                            <p className="text-5xl font-extrabold">{stats.occupancy.toLocaleString(locale)} %</p>
                            <p className="text-muted-foreground text-sm">{t('Occupation des terrains aujourd’hui')}</p>
                        </div>
                        <div className="mt-auto flex flex-col gap-2 pt-2">
                            <div className="h-2 overflow-hidden rounded-full bg-[#EEF4D6]">
                                <div className="h-full rounded-full bg-[#C8E64A]" style={{ width: `${Math.min(100, stats.occupancy)}%` }} />
                            </div>
                            <div className="flex gap-4 text-xs text-[#5F6B78]">
                                <span>
                                    <strong className="text-foreground">{stats.occupancy_7d.toLocaleString(locale)} %</strong> {t('sur 7 jours')}
                                </span>
                                <span>
                                    <strong className="text-foreground">{stats.occupancy_30d.toLocaleString(locale)} %</strong> {t('sur 30 jours')}
                                </span>
                            </div>
                        </div>
                    </a>
                    <Stat icon={CalendarCheck} label={t('Réservations aujourd’hui')} value={String(stats.bookings_today)} href="#jour" />
                    <Stat icon={Euro} label={t('Encaissé aujourd’hui (TTC)')} value={euros(stats.revenue_today_cents)} />
                    <div className="col-span-2">
                        <Stat icon={Wallet} label={t('Encaissé ce mois (TTC)')} value={euros(stats.revenue_month_cents)} href="#comptabilite-mois" />
                    </div>
                    <div className="col-span-2">
                        <Stat icon={CircleX} label={t('Annulations ce mois')} value={String(stats.cancellations_month)} />
                    </div>
                </section>

                {/* Comme le tableau de bord de NBLogiTrack : le travail du jour à gauche, ce qui attend une décision à droite. */}
                <div className="grid items-start gap-6 lg:grid-cols-3">
                    <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
                        <section id="jour" className="flex scroll-mt-4 flex-col gap-2">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="text-[22px] font-bold">
                                    {dayView === 'mois' ? t('Réservations du mois') : t('Réservations du jour')}
                                </h2>
                                <div className="flex flex-wrap items-center gap-2">
                                    {dayView === 'jour' && (
                                        <label className="flex items-center gap-2 text-sm">
                                            {t('Jour affiché')}
                                            <input
                                                type="date"
                                                value={day}
                                                onChange={(e) => showDay(e.target.value)}
                                                className="bg-card rounded-md border px-2 py-1"
                                            />
                                        </label>
                                    )}
                                    <div className="bg-card inline-flex rounded-lg border p-0.5 text-sm" role="group" aria-label={t('Affichage')}>
                                        <button
                                            type="button"
                                            onClick={() => setDayView('jour')}
                                            aria-pressed={dayView === 'jour'}
                                            className={`rounded-md px-3 py-1 font-semibold transition ${dayView === 'jour' ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'text-[#5F6B78] hover:bg-[#EEF4D6]'}`}
                                        >
                                            {t('Jour')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setDayView('mois')}
                                            aria-pressed={dayView === 'mois'}
                                            className={`rounded-md px-3 py-1 font-semibold transition ${dayView === 'mois' ? 'bg-[#C8E64A] text-[#0E1B2C]' : 'text-[#5F6B78] hover:bg-[#EEF4D6]'}`}
                                        >
                                            {t('Mois')}
                                        </button>
                                    </div>
                                </div>
                            </div>
                            {(errors.booking || errors.reason) && (
                                <p role="alert" className="text-sm text-[#9E2833]">
                                    {errors.booking ?? errors.reason}
                                </p>
                            )}
                            <div ref={dayRef}>
                                {dayView === 'mois' && failed.includes(monthKey) && (
                                    <p role="alert" className="mb-2 flex items-center gap-2 text-sm text-[#9E2833]">
                                        {t('Le calendrier n’a pas pu se charger.')}
                                        <Button size="sm" variant="outline" onClick={() => setFailed((all) => all.filter((k) => k !== monthKey))}>
                                            {t('Réessayer')}
                                        </Button>
                                    </p>
                                )}
                                {dayView === 'mois' ? (
                                    <MonthCalendar
                                        year={cursor.y}
                                        month={cursor.m}
                                        onShift={shiftMonth}
                                        loading={monthData === null && !failed.includes(monthKey)}
                                        maxPerDay={3}
                                        onMore={showDay}
                                        items={(monthData ?? []).map((b) => ({
                                            id: b.id,
                                            day: b.day,
                                            time: b.time,
                                            label: b.court,
                                            title: `${b.court} · ${b.time} · ${b.player}`,
                                            status: b.status,
                                            onClick: () => showDay(b.day),
                                        }))}
                                    />
                                ) : today.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">{t('Aucune réservation ce jour-là.')}</p>
                                ) : (
                                    <div className="bg-card relative overflow-x-auto rounded-xl border">
                                        <table className="w-full text-sm">
                                            <thead>
                                                <tr className="text-muted-foreground border-b bg-[#F7F6F1] text-left text-xs font-semibold tracking-wide uppercase">
                                                    <th className="p-3">{t('Heure')}</th>
                                                    <th className="p-3">{t('Terrain')}</th>
                                                    <th className="p-3">{t('Joueur')}</th>
                                                    <th className="p-3">{t('État')}</th>
                                                    <th className="p-3">
                                                        <span className="sr-only">{t('Action')}</span>
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {today.map((b) => (
                                                    <tr key={b.id} className="border-b transition-colors last:border-0 hover:bg-[#F7F6F1]">
                                                        <td className="p-3 whitespace-nowrap">{b.time}</td>
                                                        <td className="p-3">{b.court}</td>
                                                        <td className="p-3">{b.player}</td>
                                                        <td className="p-3">
                                                            <StatusBadge status={b.status} />
                                                        </td>
                                                        <td className="p-3 text-right">
                                                            {(b.emergency || b.cancellable) && (
                                                                <DropdownMenu>
                                                                    <DropdownMenuTrigger asChild>
                                                                        <Button variant="outline" size="sm" aria-label={t('Actions')}>
                                                                            <MoreHorizontal className="size-4" aria-hidden />
                                                                        </Button>
                                                                    </DropdownMenuTrigger>
                                                                    <DropdownMenuContent align="end">
                                                                        {b.emergency && (
                                                                            <DropdownMenuItem onSelect={() => emergencyCode(b)}>
                                                                                {t('Code de secours')}
                                                                            </DropdownMenuItem>
                                                                        )}
                                                                        {b.cancellable && (
                                                                            <DropdownMenuItem
                                                                                onSelect={() => cancelBooking(b)}
                                                                                className="text-[#CC3342] focus:text-[#CC3342]"
                                                                            >
                                                                                {t('Annuler et rembourser')}
                                                                            </DropdownMenuItem>
                                                                        )}
                                                                    </DropdownMenuContent>
                                                                </DropdownMenu>
                                                            )}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                            </div>
                        </section>
                    </div>
                    <aside aria-label={t('À traiter')} className="flex min-w-0 flex-col gap-4">
                        {/* Les gestes de tous les jours, à un clic : encaisser, ouvrir la borne, régler un terrain. */}
                        <nav aria-label={t('Actions rapides')} className="grid grid-cols-2 gap-2">
                            <Link href="/admin/counter" className={QUICK}>
                                <span className={QUICK_CHIP}>
                                    <Store className="size-4" aria-hidden />
                                </span>
                                {t('Encaisser au comptoir')}
                            </Link>
                            <Link href="/kiosk" className={QUICK}>
                                <span className={QUICK_CHIP}>
                                    <QrCode className="size-4" aria-hidden />
                                </span>
                                {t('Borne d’accès')}
                            </Link>
                            <a href="#reglages" className={QUICK}>
                                <span className={QUICK_CHIP}>
                                    <Wrench className="size-4" aria-hidden />
                                </span>
                                {t('Fermer un terrain')}
                            </a>
                            <Link href="/admin/clients" className={QUICK}>
                                <span className={QUICK_CHIP}>
                                    <Users className="size-4" aria-hidden />
                                </span>
                                {t('Clients')}
                            </Link>
                        </nav>
                        {/* Ce qui attend une décision passe avant tout le reste : demandes, contestations, puis signalements. */}
                        {(disputes.length > 0 || appeals.length > 0) && (
                            <div className="flex flex-col gap-4">
                                <section aria-labelledby="decisions" className="flex flex-col gap-2 rounded-2xl border p-4">
                                    <h2 id="decisions" className="text-[22px] font-bold">
                                        {t('En attente de décision')}
                                    </h2>
                                    <ul
                                        ref={listRef}
                                        style={listMax ? { maxHeight: listMax, overflowY: 'auto' } : undefined}
                                        className="flex flex-col gap-2 pr-1"
                                    >
                                        {disputes.map((d) => (
                                            <li
                                                key={`d${d.id}`}
                                                className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 text-sm"
                                            >
                                                <span>
                                                    <strong>{t('Demande exceptionnelle')}</strong> · {d.user} · {d.court}, {d.date}
                                                </span>
                                                <Link href={`/admin/disputes/${d.id}`} className="font-semibold underline">
                                                    {t('Ouvrir')}
                                                </Link>
                                            </li>
                                        ))}
                                        {appeals.map((a) => (
                                            <li
                                                key={`a${a.id}`}
                                                className="bg-card flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 text-sm"
                                            >
                                                <span>
                                                    <strong>{t('Contestation d’une suspension')}</strong> · {a.user} · {a.created_at}
                                                </span>
                                                <Link href="/admin/appeals" className="font-semibold underline">
                                                    {t('Ouvrir')}
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                            </div>
                        )}
                        {flags.length === 0 && disputes.length === 0 && appeals.length === 0 && (
                            <p className="bg-card rounded-2xl border p-4 text-sm text-[#5F6B78]">{t('Rien à traiter pour l’instant.')}</p>
                        )}
                    </aside>
                    <div className="min-w-0 lg:col-span-2">
                        <section className="flex flex-col gap-2">
                            <h2 className="text-[22px] font-bold">{t('Dernières réservations')}</h2>
                            {latest.length === 0 ? (
                                <p className="text-muted-foreground text-sm">{t('Aucune réservation pour l’instant.')}</p>
                            ) : (
                                <div className="bg-card relative overflow-x-auto rounded-xl border">
                                    <table className="w-full text-sm">
                                        <thead>
                                            <tr className="text-muted-foreground border-b bg-[#F7F6F1] text-left text-xs font-semibold tracking-wide uppercase">
                                                <th className="p-3">{t('Réservée le')}</th>
                                                <th className="p-3">{t('Jour joué')}</th>
                                                <th className="p-3">{t('Terrain')}</th>
                                                <th className="p-3">{t('Joueur')}</th>
                                                <th className="p-3">{t('État')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {latest.map((b) => (
                                                <tr key={b.id} className="border-b transition-colors last:border-0 hover:bg-[#F7F6F1]">
                                                    <td className="p-3 whitespace-nowrap">{b.booked_at}</td>
                                                    <td className="p-3 whitespace-nowrap">
                                                        <button type="button" className="underline underline-offset-2" onClick={() => showDay(b.day)}>
                                                            {b.played}
                                                        </button>
                                                    </td>
                                                    <td className="p-3">{b.court}</td>
                                                    <td className="p-3">{b.player}</td>
                                                    <td className="p-3">
                                                        <StatusBadge status={b.status} />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </section>
                    </div>
                    {flags.length > 0 && (
                        <section aria-labelledby="signalements" className="flex flex-col gap-2 rounded-2xl border border-[#CC3342]/30 p-4">
                            <h2 id="signalements" className="flex items-center gap-2 text-[22px] font-bold">
                                <ShieldAlert className="size-5" aria-hidden />
                                {t('Signalements à examiner')}
                            </h2>
                            <p className="text-sm text-[#5F6B78]">
                                {t(
                                    'Le système signale, il ne sanctionne jamais seul. Vérifiez, puis classez le signalement ; une suspension se décide dans la liste des comptes.',
                                )}
                            </p>
                            <ul className="flex flex-col gap-2">
                                {flags.map((f) => (
                                    <li key={f.id} className="bg-card flex flex-col gap-2 rounded-xl border p-3 text-sm">
                                        <div className="min-w-0">
                                            <p className="font-semibold">
                                                {t(FLAG_LABELS[f.type] ?? f.type)} · {f.user.name} ({f.user.email})
                                            </p>
                                            {f.details && <p className="text-[#5F6B78]">{f.details}</p>}
                                            <p className="text-xs text-[#5F6B78]">{f.created_at}</p>
                                        </div>
                                        <div className="flex gap-4 border-t pt-2">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(`/admin/flags/${f.id}/review`, { status: 'dismissed' }, { preserveScroll: true })
                                                }
                                                className="font-semibold underline"
                                            >
                                                {t('Classer sans suite')}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(`/admin/flags/${f.id}/review`, { status: 'actioned' }, { preserveScroll: true })
                                                }
                                                className="font-semibold text-[#9E2833] underline"
                                            >
                                                {t('Mesure prise')}
                                            </button>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>

                <Fold id="occupation-mois" title={t('Occupation par terrain et par heure')}>
                    <p className="text-sm text-[#5F6B78]">{t('Part des jours du mois où le créneau est pris, aujourd’hui compris.')}</p>
                    {/* Une colonne par discipline : le padel à gauche, le foot à droite. */}
                    <div className="grid gap-6 lg:grid-cols-2">
                        {[...new Set(occupancy_grid.map((c) => c.sport))].map((sport) => (
                            <div key={sport} className="flex flex-col gap-3">
                                {occupancy_grid
                                    .filter((c) => c.sport === sport)
                                    .map((c) => (
                                        <div key={c.court} className="flex flex-col gap-1">
                                            <h3 className="font-semibold">{c.court}</h3>
                                            <ul className="flex flex-wrap gap-1">
                                                {c.slots.map((s) => (
                                                    <li
                                                        key={s.time}
                                                        className={`${shade(s.rate)} w-16 rounded-lg border px-2 py-1 text-center text-xs`}
                                                    >
                                                        <span className="block text-[#5F6B78]">{s.time}</span>
                                                        <span className="font-semibold">{s.rate} %</span>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    ))}
                            </div>
                        ))}
                    </div>
                </Fold>

                <Fold id="disciplines" title={t('Terrains et tarifs par discipline')}>
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="bg-card rounded-2xl border p-5">
                            <h3 className="text-[22px] font-bold">{t('Terrains')}</h3>
                            <p className="text-muted-foreground mb-2 text-sm">
                                {t('Chaque terrain a sa discipline. La discipline fixe la durée du créneau et le nombre de joueurs.')}
                            </p>
                            <div className="relative overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b text-left">
                                            <th className="p-2">{t('Terrain')}</th>
                                            <th className="p-2">{t('Discipline')}</th>
                                            <th className="p-2">{t('Créneau')}</th>
                                            <th className="p-2">{t('Joueurs')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {courts.map((c) => (
                                            <tr key={c.id} className="border-b last:border-0">
                                                <td className="p-2">{c.name}</td>
                                                <td className="p-2">
                                                    <span className={`${pill} ${SPORT_PILL[c.sport]}`}>{t(SPORT_LABELS[c.sport])}</span>
                                                </td>
                                                <td className="p-2 whitespace-nowrap">{t(':n min', { n: minutes[c.sport] })}</td>
                                                <td className="p-2">{players[c.sport]}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div className="bg-card rounded-2xl border p-5">
                            <h3 className="text-[22px] font-bold">{t('Tarifs par discipline')}</h3>
                            <p className="text-muted-foreground mb-2 text-sm">
                                {t('Prix TTC par créneau. Les réservations déjà payées gardent leur prix.')}
                            </p>
                            {Object.keys(SPORT_LABELS)
                                .filter((s) => rules.some((r) => r.sport === s))
                                .map((s) => (
                                    <div key={s} className="mt-3">
                                        <h4 className="text-sm font-semibold">
                                            {t(SPORT_LABELS[s])} · {t(':n min', { n: minutes[s] })}
                                        </h4>
                                        {rules
                                            .filter((r) => r.sport === s)
                                            .map((r) => (
                                                <PriceRow key={r.id} rule={r} />
                                            ))}
                                    </div>
                                ))}
                            <NewRule />
                            {(errors.pricing || errors.valid_until) && (
                                <p role="alert" className="mt-2 text-sm text-[#9E2833]">
                                    {errors.pricing ?? errors.valid_until}
                                </p>
                            )}
                            {errors.price_cents && (
                                <p role="alert" className="mt-2 text-sm text-[#9E2833]">
                                    {errors.price_cents}
                                </p>
                            )}
                        </div>
                    </div>
                </Fold>

                {/* Deux colonnes quand la largeur le permet. */}
                <div className="grid items-start gap-6 lg:grid-cols-2">
                    <Fold id="reglages" title={t('Horaires et fermetures')}>
                        <div className="bg-card rounded-2xl border p-5">
                            <h3 className="text-xl font-bold">{t('Horaires')}</h3>
                            <p className="text-muted-foreground mb-2 text-sm">{t('Les réservations déjà faites gardent leurs heures.')}</p>
                            <Settings settings={settings} />
                        </div>

                        <div className="bg-card rounded-2xl border p-5">
                            <h3 className="text-xl font-bold">{t('Fermer un terrain')}</h3>
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    closure.post('/admin/closures', { preserveScroll: true, onSuccess: () => closure.reset('from', 'to', 'reason') });
                                }}
                                className="mt-2 grid gap-2 md:grid-cols-2"
                            >
                                <label className="text-sm">
                                    {t('Terrain')}
                                    <select
                                        value={closure.data.court_id}
                                        onChange={(e) => closure.setData('court_id', Number(e.target.value))}
                                        className="bg-card mt-1 block w-full rounded-md border px-2 py-1.5"
                                    >
                                        {courts.map((c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.name} · {t(SPORT_LABELS[c.sport])}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                                <label className="text-sm">
                                    {t('Motif')}
                                    <input
                                        value={closure.data.reason}
                                        onChange={(e) => closure.setData('reason', e.target.value)}
                                        placeholder={t('Réparation du gazon')}
                                        className="bg-card mt-1 block w-full rounded-md border px-2 py-1.5"
                                    />
                                </label>
                                <label className="text-sm">
                                    {t('Du')}
                                    <input
                                        type="datetime-local"
                                        value={closure.data.from}
                                        onChange={(e) => closure.setData('from', e.target.value)}
                                        className="bg-card mt-1 block w-full rounded-md border px-2 py-1.5"
                                    />
                                </label>
                                <label className="text-sm">
                                    {t('Au')}
                                    <input
                                        type="datetime-local"
                                        value={closure.data.to}
                                        onChange={(e) => closure.setData('to', e.target.value)}
                                        className="bg-card mt-1 block w-full rounded-md border px-2 py-1.5"
                                    />
                                </label>
                                {(errors.closure || Object.keys(closure.errors).length > 0) && (
                                    <p role="alert" className="text-sm text-[#9E2833] md:col-span-2">
                                        {errors.closure ?? t('Vérifiez le terrain, les dates et le motif.')}
                                    </p>
                                )}
                                <Button type="submit" variant="destructive" disabled={closure.processing} className="md:col-span-2">
                                    {t('Fermer ce terrain')}
                                </Button>
                            </form>
                            {closures.length > 0 && (
                                <ul className="mt-4 space-y-2 text-sm">
                                    {closures.map((c) => (
                                        <li
                                            key={c.id}
                                            className="flex items-center justify-between gap-2 rounded-lg bg-[#FCE6E8] px-3 py-2 text-[#9E2833]"
                                        >
                                            <span>
                                                <strong>{c.court}</strong> · {c.from} → {c.to} · {c.reason}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => router.delete(`/admin/closures/${c.id}`, { preserveScroll: true })}
                                                className="font-semibold underline"
                                            >
                                                {t('Rouvrir')}
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </Fold>
                    {/* F33 : un vrai téléchargement de fichier, donc un formulaire natif et non une visite Inertia. */}
                    <Fold id="comptabilite-mois" title={t('Export pour le comptable')}>
                        <p className="text-sm text-[#5F6B78]">{t('Factures et notes de crédit du mois choisi, dans un fichier CSV.')}</p>
                        <form method="get" action="/admin/accounting-export" className="flex flex-wrap items-end gap-2">
                            <label className="flex flex-col gap-1 text-sm font-medium">
                                {t('Mois')}
                                <input type="month" name="month" required defaultValue={previousMonth()} className="rounded-lg border px-3 py-2" />
                            </label>
                            <Button type="submit">{t('Télécharger')}</Button>
                        </form>
                    </Fold>
                </div>
            </div>
        </AppLayout>
    );
}
