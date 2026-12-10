import LanguageSwitcher from '@/components/language-switcher';
import { useT } from '@/lib/i18n';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

// Formulaire sur fond crème, photo du terrain à droite (en bandeau sur mobile).
export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    const t = useT();

    return (
        <div className="grid min-h-svh bg-[#F7F6F1] text-[#0E1B2C] lg:grid-cols-2">
            <aside className="relative h-48 overflow-hidden bg-[#0E1B2C] lg:sticky lg:top-0 lg:order-2 lg:h-svh">
                <img
                    src="/images/connexion-1000.webp"
                    srcSet="/images/connexion-500.webp 500w, /images/connexion-1000.webp 1000w"
                    sizes="(min-width: 1024px) 50vw, 100vw"
                    alt=""
                    className="absolute inset-0 h-full w-full object-cover"
                />
                <div className="absolute inset-0 bg-gradient-to-t from-[#0E1B2C] via-[#0E1B2C]/40 to-transparent" aria-hidden />
                <div className="absolute bottom-0 p-6 text-[#F7F6F1] lg:p-12">
                    <p className="font-mono text-xs font-bold tracking-widest text-[#F7F6F1] uppercase">{t('Arena Padel Club · Anderlecht')}</p>
                    <p className="mt-2 text-2xl leading-tight font-extrabold uppercase lg:text-4xl">
                        {t('Le padel,')}
                        <br />
                        <span className="text-[#F7F6F1]">{t('sans attendre.')}</span>
                    </p>
                </div>
            </aside>

            <main className="relative flex flex-col items-center justify-center p-6 md:p-10">
                <LanguageSwitcher className="absolute top-4 right-4" />
                <div className="w-full max-w-sm">
                    <div className="flex flex-col gap-8">
                        <div className="flex flex-col items-center gap-4">
                            <Link href={route('home')} aria-label={t('ArenaBxl, retour à l’accueil')}>
                                <img src="/images/logo-fond-clair.webp" alt="ArenaBxl" width={1200} height={428} className="h-[114px] w-auto" />
                            </Link>
                            <div className="space-y-2 text-center">
                                <h1 className="text-[34px] font-bold uppercase">{title && t(title)}</h1>
                                <p className="text-center text-sm text-[#5F6B78]">{description && t(description)}</p>
                            </div>
                        </div>
                        {children}
                    </div>
                    <Link
                        href={route('home')}
                        className="mt-8 flex items-center justify-center gap-1.5 text-sm font-semibold text-[#1D5C7A] hover:underline"
                    >
                        <ArrowLeft className="size-4" aria-hidden /> {t('Retour à l’accueil')}
                    </Link>
                    <nav aria-label={t('Liens du pied de page')} className="mt-4 flex flex-wrap justify-center gap-4 text-xs text-[#5F6B78]">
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
            </main>
        </div>
    );
}
