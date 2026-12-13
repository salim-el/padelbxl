import LegalLayout from '@/layouts/legal-layout';

// x-default de Google : le visiteur dont la langue est inconnue choisit la sienne.
// Chaque langue est écrite dans sa propre langue, pour être reconnue sans savoir lire les autres.
const LANGUAGES = [
    { code: 'fr', label: 'Français' },
    { code: 'nl', label: 'Nederlands' },
    { code: 'en', label: 'English' },
];

export default function Language() {
    return (
        <LegalLayout title="Langue · Taal · Language">
            <ul className="mt-8 flex max-w-xs flex-col gap-4">
                {LANGUAGES.map((l) => (
                    <li key={l.code}>
                        {/* Vrai lien, pas Link : la page se recharge et tous ses liens passent dans la langue choisie. */}
                        <a
                            href={route('home', { locale: l.code })}
                            lang={l.code}
                            hrefLang={l.code}
                            className="block rounded-full bg-[#c8e64a] px-6 py-3 text-center font-semibold text-[#0E1B2C] hover:underline focus-visible:ring-2 focus-visible:ring-[#1D5C7A] focus-visible:outline-none"
                        >
                            {l.label}
                        </a>
                    </li>
                ))}
            </ul>
        </LegalLayout>
    );
}
