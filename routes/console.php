<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('bookings:expire-holds')->everyMinute();
Schedule::command('bookings:charge-unpaid-shares')->everyFiveMinutes();
// F10 : rappel à 48 h d'une part encore impayée, une seule fois par invité.
Schedule::command('bookings:remind-unpaid-shares')->everyFifteenMinutes();
// F31 : partie finie sans passage à la borne, puis signalement des absences répétées.
Schedule::command('bookings:mark-missed')->everyFifteenMinutes();
// F16 : rappel du match la veille, avant la fin de l'annulation gratuite.
Schedule::command('bookings:remind-matches')->everyFifteenMinutes();
Schedule::command('accounts:anonymize')->dailyAt('03:00');
// Un compte jamais confirmé est supprimé après sept jours.
Schedule::command('accounts:prune-unverified')->dailyAt('03:05');
// Les passages à la borne ne sont gardés que trois mois (T18).
Schedule::command('access-logs:prune')->dailyAt('03:15');
// Le journal des actions sensibles n'est gardé qu'un an (minimisation RGPD).
// --force : en production, la commande attendrait une confirmation que personne ne donne.
Schedule::command('activitylog:clean --force')->dailyAt('03:30');
// F28 : à la fin de la durée, le compte suspendu redevient actif.
Schedule::command('accounts:lift-suspensions')->everyFifteenMinutes();
// F15 : 30 jours avant la fin d'un avoir, un seul rappel au joueur, en matinée.
Schedule::command('credits:remind-expiring')->dailyAt('09:00');
