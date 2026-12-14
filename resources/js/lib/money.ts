export const euros = (cents: number | null | undefined) =>
    cents == null ? '–' : (cents / 100).toLocaleString('fr-BE', { style: 'currency', currency: 'EUR' });

export const STATUS_LABELS: Record<string, string> = {
    pending_payment: 'En attente de paiement',
    expired: 'Expirée',
    confirmed: 'Confirmée',
    used: 'Utilisée',
    missed: 'Manquée',
    cancelled_refunded: 'Annulée et remboursée',
    cancelled_unrefunded: 'Annulée sans remboursement',
    frozen: 'Gelée',
};

// État de la part d'un joueur quand le prix est partagé.
export const SHARE_LABELS: Record<string, string> = {
    invited: 'Part à payer',
    paid: 'Part réglée',
    covered: 'Réglée par l’organisateur',
};

// Sports du club (Court::SPORTS), traduits à l'affichage.
export const SPORT_LABELS: Record<string, string> = { padel: 'Padel', foot5: 'Foot à 5' };

// Majuscule au premier mot seulement, comme le veut le français (« Dimanche 25 octobre »).
export const ucfirst = (s: string) => s.charAt(0).toUpperCase() + s.slice(1);

const MONTHS: Record<string, string> = {
    janvier: 'janv.',
    février: 'févr.',
    mars: 'mars',
    avril: 'avr.',
    mai: 'mai',
    juin: 'juin',
    juillet: 'juil.',
    août: 'août',
    septembre: 'sept.',
    octobre: 'oct.',
    novembre: 'nov.',
    décembre: 'déc.',
};
// En néerlandais et en anglais, les trois premières lettres du mois suffisent (okt, Oct).
export const shortMonth = (m: string | undefined) => (m ? (MONTHS[m] ?? m.slice(0, 3)) : '');

// Demandes exceptionnelles : état vu par le joueur et par le gérant.
export const DISPUTE_LABELS: Record<string, string> = {
    received: 'Reçue',
    in_review: 'En examen',
    accepted_full: 'Acceptée',
    accepted_partial: 'Acceptée en partie',
    accepted_credit: 'Acceptée en avoir',
    rejected: 'Refusée',
};

export const ROLES: Record<string, string> = { player: 'Joueur', manager: 'Gérant', admin: 'Administrateur' };

// Niveau de jeu : l'échelle de 1 à 7 reste en base (rapport, dictionnaire de données), l'écran parle en catégories.
export const LEVELS = [
    { name: 'Débutant', games: 'moins de 15 parties jouées', min: 1, max: 2 },
    { name: 'Expérimenté', games: 'de 15 à 50 parties jouées', min: 3, max: 5 },
    { name: 'Expert', games: 'plus de 50 parties jouées', min: 6, max: 7 },
];
export const levelOf = (n: number) => LEVELS.findIndex((l) => n <= l.max);
export const levelRange = (min: number, max: number, t: (s: string) => string) =>
    levelOf(min) === levelOf(max) ? t(LEVELS[levelOf(min)].name) : `${t(LEVELS[levelOf(min)].name)} – ${t(LEVELS[levelOf(max)].name)}`;
