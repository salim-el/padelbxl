import { execFileSync } from 'node:child_process';

const php = process.env.PHP_BINARY ?? 'php';

/** Base neuve avant chaque lancement : les terrains, les tarifs et les comptes du seeder. */
export default function globalSetup() {
    const database = execFileSync(php, ['artisan', 'config:show', 'database.connections.pgsql.database'], { encoding: 'utf8' });
    // migrate:fresh efface tout : jamais sur une autre base que celle des tests de bout en bout.
    if (!database.includes('padelbxl_e2e')) {
        throw new Error(`Base inattendue pour les tests de bout en bout : ${database.trim()}`);
    }
    execFileSync(php, ['artisan', 'migrate:fresh', '--seed', '--force'], { stdio: 'inherit' });
}
