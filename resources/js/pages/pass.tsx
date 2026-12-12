import LanguageSwitcher from '@/components/language-switcher';
import { useT } from '@/lib/i18n';
import { Head, Link } from '@inertiajs/react';

type Props = { court: string; date: string; time: string; window: string | null; qr: string | null; used: boolean };

// F18 et F25 : QR code personnel d'un joueur sans compte. Pas de connexion : le lien signé suffit.
export default function Pass({ court, date, time, window, qr, used }: Props) {
    const t = useT();

    return (
        <main className="relative flex min-h-screen flex-col items-center justify-center gap-4 bg-[#F7F6F1] p-6 text-center text-[#0E1B2C]">
            <LanguageSwitcher className="absolute top-4 right-4" />
            <Head title={t('Mon QR code')}>
                <meta name="robots" content="noindex" />
            </Head>
            <p className="font-mono text-xs font-bold tracking-widest text-[#4E6600] uppercase">Arena Padel Club</p>
            <h1 className="text-[34px] font-bold">
                {court} · {date} · {time}
            </h1>
            {qr ? (
                <>
                    <img src={qr} alt={t('QR code d’accès au terrain')} className="size-64 rounded-lg border bg-white p-2" />
                    {window && <p className="text-sm">{t('Valable de :window, à présenter à la borne.', { window })}</p>}
                    {used && <p className="text-sm font-semibold">{t('Ce QR code a déjà été utilisé.')}</p>}
                </>
            ) : (
                <p role="alert" className="rounded-lg bg-[#FCE6E8] p-4 text-[#9E2833]">
                    {t('Cette réservation est annulée : ce QR code ne donne plus accès au terrain.')}
                </p>
            )}
            <nav aria-label={t('Liens du pied de page')} className="mt-6 flex flex-wrap justify-center gap-4 text-sm text-[#1D5C7A]">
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
        </main>
    );
}
