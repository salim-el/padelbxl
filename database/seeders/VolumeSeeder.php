<?php

namespace Database\Seeders;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\Court;
use App\Models\User;
use App\Services\AccessService;
use App\Services\BookingService;
use App\Services\Clock;
use Illuminate\Support\Facades\Hash;

/**
 * Base du dump T14 : la démo, puis assez de joueurs et de parties pour 100 lignes par table quand la table s'y prête.
 * Mêmes services et même horloge que DemoSeeder : factures, QR codes et passages à la borne restent ceux de l'application.
 *
 * php artisan db:seed --class=VolumeSeeder, sur une base fraîche.
 */
class VolumeSeeder extends DemoSeeder
{
    public const USERS = 100;

    public const BOOKINGS = 100;

    // Un peu plus que nécessaire : un créneau déjà pris par la démo est sauté.
    private const CANDIDATES = 80;

    private const FIRST_NAMES = ['Emma', 'Louis', 'Olivia', 'Arthur', 'Louise', 'Noah', 'Alice', 'Jules', 'Mila', 'Adam', 'Elena', 'Victor', 'Lina', 'Gabriel', 'Zoé', 'Liam', 'Sofia', 'Hugo', 'Anna', 'Matteo'];

    private const LAST_NAMES = ['Dupont', 'Jacobs', 'Lemaire', 'Willems', 'Renard', 'Maes', 'Simon', 'Goossens', 'Leclercq', 'Hermans', 'Mertens', 'Dubois'];

    /** @var list<User> */
    private array $volume = [];

    protected function schedule(): void
    {
        parent::schedule();

        $this->at(-28, '10:30', function () {
            $password = Hash::make(config('app.demo_password') ?: DatabaseSeeder::DEMO_PASSWORD);
            for ($i = 0; User::withTrashed()->count() < self::USERS; $i++) {
                $name = self::FIRST_NAMES[$i % 20] . ' ' . self::LAST_NAMES[intdiv($i, 20) % 12];
                $user = User::create(['name' => $name, 'email' => sprintf('joueur%03d@example.test', $i + 1), 'password' => $password]);
                $user->forceFill(['email_verified_at' => now(), 'locale' => $i % 3 === 0 ? 'nl' : 'fr'])->save();
                DatabaseSeeder::acceptLegalDocuments($user);
                $this->volume[] = $user;
            }
        });

        $slots = Clock::slots('padel');
        for ($i = 0; $i < self::CANDIDATES; $i++) {
            // Du 25e jour passé au 13e à venir, sur les six terrains de padel. Réservé deux jours avant, après l'inscription des joueurs.
            $day = -25 + intdiv($i * 39, self::CANDIDATES);
            $time = $slots[($i * 5) % count($slots)];
            $key = "v$i";
            $this->at($day - 2, sprintf('08:%02d', $i % 60), function () use ($i, $time, $key) {
                if (Booking::count() >= self::BOOKINGS) {
                    return;
                }
                $user = $this->volume[$i % count($this->volume)];
                $court = Court::where('name', 'Terrain ' . (1 + $i % 6))->firstOrFail();
                try {
                    $hold = app(BookingService::class)->hold($user, $court, Clock::slotStart(now(Clock::ZONE)->addDays(2)->toDateString(), $time));
                } catch (BookingException) {
                    return;
                }
                $this->bookingsByKey[$key] = app(BookingService::class)->confirmPayment($hold, $user, [], 'card');
                $this->users[$key] = $user;
            });
            if ($day < 0) {
                // Passage à la borne au début de la partie.
                $this->at($day, $time, function () use ($key) {
                    if (isset($this->bookingsByKey[$key])) {
                        $booking = $this->bookingsByKey[$key];
                        $player = $booking->players()->where('user_id', $this->users[$key]->id)->firstOrFail();
                        app(AccessService::class)->validate(BookingService::passToken($player), $booking->court);
                    }
                });
            }
        }
    }
}
