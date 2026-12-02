<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;

class PruneUnverifiedAccounts extends Command
{
    protected $signature = 'accounts:prune-unverified';

    protected $description = 'Supprime les comptes joueurs jamais confirmés après sept jours (rapport, 8.17)';

    public function handle(): int
    {
        // Un e-mail changé repasse en « non confirmé » : un compte qui a déjà réservé, payé ou été invité n'est jamais supprimé.
        $count = 0;
        User::withTrashed()->where('role', 'player')->whereNull('email_verified_at')
            ->where('created_at', '<=', now()->subDays(7))->where('updated_at', '<=', now()->subDays(7))
            ->whereNotExists(fn (Builder $q) => $q->from('bookings')->whereColumn('bookings.organizer_id', 'users.id'))
            ->whereNotExists(fn (Builder $q) => $q->from('booking_players')->whereColumn('booking_players.user_id', 'users.id'))
            ->whereNotExists(fn (Builder $q) => $q->from('payments')->whereColumn('payments.payer_id', 'users.id'))
            ->whereNotExists(fn (Builder $q) => $q->from('store_credits')->whereColumn('store_credits.user_id', 'users.id'))
            ->each(function (User $user) use (&$count) {
                $user->forceDelete();
                $count++;
            });
        $this->info("$count compte(s) non confirmé(s) supprimé(s).");

        return self::SUCCESS;
    }
}
