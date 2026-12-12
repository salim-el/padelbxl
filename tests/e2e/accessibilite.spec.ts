import AxeBuilder from '@axe-core/playwright';
import { expect, test, type Page } from '@playwright/test';

// Mot de passe de démonstration du seeder (DatabaseSeeder::DEMO_PASSWORD), déjà public.
const DEMO_PASSWORD = 'Padeltfeicc2026#';

// Les règles automatiques de WCAG 2.1 niveaux A et AA. Le reste se vérifie à la main (clavier, lecteur d'écran).
async function expectAccessible(page: Page, path: string) {
    await page.goto(path);
    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const summary = violations.map((v) => `${v.id} (${v.nodes.length}) : ${v.nodes[0].target.join(' ')}`);
    expect(summary, `${path}`).toEqual([]);
}

const tomorrow = () => new Date(Date.now() + 86_400_000).toLocaleDateString('sv-SE', { timeZone: 'Europe/Brussels' });

test('les pages publiques respectent WCAG 2.1 AA', async ({ page }) => {
    for (const path of ['/', '/login', '/register', '/forgot-password', `/planning?sport=padel&date=${tomorrow()}`]) {
        await expectAccessible(page, path);
    }
});

test('les pages du joueur respectent WCAG 2.1 AA', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Adresse e-mail').fill('lucas.martin@example.test');
    await page.getByLabel('Mot de passe', { exact: true }).fill(DEMO_PASSWORD);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);

    for (const path of ['/bookings', '/settings/profile', `/planning?sport=padel&date=${tomorrow()}`]) {
        await expectAccessible(page, path);
    }
});
