import { defineConfig } from '@playwright/test';

// Tests de bout en bout : un vrai navigateur sur une base à part, remise à zéro à chaque lancement (global-setup).
// Les variables passent avant le .env. Sans clé Stripe, le paiement se confirme sans quitter le site.
Object.assign(process.env, {
    APP_URL: 'http://127.0.0.1:8010',
    DB_DATABASE: 'padelbxl_e2e',
    STRIPE_KEY: '',
    STRIPE_SECRET: '',
    STRIPE_WEBHOOK_SECRET: '',
    MAIL_MAILER: 'log',
    QUEUE_CONNECTION: 'sync',
});

const php = process.env.PHP_BINARY ?? 'php';

export default defineConfig({
    testDir: 'tests/e2e',
    globalSetup: './tests/e2e/global-setup.ts',
    // Le serveur intégré de PHP ne traite qu'une requête à la fois.
    workers: 1,
    use: {
        baseURL: process.env.APP_URL,
        // Edge est installé avec Windows : aucun navigateur à télécharger. La CI tourne sous Linux, avec le Chromium de Playwright.
        channel: process.env.CI ? undefined : 'msedge',
        locale: 'fr-BE',
        timezoneId: 'Europe/Brussels',
        trace: 'retain-on-failure',
    },
    webServer: {
        // Pas « artisan serve » : il relance PHP sans DB_DATABASE, donc sur la base du .env.
        command: `"${php}" -S 127.0.0.1:8010 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`,
        cwd: 'public',
        // Un fichier statique : le serveur démarre avant global-setup, la base est encore vide.
        url: `${process.env.APP_URL}/robots.txt`,
        reuseExistingServer: false,
    },
});
