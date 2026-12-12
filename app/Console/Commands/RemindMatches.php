<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use Illuminate\Console\Command;

class RemindMatches extends Command
{
    protected $signature = 'bookings:remind-matches';

    protected $description = 'Entre 25 h et 24 h avant le match, rappelle la partie aux joueurs';

    public function handle(BookingService $bookings): int
    {
        $this->info($bookings->remindMatches() . ' rappel(s) envoyé(s).');

        return self::SUCCESS;
    }
}
