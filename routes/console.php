<?php

use Illuminate\Support\Facades\Schedule;

// Render endort le serveur la nuit : une tâche fixée à une minute précise ne partirait presque jamais.
// Les tâches de nettoyage repassent donc tous les quarts d'heure ; elles ne font rien quand le travail est déjà fait.
Schedule::command('bookings:expire-holds')->everyMinute();
Schedule::command('bookings:charge-unpaid-shares')->everyFiveMinutes();
// F10 : rappel à 48 h d'une part encore impayée, une seule fois par invité.
Schedule::command('bookings:remind-unpaid-shares')->everyFifteenMinutes();
// F31 : partie finie sans passage à la borne, puis signalement des absences répétées.
Schedule::command('bookings:mark-missed')->everyFifteenMinutes();
// F16 : rappel du match la veille, avant la fin de l'annulation gratuite.
Schedule::command('bookings:remind-matches')->everyFifteenMinutes();
Schedule::command('accounts:anonymize')->everyFifteenMinutes();
// Un compte jamais confirmé est supprimé après sept jours.
Schedule::command('accounts:prune-unverified')->everyFifteenMinutes();
// Les passages à la borne ne sont gardés que trois mois (T18).
Schedule::command('access-logs:prune')->everyFifteenMinutes();
// Le journal des actions sensibles n'est gardé qu'un an (minimisation RGPD).
// --force : en production, la commande attendrait une confirmation que personne ne donne.
Schedule::command('activitylog:clean --force')->everyFifteenMinutes();
// F28 : à la fin de la durée, le compte suspendu redevient actif.
Schedule::command('accounts:lift-suspensions')->everyFifteenMinutes();
// F15 : 30 jours avant la fin d'un avoir, un seul rappel au joueur, en journée.
Schedule::command('credits:remind-expiring')->everyFifteenMinutes()->between('9:00', '20:00');
