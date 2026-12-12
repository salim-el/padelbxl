import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';

const LANGUES = [
    ['fr', 'FR', 'Français'],
    ['nl', 'NL', 'Nederlands'],
    ['en', 'EN', 'English'],
] as const;

// Choix de la langue : gardé dans la session, et dans le compte quand le joueur est connecté.
export default function LanguageSwitcher({ className = '' }: { className?: string }) {
    const { locale } = usePage<SharedData>().props;

    // Liste déroulante du navigateur : le clavier et les lecteurs d'écran la connaissent déjà.
    // Sa flèche native prend trop de place : elle est remplacée par une petite flèche dessinée.
    // Sa couleur suit le fond de l'en-tête, marine ou crème selon l'écran.
    return (
        <span className={cn('relative inline-flex items-center', className)}>
            <select
                aria-label="Langue · Taal · Language"
                value={locale}
                onChange={(e) => router.post(route('locale.update'), { locale: e.target.value }, { preserveScroll: true })}
                className="cursor-pointer appearance-none rounded-md border border-current/30 bg-transparent py-0.5 pr-5 pl-1.5 text-xs font-semibold text-inherit focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:ring-offset-2 focus-visible:outline-none"
            >
                {LANGUES.map(([code, court, nom]) => (
                    <option key={code} value={code} lang={code} title={nom} className="bg-white text-[#0E1B2C]">
                        {court}
                    </option>
                ))}
            </select>
            <ChevronDown className="pointer-events-none absolute right-1 size-3" aria-hidden />
        </span>
    );
}
