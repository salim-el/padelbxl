<?php

namespace Database\Seeders;

use App\Exceptions\BookingException;
use App\Models\AccountStatusHistory;
use App\Models\Court;
use App\Models\Product;
use App\Models\User;
use App\Services\AccessService;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\StoreCreditService;
use Illuminate\Support\Facades\Hash;

/**
 * Base du dump T14 : la démo, puis assez de joueurs et de parties pour 100 lignes par table métier.
 * Les listes de référence (terrains, tarifs, produits, textes légaux) gardent leur taille réelle.
 * Mêmes services et même horloge que DemoSeeder : factures, QR codes et passages à la borne restent ceux de l'application.
 *
 * php artisan db:seed --class=VolumeSeeder, sur une base fraîche.
 */
class VolumeSeeder extends DemoSeeder
{
    public const USERS = 100;

    // Parties gardées par les joueurs ajoutés : un créneau déjà pris est sauté.
    public const KEPT = 100;

    // Parties annulées plus de 24 h avant : remboursement et note de crédit.
    public const CANCELLED = 100;

    // Parties ouvertes à venir, complètes, avec quatre joueurs sur la liste d'attente.
    private const OPEN_MATCHES = 25;

    private const WAITING = 4;

    // Comptes fermés par leur titulaire puis rouverts dans les 30 jours.
    private const REOPENED = 50;

    // Geste du club à l'ouverture de la saison, en centimes.
    private const WELCOME_CREDIT = 500;

    private const FIRST_NAMES = ['Emma', 'Louis', 'Olivia', 'Arthur', 'Louise', 'Noah', 'Alice', 'Jules', 'Mila', 'Adam', 'Elena', 'Victor', 'Lina', 'Gabriel', 'Zoé', 'Liam', 'Sofia', 'Hugo', 'Anna', 'Matteo'];

    private const LAST_NAMES = ['Dupont', 'Jacobs', 'Lemaire', 'Willems', 'Renard', 'Maes', 'Simon', 'Goossens', 'Leclercq', 'Hermans', 'Mertens', 'Dubois'];

    /** @var list<User> */
    private array $volume = [];

    private int $kept = 0;

    private int $cancelled = 0;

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

        $this->reopenAccounts();

        // Avoir de bienvenue offert par le gérant (AdminController::grantCredit). Il se déduit au premier paiement.
        $this->at(-27, '07:30', function () {
            foreach ($this->volume as $user) {
                app(StoreCreditService::class)->grant($user, self::WELCOME_CREDIT, 'goodwill');
                activity('staff')->performedOn($user)->causedBy($this->users['marc'])->event('credit-granted')
                    ->withProperties(['cents' => self::WELCOME_CREDIT, 'reason' => 'Avoir de bienvenue, saison 2026-2027'])->log('Avoir offert');
            }
        });

