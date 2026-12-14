import { type ClassValue, clsx } from 'clsx';
import { twMerge } from 'tailwind-merge';

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

// Date du jour à Bruxelles (AAAA-MM-JJ) : toISOString donnerait encore la veille entre minuit et 1 h.
export const brusselsToday = () => new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Brussels' });
