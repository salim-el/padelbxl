<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use Illuminate\Console\Command;

class RemindUnpaidShares extends Command
{
    protected $signature = 'bookings:remind-unpaid-shares';

    protected $description = 'À 48 h du match, rappelle aux invités que leur part n’est pas encore payée';

    public function handle(BookingService $bookings): int
    {
        $this->info($bookings->remindUnpaidShares() . ' rappel(s) envoyé(s).');

        return self::SUCCESS;
    }
}
