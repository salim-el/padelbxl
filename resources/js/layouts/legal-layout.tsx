import LanguageSwitcher from '@/components/language-switcher';
import { useT } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, LayoutDashboard } from 'lucide-react';
import { type ReactNode } from 'react';

/** Coordonnées du club, reprises du .env (CLUB_*). Une valeur absente vaut null. */
export type Club = {
    name: string | null;
    vat: string | null;
    street: string | null;
    postcode: string | null;
    city: string | null;
    email?: string | null;
};

export type Section = { title: string; lines: (string | false)[] };

// Pages publiques : lisibles sans compte, depuis la case « conditions » du paiement ou le pied de page.
// La page de contact réutilise le même cadre, avec un formulaire à la place des sections.
// Chaque texte porte sa propre date de version : les conditions générales changent sans la politique de confidentialité.
export default function LegalLayout({
    title,
    version,
    sections = [],
    wide = false,
    children,
}: {
    title: string;
    version?: string;
    sections?: Section[];
    // La page de contact pose deux colonnes : elle a besoin de plus de place qu'un texte à lire.
    wide?: boolean;
    children?: ReactNode;
}) {
    const t = useT();
    const { auth } = usePage<SharedData>().props;
    const width = wide ? 'max-w-7xl' : 'max-w-3xl';
    // L'espace du membre : le gérant revient à la gestion du club, le joueur au planning.
    const space = ['manager', 'admin'].includes(String(auth.user?.role)) ? '/admin' : '/planning';

    return (
        <>
            <Head title={title} />
            {/* Colonne flexible : sur une page courte, le pied de page reste collé en bas de l'écran. */}
            <div className="flex min-h-screen flex-col bg-[#F7F6F1] text-[#0E1B2C]">
                <header className="bg-[#0E1B2C] text-[#F7F6F1]">
                    <nav
                        aria-label={t('Navigation principale')}
                        className={`mx-auto flex w-full ${width} items-center justify-between gap-4 px-4 py-2 md:px-10`}
                    >
                        {/* -ml-1.5 : l'image du logo a 6 px de vide à gauche ; le dessin s'aligne ainsi sur le titre de la page. */}
                        <Link href={route('home')} aria-label={t('ArenaBxl, accueil')} className="-ml-1.5">
                            <img src="/images/logo-fond-sombre.webp" alt="ArenaBxl" width={1200} height={428} className="h-12 w-auto" />
                        </Link>
                        <div className="flex flex-wrap items-center justify-end gap-2 md:gap-4">
                            {auth.user && (
                                <Link
                                    href={space}
                                    className="inline-flex items-center gap-2 rounded-full bg-[#c8e64a] px-4 py-1.5 text-sm font-semibold text-[#0E1B2C] transition hover:bg-[#b8d93a] focus-visible:ring-2 focus-visible:ring-[#c8e64a] focus-visible:outline-none"
                                >
                                    <LayoutDashboard className="size-4" aria-hidden /> {t('Retour à mon espace')}
                                </Link>
                            )}
                            <Link
                                href={route('home')}
                                className="group inline-flex items-center gap-2 rounded-full border border-[#F7F6F1]/40 px-4 py-1.5 text-sm font-semibold transition hover:border-[#c8e64a] hover:bg-[#c8e64a] hover:text-[#0E1B2C] focus-visible:ring-2 focus-visible:ring-[#c8e64a] focus-visible:outline-none"
                            >
                                <ArrowLeft className="size-4 transition-transform group-hover:-translate-x-0.5" aria-hidden />{' '}
                                {t('Retour à l’accueil')}
                            </Link>
                            <LanguageSwitcher />
                        </div>
                    </nav>
                </header>
                <main id="contenu" className={`mx-auto w-full flex-1 ${width} px-4 py-12 md:px-10`}>
                    <h1 className="text-[34px] font-bold uppercase">{title}</h1>
                    {version && <p className="mt-2 text-sm text-[#5F6B78]">{t('Version du :date', { date: version })}</p>}
                    {sections.map((s) => (
                        <section key={s.title} className="mt-8">
                            <h2 className="text-[22px] font-bold">{s.title}</h2>
                            <ul className="mt-3 list-disc space-y-2 pl-5">
                                {s.lines.filter(Boolean).map((line) => (
                                    <li key={line as string}>{line}</li>
                                ))}
                            </ul>
                        </section>
                    ))}
                    {children}
                </main>
                <footer className="bg-[#0E1B2C] py-8 text-sm text-[#F7F6F1]/70">
                    <nav
                        aria-label={t('Liens du pied de page')}
                        className={`mx-auto flex w-full ${width} flex-wrap justify-center gap-x-5 gap-y-2 px-4 md:px-10`}
                    >
                        <Link href={route('home')} className="hover:underline">
                            {t('Accueil')}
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
                </footer>
            </div>
        </>
    );
}

/** « Rue du Padel 1, 1070 Anderlecht », ou null si le club n'a pas renseigné son adresse. */
export function clubAddress(club: Club): string | null {
    return club.street && club.postcode && club.city ? `${club.street}, ${club.postcode} ${club.city}` : null;
}
