# ArenaBxl

Application web de l'Arena Padel Club, un club fictif à Anderlecht.
Le club a six terrains de padel et quatre terrains de foot à 5, tous couverts.
L'application gère la réservation en ligne et au comptoir, le paiement, l'accès au terrain par QR code et la facturation.

Épreuve intégrée, Bachelier en informatique, orientation développement d'applications, ICC Bruxelles, 2025-2026.
Auteur : EL GHALBZOURI Salim.

En ligne : https://arenabxl.onrender.com. Le paiement passe par Stripe en mode test. Aucun argent réel n'est encaissé.

## Versions

| Étiquette | Date | Contenu |
|---|---|---|
| `v0.1.0-alpha` | 29 octobre 2026 | Le chemin principal : trouver un créneau, réserver, payer, entrer |
| `v1.0.0` | 26 novembre 2026 | Version remise avec le rapport écrit. 294 tests |
| `v1.1.0` | 2 décembre 2026 | Foot à 5, e-mails de confirmation et de rappel, corrections après la remise. 360 tests |
| `v1.2.0` | 12 décembre 2026 | Fonctions prévues pour la v1.1 du rapport, Playwright, WCAG 2.1 AA, Larastan. 400 tests |
| `v1.3.0-beta` | 13 décembre 2026 | Inertia 3, Vite 8, lucide-react 1, base de démonstration à 100 utilisateurs. 401 tests |
| `v1.3.1-beta` | 14 décembre 2026 | Tableau de bord et écrans du gérant revus, corrections d'un audit complet du code. 409 tests |

Chaque version est fusionnée dans `main` et porte son étiquette.
Le détail, branche par branche, est dans [ROADMAP.md](ROADMAP.md).

## Ce que fait l'application

### Pour le joueur

- Planning public des terrains, sans donnée personnelle. Le padel se joue en 90 minutes, le foot à 5 en une heure.
- Créneau bloqué 10 minutes le temps de payer. Trois réservations à venir au plus.
- Créneau flash à 20 % de moins quand il commence dans moins de trois heures.
- Paiement sur la page de Stripe. Facture numérotée sans trou, en PDF. Facture électronique UBL pour une entreprise.
- Partage du prix : trois invités au padel, neuf au foot. Les centimes qui ne se divisent pas restent à l'organisateur.
- Carte gardée en garantie. Elle paie les parts impayées 24 h avant le match.
- Places ouvertes aux membres et liste d'attente, pour le padel.
- QR code personnel, valable de 15 minutes avant le créneau jusqu'à sa fin.
- Annulation remboursée jusqu'à 24 h avant, avec note de crédit. Déplacement vers un autre créneau du même sport.
- Demande exceptionnelle pour un imprévu grave, puis recours auprès de l'administrateur.
- E-mails de confirmation, rappel la veille du match, rappel avant la fin d'un avoir. Le joueur choisit ses rappels.
- Double authentification avec codes de secours.
- Interface en français, en néerlandais et en anglais, avec une adresse par langue (`/fr/`, `/nl/`, `/en/`).
- Export de ses données, désactivation du compte, réactivation pendant 30 jours, effacement immédiat.

### Pour le personnel

- Tableau de bord du gérant : chiffres du jour, occupation par terrain et par heure.
- Réservation au comptoir pour un client sans compte, ticket avec QR code.
- Tarifs par heure et par jour de la semaine, horaires, fermeture des terrains.
- Annulation de toute réservation, avoir offert par le club.
- Décision sur les demandes exceptionnelles et sur les contestations de suspension.
- Suivi des absences. Export mensuel des factures et notes de crédit pour le comptable.
- Contestation bancaire reçue de Stripe : réservation gelée, compte signalé. Une même carte sur plusieurs comptes ouvre un signalement.
- Borne d'accès simulée, par caméra ou par saisie du code. Code de secours donné par le gérant.
- Textes des pages, traductions, documents légaux et clés d'API modifiables par l'administrateur.
- Journal des actions sensibles, gardé un an. Double authentification obligatoire.

### Pour les logiciels partenaires

- API REST `/api/v1` avec des jetons Sanctum. Un jeton de joueur expire après 30 jours, un jeton d'appareil après un an.
- `GET /api/v1/availability?date=AAAA-MM-JJ&sport=foot5` donne les créneaux d'un jour. Sans `sport`, c'est le padel.
- Créneaux libres en données ouvertes, au format JSON-LD, sous licence CC BY 4.0.
- La collection Postman est dans `postman/`.

## Technologies

| Partie | Outils |
|---|---|
| Serveur | Laravel 13, PHP 8.4.27 ou plus, Sanctum 4, Stripe |
| Interface | React 19, TypeScript 5.7, Inertia 3, Tailwind CSS 4, Vite 8, lucide-react 1 |
| Base de données | PostgreSQL 16 |
| Tests | PHPUnit 13, Playwright, axe-core pour le contrôle WCAG 2.1 AA |
| Qualité | Larastan niveau 3, Pint, ESLint, Prettier |
| Sécurité | `composer audit`, `npm audit`, gitleaks, Dependabot |
| Mise en ligne | Docker, Render (`render.yaml`) |

