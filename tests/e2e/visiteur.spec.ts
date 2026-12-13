import { expect, test } from '@playwright/test';

test('le visiteur choisit sa langue et arrive sur l’accueil à son adresse', async ({ page }) => {
    await page.goto('/');
    await page.getByRole('link', { name: 'Nederlands' }).click();

    await expect(page).toHaveURL(/\/nl\/?$/);
    await expect(page.locator('html')).toHaveAttribute('lang', 'nl');
    await expect(page).toHaveTitle(/Padel en minivoetbal in Anderlecht/);
});

test('une connexion refusée ne dit pas si le compte existe', async ({ page }) => {
    for (const email of ['lucas.martin@example.test', 'personne@example.test']) {
        await page.goto('/login');
        await page.getByLabel('Adresse e-mail').fill(email);
        await page.getByLabel('Mot de passe', { exact: true }).fill('pas-le-bon-mot-de-passe');
        await page.getByRole('button', { name: 'Se connecter' }).click();

        await expect(page.getByText('Adresse e-mail ou mot de passe incorrect.')).toBeVisible();
    }
});

// La CI met les routes en cache comme la production : une page publique qui ne survit pas au cache tombe ici.
test('le visiteur ouvre les conditions générales et la politique de confidentialité', async ({ page }) => {
    for (const path of ['/fr/conditions-generales', '/fr/confidentialite']) {
        const response = await page.goto(path);
        expect(response?.status(), path).toBe(200);
    }
});
