import { Head } from '@inertiajs/react';

// x-default de Google : le visiteur dont la langue est inconnue choisit la sienne.
// Chaque langue est écrite dans sa propre langue, pour être reconnue sans savoir lire les autres.
const LANGUAGES = [
    { code: 'fr', label: 'Français' },
    { code: 'nl', label: 'Nederlands' },
    { code: 'en', label: 'English' },
];

// Page seule, centrée à l'écran : aucun menu, le visiteur n'a encore qu'un choix à faire.
export default function Language() {
    return (
        <>
            <Head title="Langue · Taal · Language" />
            <main id="contenu" className="flex min-h-screen flex-col items-center justify-center bg-[#F7F6F1] px-4 py-12 text-center text-[#0E1B2C]">
                <img src="/images/logo-fond-clair.webp" alt="ArenaBxl" width={1200} height={428} className="h-20 w-auto" />
                <h1 className="mt-8 text-[34px] font-bold uppercase">Langue · Taal · Language</h1>
                <ul className="mt-8 flex w-full max-w-xs flex-col gap-4">
                    {LANGUAGES.map((l) => (
                        <li key={l.code}>
                            {/* Vrai lien, pas Link : la page se recharge et tous ses liens passent dans la langue choisie. */}
                            <a
                                href={route('home', { locale: l.code })}
                                lang={l.code}
                                hrefLang={l.code}
                                className="block rounded-full bg-[#c8e64a] px-6 py-3 font-semibold text-[#0E1B2C] hover:underline focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                            >
                                {l.label}
                            </a>
                        </li>
                    ))}
                </ul>
            </main>
        </>
    );
}