        $this->bookAndCancel();
        $this->openMatches();
        $this->apiTokens();
    }

    /** Fermés le jour de l'inscription, rouverts le lendemain par le lien reçu (ProfileController, AccountReactivationController). */
    private function reopenAccounts(): void
    {
        for ($i = 0; $i < self::REOPENED; $i++) {
            $this->at(-28, sprintf('%02d:%02d', 14 + intdiv($i, 12), ($i % 12) * 5), function () use ($i) {
                $user = $this->volume[$i];
                AccountStatusHistory::create(['user_id' => $user->id, 'from_status' => $user->status, 'to_status' => 'deactivated', 'reason' => 'Désactivé par son titulaire.']);
                $user->forceFill(['status' => 'deactivated'])->save();
                $user->tokens()->delete();
                $user->delete();
            });
            $this->at(-27, sprintf('06:%02d', $i), function () use ($i) {
                $user = $this->volume[$i];
                $user->restore();
                AccountStatusHistory::create(['user_id' => $user->id, 'from_status' => 'deactivated', 'to_status' => 'active', 'reason' => 'Réactivé par son titulaire.']);
                $user->forceFill(['status' => 'active'])->save();
                activity('account')->performedOn($user)->causedBy($user)->event('account-reactivated-by-owner')->log('Compte réactivé par son titulaire');
            });
        }
    }

    /**
     * Du 25e jour passé au 13e à venir, sur les six terrains de padel, réservé deux jours avant.
     * Une partie sur deux est gardée, avec du matériel, l'autre est annulée le soir même, plus de 24 h avant.
     */
    private function bookAndCancel(): void
    {
        $slots = Clock::slots('padel');
        $candidates = (int) ((self::KEPT + self::CANCELLED) * 1.2);
        for ($i = 0; $i < $candidates; $i++) {
            $day = -25 + intdiv($i * 39, $candidates);
            $time = $slots[($i * 5) % count($slots)];
            $key = "v$i";
            $keep = $i % 2 === 0;
            if (isset($this->planned[(1 + $i % 6) . "|$day|$time"])) {
                continue;
            }
            $this->at($day - 2, sprintf('%02d:%02d', 8 + intdiv($i % 120, 60), $i % 60), function () use ($i, $time, $key, $keep) {
                if ($keep ? $this->kept >= self::KEPT : $this->cancelled >= self::CANCELLED) {
                    return;
                }
                $user = $this->volume[$i % count($this->volume)];
                $court = Court::where('name', 'Terrain ' . (1 + $i % 6))->firstOrFail();
                // Les balles se vendent et quittent le stock (40 tubes) : surtout des raquettes, louées pour la partie.
                $balls = $i % 10 === 0;
                $items = $keep ? [Product::where('name', $balls ? 'Tube de 3 balles neuves' : 'Location de raquette')->value('id') => $balls ? 1 : 1 + $i % 3] : [];
                try {
                    $hold = app(BookingService::class)->hold($user, $court, Clock::slotStart(now(Clock::ZONE)->addDays(2)->toDateString(), $time));
                } catch (BookingException) {
                    return;
                }
                $this->bookingsByKey[$key] = app(BookingService::class)->confirmPayment($hold, $user, $items, 'card');
                $this->users[$key] = $user;
                $keep ? $this->kept++ : $this->cancelled++;
            });
            if (! $keep) {
                $this->at($day - 2, sprintf('20:%02d', $i % 60), function () use ($key) {
                    if (isset($this->bookingsByKey[$key])) {
                        app(BookingService::class)->cancel($this->bookingsByKey[$key], $this->users[$key]);
                    }
                });
            } elseif ($day < 0) {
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

    /** Parties ouvertes à venir : la place libre est prise, puis d'autres membres attendent qu'une place se libère. */
    private function openMatches(): void
    {
        $slots = Clock::slots('padel');
        for ($m = 0; $m < self::OPEN_MATCHES; $m++) {
            $this->at(-1, sprintf('09:%02d', $m), function () use ($m, $slots) {
                $n = count($this->volume);
                $organizer = $this->volume[($m * 7 + 3) % $n];
                $court = Court::where('name', 'Terrain ' . (1 + $m % 6))->firstOrFail();
                // Derniers créneaux du soir, du 3e au 11e jour.
                [$day, $time] = [3 + intdiv($m, 3), $slots[count($slots) - 1 - $m % 3]];
                if (isset($this->planned[(1 + $m % 6) . "|$day|$time"])) {
                    return;
                }
                $start = Clock::slotStart(now(Clock::ZONE)->addDays($day)->toDateString(), $time);
                try {
                    $hold = app(BookingService::class)->hold($organizer, $court, $start);
                } catch (BookingException) {
                    return;
                }
                $booking = app(BookingService::class)->confirmPayment($hold, $organizer, [], 'card', [], 1);
                app(BookingService::class)->joinOpenMatch($booking, $this->volume[($m * 7 + 4) % $n]);
                for ($w = 0; $w < self::WAITING; $w++) {
                    app(BookingService::class)->joinWaitlist($booking, $this->volume[($m * 7 + 5 + $w) % $n]);
                }
            });
        }
    }

    /** Connexion à l'API depuis l'application mobile (TokenController) ; un joueur sur quatre a aussi une tablette. */
    private function apiTokens(): void
    {
        $this->at(-1, '21:00', function () {
            // Comptes de démonstration seulement : sur une base en ligne, un vrai inscrit ne reçoit pas de jeton.
            $players = User::where('role', 'player')->where('status', 'active')->whereNotNull('email_verified_at')
                ->where('email', 'like', '%@example.test')->orderBy('id')->get();
            foreach ($players as $i => $user) {
                foreach ($i % 4 === 0 ? ['Application mobile', 'Tablette'] : ['Application mobile'] as $device) {
                    $token = $user->createToken($device, ['bookings'], now()->addDays(30));
                    activity('api')->causedBy($user)->performedOn($token->accessToken)->event('token-created')->log('Jeton API créé');
                }
            }
        });
    }
}
