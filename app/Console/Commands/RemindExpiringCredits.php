<?php

namespace App\Console\Commands;

use App\Services\StoreCreditService;
use Illuminate\Console\Command;

class RemindExpiringCredits extends Command
{
    protected $signature = 'credits:remind-expiring';

    protected $description = 'Prévient le joueur 30 jours avant la fin d’un avoir pas encore épuisé (F15)';

    public function handle(StoreCreditService $credits): int
    {
        $this->info($credits->remindExpiring() . ' rappel(s) envoyé(s).');

        return self::SUCCESS;
    }
}
