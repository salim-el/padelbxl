<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use Illuminate\Console\Command;

class MarkMissed extends Command
{
    protected $signature = 'bookings:mark-missed';

    protected $description = 'Passe en manquées les parties finies sans passage à la borne et signale les absences répétées (F31)';

    public function handle(BookingService $bookings): int
    {
        $this->info($bookings->markMissed() . ' réservation(s) manquée(s).');

        return self::SUCCESS;
    }
}
