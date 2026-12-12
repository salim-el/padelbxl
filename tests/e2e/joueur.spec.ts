import { expect, test } from '@playwright/test';

// Mot de passe de démonstration du seeder (DatabaseSeeder::DEMO_PASSWORD), déjà public.
const DEMO_PASSWORD = 'Padeltfeicc2026#';

test('le joueur réserve un terrain, paie et retrouve sa réservation avec sa facture', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Adresse e-mail').fill('lucas.martin@example.test');
    await page.getByLabel('Mot de passe', { exact: true }).fill(DEMO_PASSWORD);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
    // Le bandeau d'information sur les cookies couvre le bas de l'écran, comme pour un vrai joueur.
    await page.getByRole('button', { name: 'J’ai compris' }).click();

    // Demain : aucun créneau n'est encore passé, quelle que soit l'heure du lancement.
    const tomorrow = new Date(Date.now() + 86_400_000).toLocaleDateString('sv-SE', { timeZone: 'Europe/Brussels' });
    await page.goto(`/planning?sport=padel&date=${tomorrow}`);
    await page.locator('table tbody button').first().click();

    await expect(page).toHaveURL(/\/bookings\/[0-9a-f-]{36}\/checkout$/);
    await page.getByLabel('J’accepte les conditions générales et la règle d’annulation de 24 heures.').check();
    await page.getByRole('button', { name: /^Payer/ }).click();

    await expect(page).toHaveURL(/\/bookings\/[0-9a-f-]{36}$/);
    await expect(page.getByText(/^Facture /).first()).toBeVisible();

    const booking = page.url();
    await page.goto('/bookings');
    await expect(page.locator(`a[href="${new URL(booking).pathname}"]`).first()).toBeVisible();
});
