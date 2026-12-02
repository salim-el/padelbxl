import en from '@/i18n/en';
import nl from '@/i18n/nl';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

const DICTIONARIES: Record<string, Record<string, string>> = { en, nl };

// Les textes sont écrits en français dans le code ; le dictionnaire de la langue choisie fournit la traduction.
export function useT() {
    const { locale } = usePage<SharedData>().props;
    const dictionary = DICTIONARIES[locale] ?? {};

    // Les variables s'écrivent :nom dans le texte, par exemple t('Payer :amount', { amount: '48,00 €' }).
    return (text: string, variables: Record<string, string | number> = {}) =>
        Object.entries(variables).reduce((s, [name, value]) => s.replaceAll(`:${name}`, String(value)), dictionary[text] ?? text);
}
