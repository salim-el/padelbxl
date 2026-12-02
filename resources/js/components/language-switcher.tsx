import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { Languages } from 'lucide-react';

const LANGUES = [
    ['fr', 'FR', 'Français'],
    ['nl', 'NL', 'Nederlands'],
    ['en', 'EN', 'English'],
] as const;

// Choix de la langue : gardé dans la session, et dans le compte quand le joueur est connecté.
export default function LanguageSwitcher({ className = '' }: { className?: string }) {
    const { locale } = usePage<SharedData>().props;

    return (
        <div role="group" aria-label="Langue · Taal · Language" className={`flex items-center gap-1 text-xs font-semibold ${className}`}>
            {/* Icône masquée sur téléphone : l'en-tête doit tenir sur une ligne. */}
            <Languages className="hidden size-5 sm:block" aria-hidden />
            {LANGUES.map(([code, court, nom]) => (
                <button
                    key={code}
                    type="button"
                    lang={code}
                    title={nom}
                    aria-label={nom}
                    aria-pressed={locale === code}
                    onClick={() => router.post(route('locale.update'), { locale: code }, { preserveScroll: true })}
                    className={`rounded px-2 py-1 transition focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:ring-offset-[#F7F6F1] focus-visible:outline-none ${
                        locale === code ? 'bg-[#17304A] text-[#F7F6F1]' : 'opacity-70 hover:opacity-100'
                    }`}
                >
                    {court}
                </button>
            ))}
        </div>
    );
}
