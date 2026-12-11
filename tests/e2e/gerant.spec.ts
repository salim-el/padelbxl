import { expect, test } from '@playwright/test';
import { createHmac } from 'node:crypto';

// Mot de passe de démonstration du seeder (DatabaseSeeder::DEMO_PASSWORD), déjà public.
const DEMO_PASSWORD = 'Padeltfeicc2026#';

/** Code à six chiffres d'une application d'authentification (TOTP, RFC 6238) pour la clé affichée à l'écran. */
function totp(secret: string): string {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const bits = [...secret.replace(/[\s=]/g, '').toUpperCase()].map((c) => alphabet.indexOf(c).toString(2).padStart(5, '0')).join('');
    const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30_000)));
    const hmac = createHmac('sha1', key).update(counter).digest();
    const offset = hmac[hmac.length - 1] & 0xf;
    return String((hmac.readUInt32BE(offset) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}

test('le gérant active sa double authentification puis encaisse une réservation au comptoir', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Adresse e-mail').fill('marc.dumont@example.test');
    await page.getByLabel('Mot de passe', { exact: true }).fill(DEMO_PASSWORD);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.getByRole('button', { name: 'J’ai compris' }).click();

    // Le personnel n'entre nulle part sans second facteur.
    await expect(page).toHaveURL(/\/settings\/two-factor$/);
    const secret = (await page.locator('code').first().textContent()) ?? '';
    await page.getByLabel('Code à six chiffres').fill(totp(secret));
    await page.getByRole('button', { name: 'Activer' }).click();
    await expect(page.getByText('Activée. Le code vous est demandé à chaque connexion.')).toBeVisible();

    const tomorrow = new Date(Date.now() + 86_400_000).toLocaleDateString('sv-SE', { timeZone: 'Europe/Brussels' });
    await page.goto('/admin/counter');
    await page.getByLabel('Date').fill(tomorrow);
    await page.getByLabel('Nom du client').fill('Client du comptoir');
    await page.getByLabel('E-mail ou téléphone').fill('0470 12 34 56');
    await page.getByRole('button', { name: 'Encaisser et confirmer' }).click();

    await expect(page).toHaveURL(/\/admin\/counter\/[0-9a-f-]{36}$/);
    await expect(page.getByRole('heading', { name: 'Ticket du client' })).toBeVisible();
    await expect(page.getByText('Client du comptoir').first()).toBeVisible();
});
