import LanguageSwitcher from '@/components/language-switcher';
import { useT } from '@/lib/i18n';
import { SPORT_LABELS, euros } from '@/lib/money';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type Price = { name: string; start: string; end: string; price_cents: number; sport: string; players: number; minutes: number };

const NAVY = 'bg-[#0E1B2C] text-[#F7F6F1]';
const CTA =
    'inline-flex items-center justify-center rounded-md bg-[#C8E64A] px-6 py-3 text-[15px] font-bold text-[#0E1B2C] transition hover:bg-[#b5d23c] focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:ring-offset-[#F7F6F1] focus-visible:outline-none';
const GHOST =
    'inline-flex items-center justify-center rounded-md border border-[#F7F6F1]/40 px-6 py-3 text-[15px] font-bold text-[#F7F6F1] transition hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:ring-offset-[#F7F6F1] focus-visible:outline-none';

// Photo en deux tailles : le navigateur choisit la plus légère qui suffit à l'écran.
function Photo({
    name,
    alt,
    className = '',
    priority = false,
    sizes = '100vw',
}: {
    name: string;
    alt: string;
    className?: string;
    priority?: boolean;
    sizes?: string;
}) {
    return (
        <img
            src={`/images/${name}-1600.webp`}
            srcSet={`/images/${name}-800.webp 800w, /images/${name}-1600.webp 1600w`}
            sizes={sizes}
            width={1600}
            height={900}
            alt={alt}
            loading={priority ? 'eager' : 'lazy'}
            fetchPriority={priority ? 'high' : 'auto'}
            decoding="async"
            className={className}
        />
    );
}

function Step({ n, title, text }: { n: number; title: string; text: string }) {
    const t = useT();

    return (
        <li className="flex flex-col rounded-2xl border border-[#DAD7CC] bg-white p-6 shadow-sm">
            <span className="flex size-10 items-center justify-center rounded-full bg-[#0E1B2C] text-lg font-extrabold text-[#F7F6F1]" aria-hidden>
                {n}
            </span>
            <h3 className="mt-4 text-[22px] font-bold">{t(title)}</h3>
            <p className="mt-1 text-[#5F6B78]">{t(text)}</p>
        </li>
    );
}

