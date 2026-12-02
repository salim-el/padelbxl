import { FlashMessages } from '@/components/flash-messages';
import LanguageSwitcher from '@/components/language-switcher';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';

type Mode = 'login' | 'register';

// Chaque page a sa photo : le padel à la connexion, le foot à 5 à l'inscription.
const BLADES: Record<Mode, { src: string; srcSet: string; title: string; text: string; cta: string; href: string }> = {
    login: {
        src: '/images/connexion-1000.webp',
        srcSet: '/images/connexion-500.webp 500w, /images/connexion-1000.webp 1000w',
        title: 'Pas encore de compte ?',
        text: 'Créez-le en une minute pour réserver un terrain et partager le prix.',
        cta: 'Créer un compte',
        href: '/register',
    },
    register: {
        // shortcut: photo de padel en attendant une photo de foot à 5 (foot-500 et foot-1000.webp).
        src: '/images/joueurs-800.webp',
        srcSet: '/images/joueurs-800.webp 800w, /images/joueurs-1600.webp 1600w',
        title: 'Déjà membre ?',
        text: 'Connectez-vous pour retrouver vos réservations et vos QR codes.',
        cta: 'Se connecter',
        href: '/login',
    },
};

/**
 * Connexion et inscription : une carte en deux volets. La lame photo, coupée en biais, est à droite à la connexion
 * et à gauche à l'inscription ; son bouton mène à l'autre page. Les autres écrans d'authentification gardent leur cadre.
 */
export default function AuthBladeLayout({
    mode,
    title,
    description,
    children,
}: {
    mode: Mode;
    title: string;
    description: string;
    children: React.ReactNode;
}) {
    const t = useT();
    const blade = BLADES[mode];
    const register = mode === 'register';

    // La lame glisse d'un côté de la carte à l'autre (View Transitions du navigateur). Sans cette API, ou si le
    // visiteur demande moins d'animations, la page change simplement.
    const swap = (e: React.MouseEvent) => {
        const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (!('startViewTransition' in document) || calm || e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault();
        document.startViewTransition(() => new Promise<void>((done) => router.visit(blade.href, { onFinish: () => done() })));
    };

    return (
        <div className="relative isolate flex min-h-svh flex-col overflow-x-clip bg-[#F7F6F1] text-[#0E1B2C] md:bg-[#0E1B2C]">
            {/* Sur PC, le fond reprend la photo de la lame, floutée et voilée de marine : la carte flotte dessus. */}
            <img
                src={blade.src}
                alt=""
                aria-hidden
                className="absolute inset-0 -z-10 hidden h-full w-full scale-110 object-cover opacity-60 blur-2xl md:block"
            />
            <div className="absolute inset-0 -z-10 hidden bg-[#0E1B2C]/60 md:block" aria-hidden />
            <main className="flex flex-1 items-center justify-center px-4 py-6 md:px-10 md:py-10">
                <div
                    className={cn(
                        'grid w-full max-w-[1100px] overflow-hidden rounded-2xl border border-[#DAD7CC] bg-white shadow-xl [view-transition-name:auth-card] md:min-h-[880px] md:border-white/20 md:bg-white/90 md:shadow-2xl md:shadow-black/40 md:backdrop-blur-xl',
                        register ? 'md:grid-cols-[46%_minmax(0,1fr)]' : 'md:grid-cols-[minmax(0,1fr)_46%]',
                    )}
                >
                    <section
                        className={cn(
                            'relative flex flex-col justify-center p-6 [view-transition-name:auth-form] md:px-12 md:py-8',
                            register && 'md:order-2',
                        )}
                    >
                        {/* Langue dans le coin du formulaire : la page n'a plus de barre en haut. */}
                        <LanguageSwitcher className="absolute top-4 right-4 text-[#0E1B2C]" />
                        <h1 className="text-[34px] leading-tight font-bold uppercase">{t(title)}</h1>
                        <p className="mt-2 text-sm text-[#5F6B78]">{t(description)}</p>
                        <div className="mt-6">
                            {/* Trop d'essais de connexion ou page expirée : le message du serveur s'affiche ici. */}
                            <FlashMessages />
                            {children}
                        </div>
                    </section>

                    <aside
                        className={cn(
                            'relative order-first min-h-80 overflow-hidden bg-[#0E1B2C] text-[#F7F6F1] [view-transition-name:auth-blade] md:min-h-0',
                            register
                                ? 'md:order-1 md:[clip-path:polygon(0_0,100%_0,86%_100%,0_100%)]'
                                : 'md:order-2 md:[clip-path:polygon(14%_0,100%_0,100%_100%,0_100%)]',
                        )}
                    >
                        <img
                            src={blade.src}
                            srcSet={blade.srcSet}
                            sizes="(min-width: 768px) 500px, 100vw"
                            alt=""
                            className="absolute inset-0 h-full w-full object-cover"
                        />
                        <div className="absolute inset-0 bg-gradient-to-t from-[#0E1B2C] via-[#0E1B2C]/45 to-[#0E1B2C]/30" aria-hidden />
                        {/* Logo en haut de la lame, sur la photo assombrie : la version « fond sombre » y reste nette. */}
                        <Link
                            href={route('home')}
                            aria-label={t('ArenaBxl, retour à l’accueil')}
                            className={cn('absolute top-6 left-6 z-10', register ? 'md:left-10' : 'md:left-[18%]')}
                        >
                            <img src="/images/logo-fond-sombre.webp" alt="ArenaBxl" width={1200} height={428} className="h-12 w-auto md:h-16" />
                        </Link>
                        <div className={cn('relative flex h-full flex-col justify-end gap-3 p-6 md:p-10', register ? 'md:pr-[18%]' : 'md:pl-[18%]')}>
                            <p className="font-mono text-xs font-bold tracking-widest uppercase">{t('Arena Padel Club · Anderlecht')}</p>
                            <p className="text-2xl font-extrabold uppercase md:text-3xl">{t(blade.title).replace(' ?', ' ?')}</p>
                            <p className="max-w-xs text-sm text-[#F7F6F1]/85">{t(blade.text)}</p>
                            <Link
                                href={blade.href}
                                onClick={swap}
                                className="mt-2 inline-flex w-fit rounded-md border border-[#F7F6F1]/60 px-4 py-2 text-[15px] font-bold transition hover:bg-[#F7F6F1] hover:text-[#0E1B2C]"
                            >
                                {t(blade.cta)}
                            </Link>
                        </div>
                    </aside>
                </div>
            </main>

            <nav
                aria-label={t('Liens du pied de page')}
                className="flex flex-wrap justify-center gap-4 pb-6 text-xs text-[#5F6B78] md:text-[#F7F6F1]/75"
            >
                <Link href="/" className="hover:underline">
                    {t('Accueil')}
                </Link>
                <Link href="/conditions-generales" className="hover:underline">
                    {t('Conditions générales')}
                </Link>
                <Link href="/confidentialite" className="hover:underline">
                    {t('Confidentialité')}
                </Link>
                <Link href="/contact" className="hover:underline">
                    {t('Contact')}
                </Link>
            </nav>
        </div>
    );
}