La CI GitHub Actions lance le style, l'analyse statique, les tests PHPUnit et les parcours Playwright sur PostgreSQL 16.
Une branche n'est fusionnée que quand tout est vert. Les actions sont fixées par SHA.

## Installation

Prérequis : PHP 8.4.27 ou plus récent, Composer, Node 22, PostgreSQL 16.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
createdb -U postgres padelbxl_app
php artisan migrate --seed
npm run build
php artisan serve
```

Régler `DB_DATABASE`, `DB_USERNAME` et `DB_PASSWORD` dans `.env` avant la migration.
L'application répond sur http://localhost:8000.

Les tâches planifiées tournent dans un second terminal avec `php artisan schedule:work`.
Pour développer, `composer run dev` lance ensemble le serveur, la file d'attente, les journaux et Vite.

Pour la démonstration, une seconde commande ajoute un historique réaliste sur cinq semaines.
Elle passe par les règles de l'application et se lance une fois, sur une base fraîche, après `migrate --seed` :

```bash
php artisan db:seed --class=DemoSeeder
```

## Lancer avec Docker

Prérequis : Docker avec Compose. Le fichier `.env` doit contenir `APP_KEY` et `DB_PASSWORD`.

```bash
docker compose up --build
docker compose exec app php artisan db:seed --force
```

L'application répond sur http://localhost:8080. Le conteneur `scheduler` lance les tâches planifiées.
`docker compose down -v` arrête tout et efface les données.

## Restaurer la base de démonstration

`T14-dump_padelbxl.sql` est le dump de la base de démonstration. Il demande PostgreSQL 16.10 ou plus récent.
Celui de l'archive remise date de la v1.0.0. Celui joint à l'erratum est refait le 13 décembre 2026 sur le schéma actuel :
44 migrations, 100 utilisateurs, 100 réservations, 125 factures.

```bash
createdb padelbxl
psql -d padelbxl -f T14-dump_padelbxl.sql
php artisan migrate
```

Mettre d'abord `DB_DATABASE=padelbxl` dans `.env`. Sur le nouveau dump, `migrate` n'a rien à passer.

Le dump se refait sur une base neuve, par les mêmes services que la démo :

```bash
php artisan migrate
php artisan db:seed --class=VolumeSeeder
pg_dump --no-owner --no-privileges padelbxl > T14-dump_padelbxl.sql
```

## Comptes de démonstration

| Compte | Rôle |
|---|---|
| lucas.martin@example.test | Joueur |
| ines.laurent@example.test | Joueuse |
| thomas.peeters@example.test | Joueur dont l'e-mail n'est pas encore confirmé |
| yassin.benali@example.test | Joueur suspendu |
| marc.dumont@example.test | Gérant, accès à la borne |
| claire.vermeulen@example.test | Administratrice : comptes du personnel et rôles |
| pieter.claes@example.test | Client entreprise (`DemoSeeder`), factures avec numéro de TVA |
| julie.lambert@example.test | Compte désactivé (`DemoSeeder`), réactivable pendant 30 jours |

Mot de passe : `Padeltfeicc2026#`. Réservé à la démonstration en local.
En ligne, Render génère un autre mot de passe. Celui du dépôt y est refusé.

## Tests

Les tests tournent sur une base PostgreSQL nommée `padelbxl_test`.

```bash
php artisan test
vendor/bin/phpstan analyse
```

Les parcours Playwright tournent dans un vrai navigateur, sur une base à part remise à zéro à chaque lancement.
Ils couvrent le choix de la langue, la connexion refusée, la réservation et le paiement, la double authentification,
le comptoir du gérant et le contrôle WCAG 2.1 AA. Le site doit être construit avant.

```bash
createdb padelbxl_e2e
npm run build
npm run test:e2e
```

En local, ils utilisent Microsoft Edge. `PHP_BINARY` désigne le PHP 8.4 à utiliser s'il n'est pas le `php` du système.
Dans la CI, ils tournent avec le Chromium de Playwright.

## Branches

`main` ne reçoit que les versions livrées. `develop` reçoit les branches terminées, par pull request.
Les conventions de branches et de commits sont dans [ROADMAP.md](ROADMAP.md).

## Licence

Le code d'ArenaBxl appartient à son auteur. Une vente à un club dira par écrit ce qui est cédé et ce qui est seulement
concédé en licence. Le projet part du starter kit React de Laravel, publié sous licence MIT. Laravel, Inertia, React
et les autres composants gardent leur propre licence, dont la mention reste dans leurs paquets.