export default function Home({ prices }: { prices: Price[] }) {
    const { auth } = usePage<SharedData>().props;
    const t = useT();
    // Sans tarif en vigueur, le « dès » affiche un tiret plutôt que l'infini.
    const from = prices.length > 0 ? Math.min(...prices.map((p) => p.price_cents)) : null;
    // Tarifs rangés par sport, padel d'abord.
    const groups = prices.reduce<Record<string, Price[]>>((acc, p) => {
        (acc[p.sport] ??= []).push(p);
        return acc;
    }, {});
    const sports = Object.keys(SPORT_LABELS).filter((s) => groups[s]);
    // L'en-tête suit le défilement et rétrécit dès qu'on quitte le haut de la page.
    const [scrolled, setScrolled] = useState(false);
    useEffect(() => {
        const onScroll = () => setScrolled(window.scrollY > 40);
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, []);

    return (
        <>
            <Head title={t('Padel et foot à 5 à Anderlecht')}>
                <meta
                    name="description"
                    content={t(
                        'Six terrains de padel et quatre terrains de foot à 5 couverts à Anderlecht. Réservation en ligne, prix partagé entre joueurs, accès par QR code.',
                    )}
                />
            </Head>
            <div className="min-h-screen bg-[#F7F6F1] text-[#0E1B2C]">
                <a
                    href="#contenu"
                    className="sr-only focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-50 focus:rounded focus:bg-white focus:px-3 focus:py-2"
                >
                    {t('Aller au contenu')}
                </a>

                <header className={cn(NAVY, 'sticky top-0 z-40 motion-safe:transition-shadow', scrolled && 'shadow-lg shadow-black/20')}>
                    <nav
                        aria-label={t('Navigation principale')}
                        className={cn(
                            'mx-auto flex max-w-[1180px] flex-wrap items-center justify-between gap-3 px-4 motion-safe:transition-all md:gap-4 md:px-10',
                            'py-2',
                        )}
                    >
                        <Link href={route('home')} aria-label={t('ArenaBxl, accueil')} className="shrink-0">
                            <img
                                src="/images/logo-fond-sombre.webp"
                                alt="ArenaBxl"
                                width={1200}
                                height={428}
                                className={cn('w-auto motion-safe:transition-all', scrolled ? 'h-9' : 'h-9 md:h-12')}
                            />
                        </Link>
                        <ul className="hidden items-center gap-6 text-sm font-semibold md:flex">
                            <li>
                                <a href="#comment" className="hover:underline">
                                    {t('Comment ça marche')}
                                </a>
                            </li>
                            <li>
                                <a href="#tarifs" className="hover:underline">
                                    {t('Tarifs')}
                                </a>
                            </li>
                            <li>
                                <Link href="/planning" className="hover:underline">
                                    {t('Planning')}
                                </Link>
                            </li>
                            <li>
                                <Link href={route('contact')} className="hover:underline">
                                    {t('Contact')}
                                </Link>
                            </li>
                        </ul>
                        {/* Charte : en-tête marine de 56 à 72 px, avec logo, langue et compte. Un seul bouton mène à la connexion,
                            qui propose aussi l'inscription. Sur mobile, « Réserver » est juste en dessous dans l'accueil. */}
                        <div className="flex flex-wrap items-center justify-end gap-2 md:gap-3">
                            <LanguageSwitcher />
                            {auth.user ? (
                                <Link href="/bookings" className="text-sm font-semibold hover:underline">
                                    {t('Mon espace')}
                                </Link>
                            ) : (
                                <Link
                                    href="/login"
                                    className="rounded-md border border-[#F7F6F1]/40 px-3 py-2 text-sm font-bold whitespace-nowrap transition hover:bg-white/10 md:px-4 md:text-[15px]"
                                >
                                    {/* Sur mobile, un mot tient à côté du logo ; la page de connexion propose aussi l'inscription. */}
                                    <span className="md:hidden">{t('Connexion')}</span>
                                    <span className="hidden md:inline">{t('Connexion / Inscription')}</span>
                                </Link>
                            )}
                            {/* Un seul bouton principal par écran : « Réserver » reste secondaire ici. cn() retire px-6 py-3 de GHOST au profit de px-4 py-2. */}
                            <Link href="/planning" className={cn(GHOST, 'hidden px-4 py-2 md:inline-flex')}>
                                {t('Réserver')}
                            </Link>
                        </div>
                    </nav>
                </header>

                <main id="contenu">
                    <section className={`${NAVY} relative overflow-hidden`}>
                        <Photo name="hero" alt="" priority className="absolute inset-0 h-full w-full object-cover" />
                        <div className="absolute inset-0 bg-gradient-to-r from-[#0E1B2C] via-[#0E1B2C]/85 to-[#0E1B2C]/20" aria-hidden />
                        <div className="relative mx-auto max-w-[1180px] px-4 pt-20 pb-32 md:px-10 md:pt-28 md:pb-40">
                            <div className="max-w-2xl">
                                <p className="font-mono text-xs font-bold tracking-widest text-[#F7F6F1] uppercase">
                                    {t('Padel & foot à 5 · Anderlecht')}
                                </p>
                                <h1 className="mt-3 text-[44px] leading-tight font-bold uppercase">
                                    {t('Le padel et le foot,')}
                                    <br />
                                    <span className="text-[#F7F6F1]">{t('sans attendre.')}</span>
                                </h1>
                                <p className="mt-5 max-w-xl text-lg text-[#F7F6F1]/85">
                                    {t(
                                        'Six terrains de padel et quatre terrains de foot à 5, couverts, à Anderlecht. Réservez en ligne, partagez le prix entre joueurs et entrez avec votre QR code.',
                                    )}
                                </p>
                                <div className="mt-8 flex flex-wrap gap-3">
                                    <Link href="/planning" className={CTA}>
                                        {t('Réserver un terrain')}
                                    </Link>
                                    <a href="#tarifs" className={GHOST}>
                                        {t('Voir les tarifs')}
                                    </a>
                                </div>
                            </div>
                        </div>
                    </section>

                    <section aria-label={t('Le club en chiffres')} className="relative z-10 mx-auto -mt-10 max-w-[1180px] px-4 md:px-10">
                        <dl className="grid gap-3 rounded-2xl bg-white p-6 shadow-lg md:grid-cols-2">
                            {[
                                ['10', 'terrains couverts'],
                                ['24 h', 'annulation gratuite avant le match'],
                                ['9 h – 23 h', 'tous les jours'],
                                [euros(from), 'le créneau, dès'],
                            ].map(([value, label]) => (
                                <div key={label} className="text-center">
                                    <dt className="sr-only">{t(label)}</dt>
                                    <dd className="text-2xl font-extrabold text-[#0E1B2C] md:text-3xl">{t(value)}</dd>
                                    <dd className="text-sm text-[#5F6B78]">{t(label)}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>

                    <section id="comment" className="relative isolate scroll-mt-16 py-20">
                        {/* Même filigrane de raquettes, balles et buts que la connexion. */}
                        <div
                            aria-hidden
                            className="absolute inset-0 -z-10 bg-[url(/images/motif-sport.svg)] bg-[length:640px_640px] bg-repeat opacity-[0.12]"
                        />
                        <div className="mx-auto max-w-[1180px] px-4 md:px-10">
                            <h2 className="text-[22px] font-bold uppercase">{t('Comment ça marche')}</h2>
                            <p className="mt-2 max-w-2xl text-[#5F6B78]">
                                {t('Quatre étapes, du planning au terrain. Le prix se partage entre tous les joueurs.')}
                            </p>
                            <ol className="mt-8 grid gap-4 md:grid-cols-2">
                                <Step
                                    n={1}
                                    title="Choisissez un créneau"
                                    text="Le planning montre les terrains libres en temps réel, sans compte. Les tarifs donnent la durée d’un créneau pour chaque sport."
                                />
                                <Step
                                    n={2}
                                    title="Partagez le prix"
                                    text="Invitez vos partenaires par e-mail : jusqu’à 3 au padel, 9 au foot. Chacun paie sa part en ligne et reçoit sa propre facture."
                                />
                                <Step
                                    n={3}
                                    title="Payez votre part"
                                    text="Le créneau est bloqué 10 minutes pour vous. Annulation remboursée jusqu’à 24 h avant le match."
                                />
                                <Step
                                    n={4}
                                    title="Entrez avec votre QR code"
                                    text="Chaque joueur reçoit son propre QR code. Il ouvre le terrain 15 minutes avant le début : pas de clé, pas d’attente à l’accueil."
                                />
                            </ol>
                        </div>
                    </section>

                    <section id="tarifs" className="scroll-mt-16 bg-[#c8e64a] py-20">
                        <div className="mx-auto max-w-[1180px] px-4 md:px-10">
                            <h2 className="text-[22px] font-bold uppercase">{t('Tarifs')}</h2>
                            <p className="mt-2 max-w-2xl text-[#2A3644]">
                                {t(
                                    'Prix par terrain et par créneau, TVA de 6 % comprise. Le prix se partage entre les joueurs : chacun paie sa part.',
                                )}
                            </p>
                            <div className="mt-8 grid gap-6 md:grid-cols-2">
                                {sports.map((sport) => {
                                    // Joueurs et durée viennent du serveur : la durée du padel suit le réglage du club.
                                    const { players, minutes } = groups[sport][0];

                                    return (
                                        <article key={sport} className="overflow-hidden rounded-2xl bg-white shadow-lg shadow-[#0E1B2C]/10">
                                            <header className="flex flex-wrap items-baseline justify-between gap-2 bg-[#0E1B2C] px-6 py-4 text-[#F7F6F1]">
                                                <h3 className="text-[22px] font-bold uppercase">{t(SPORT_LABELS[sport])}</h3>
                                                <p className="text-sm text-[#F7F6F1]/80">
                                                    {players} {t('joueurs')} · {t(':n minutes', { n: minutes })}
                                                </p>
                                            </header>
                                            <ul className="divide-y divide-[#DAD7CC] px-6">
                                                {groups[sport].map((p) => (
                                                    <li key={p.name} className="flex items-center justify-between gap-4 py-4">
                                                        <div>
                                                            <p className="font-semibold">{t(p.name)}</p>
                                                            <p className="text-sm text-[#5F6B78]">
                                                                {p.start} – {p.end}
                                                            </p>
                                                        </div>
                                                        <div className="text-right">
                                                            <p className="text-2xl font-extrabold">{euros(p.price_cents)}</p>
                                                            <p className="text-sm font-semibold text-[#1D5C7A]">
                                                                {t('soit')} {euros(Math.floor(p.price_cents / p.players))} {t('par joueur')}
                                                            </p>
                                                        </div>
                                                    </li>
                                                ))}
                                            </ul>
                                        </article>
                                    );
                                })}
                            </div>
                            <p className="mt-6 flex items-start gap-3 rounded-xl bg-white/70 p-4 text-[#0E1B2C]">
                                <span>
                                    {t(
                                        'L’organisateur invite ses partenaires. Chacun paie sa part en ligne et reçoit sa facture et son QR code. À 24 h du match, l’organisateur règle les parts encore impayées.',
                                    )}
                                </span>
                            </p>
                        </div>
                    </section>

                    <section className={`${NAVY} relative overflow-hidden py-24 text-center`}>
                        <Photo name="joueurs" alt="" className="absolute inset-0 h-full w-full object-cover" />
                        <div className="absolute inset-0 bg-[#0E1B2C]/75" aria-hidden />
                        <div className="relative">
                            <h2 className="text-[22px] font-bold uppercase">{t('Prêt à jouer ?')}</h2>
                            <p className="mt-3 text-[#F7F6F1]/80">{t('Les créneaux du soir partent vite. Réservez en moins d’une minute.')}</p>
                            <Link href="/planning" className={`${GHOST} mt-6`}>
                                {t('Voir les créneaux libres')}
                            </Link>
                        </div>
                    </section>
                </main>

                <footer className="bg-[#0E1B2C] py-8 text-sm text-[#F7F6F1]/70">
                    {/* Deux lignes centrées : le club, puis ses liens. */}
                    <div className="mx-auto flex max-w-[1180px] flex-col items-center gap-3 px-4 text-center md:px-10">
                        <p>{t('Arena Padel Club · Anderlecht, Bruxelles')}</p>
                        <nav aria-label={t('Liens du pied de page')} className="flex flex-wrap justify-center gap-x-5 gap-y-2">
                            <Link href="/planning" className="hover:underline">
                                {t('Planning')}
                            </Link>
                            <Link href={auth.user ? '/bookings' : '/login'} className="hover:underline">
                                {auth.user ? t('Mes réservations') : t('Connexion')}
                            </Link>
                            <Link href={route('legal.terms')} className="hover:underline">
                                {t('Conditions générales')}
                            </Link>
                            <Link href={route('legal.privacy')} className="hover:underline">
                                {t('Confidentialité')}
                            </Link>
                            <Link href={route('contact')} className="hover:underline">
                                {t('Contact')}
                            </Link>
                        </nav>
                    </div>
                </footer>
            </div>
        </>
    );
}
