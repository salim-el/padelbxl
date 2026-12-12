<?php

namespace Tests\Feature\Padel;

use App\Models\Court;
use App\Models\FraudFlag;
use App\Models\User;
use App\Services\AccessService;
use App\Services\AccountStatusService;
use App\Services\BookingService;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $lucas = User::where('email', 'lucas.martin@example.test')->first();
        $service = app(BookingService::class);
        $this->start = Clock::slotStart('2026-10-23', '19:30');
        $booking = $service->confirmPayment($service->hold($lucas, $this->court(2), $this->start), $lucas);
        $this->token = BookingService::passToken($booking->players()->first());
    }

    // Les séquences PostgreSQL ne reviennent pas à 1 entre deux tests : on cherche le terrain par son nom.
    private function court(int $n): Court
    {
        return Court::where('name', "Terrain $n")->firstOrFail();
    }

    public function test_a_partner_suspended_after_the_guarantee_paid_his_place_is_refused_at_the_kiosk(): void
    {
        Notification::fake();
        $lucas = User::where('email', 'lucas.martin@example.test')->first();
        $ines = User::where('email', 'ines.laurent@example.test')->first();
        $service = app(BookingService::class);
        $start = Clock::slotStart('2026-10-23', '21:00');
        $booking = $service->confirmPayment($service->hold($lucas, $this->court(2), $start), $lucas, [], 'card', [$ines->email]);
        // À moins de 24 h, la garantie de Lucas paie la part d'Inès : sa place passe en covered, avec un QR code.
        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));
        $service->chargeUnpaidShares();
        $place = $booking->players()->where('user_id', $ines->id)->sole();
        $this->assertSame('covered', $place->status);

        app(AccountStatusService::class)->suspend($ines, User::where('email', 'marc.dumont@example.test')->first(), 'Comportement violent au club.', 7);

        $this->travelTo($start->subMinutes(10));
        $access = app(AccessService::class);
        $this->assertSame('revoked', $access->validate(BookingService::passToken($place), $this->court(2))['reason']);
        $this->assertSame('granted', $access->validate(BookingService::passToken($booking->players()->where('user_id', $lucas->id)->sole()), $this->court(2))['result']);
    }

    public function test_qr_code_opens_once_then_is_refused(): void
    {
        $this->travelTo($this->start->subMinutes(10));
        $access = app(AccessService::class);
        $this->assertSame('granted', $access->validate($this->token, $this->court(2))['result']);
        $this->assertSame('already_used', $access->validate($this->token, $this->court(2))['reason']);
        $this->assertSame(2, DB::table('access_logs')->count());
        $this->assertSame(1, DB::table('booking_status_histories')->where('to_status', 'used')->count());
    }

    public function test_wrong_court_too_early_and_unknown_are_refused(): void
    {
        $access = app(AccessService::class);
        $this->travelTo($this->start->subMinutes(10));
        $this->assertSame('wrong_court', $access->validate($this->token, $this->court(3))['reason']);
        $this->assertSame('unknown', $access->validate('faux-jeton', $this->court(2))['reason']);
        $this->travelTo($this->start->subMinutes(30));
        $this->assertSame('too_early', $access->validate($this->token, $this->court(2))['reason']);
    }

    public function test_only_staff_can_open_the_kiosk(): void
    {
        // Joueur actif désigné par son e-mail : sans ordre, PostgreSQL peut rendre le compte suspendu, qui est déconnecté au lieu de recevoir 403.
        $this->actingAs(User::where('email', 'lucas.martin@example.test')->first())->get('/kiosk')->assertForbidden();
        $this->actingAs(User::where('role', 'manager')->first())->get('/kiosk')->assertOk();
    }

    public function test_a_player_absent_more_than_three_times_in_three_months_is_flagged_to_the_manager(): void
    {
        Notification::fake();
        $lucas = User::where('email', 'lucas.martin@example.test')->first();
        $ines = User::where('email', 'ines.laurent@example.test')->first();
        $service = app(BookingService::class);
        // Inès réserve trois parties et ne vient à aucune.
        foreach ([['2026-10-22', '18:00'], ['2026-10-22', '19:30'], ['2026-10-23', '18:00']] as [$day, $time]) {
            $service->confirmPayment($service->hold($ines, $this->court(4), Clock::slotStart($day, $time)), $ines);
        }
        // Lucas l'invite à 21 h ; à moins de 24 h, sa garantie paie la place d'Inès, qui reçoit un QR code.
        $shared = $service->confirmPayment($service->hold($lucas, $this->court(2), Clock::slotStart('2026-10-23', '21:00')), $lucas, [], 'card', [$ines->email]);
        // Le client du comptoir n'a pas de QR code : sa partie ne devient jamais manquée.
        $counter = $service->counter(User::where('role', 'manager')->first(), $this->court(5), Clock::slotStart('2026-10-22', '18:00'), 'Client du comptoir', '0470 00 00 00', 'card');
        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));
        $service->chargeUnpaidShares();

        // Trois absences : pas encore de signalement, il faut aller au-delà.
        $this->travelTo(CarbonImmutable::parse('2026-10-23 20:00', Clock::ZONE));
        $this->assertSame(3, $service->markMissed());
        $this->assertSame(0, FraudFlag::where('type', 'no_show')->count());

        // Seul Lucas passe à la borne : la partie est utilisée, mais Inès reste absente.
        $this->travelTo(Clock::slotStart('2026-10-23', '21:00')->subMinutes(10));
        $this->assertSame('granted', app(AccessService::class)->validate(BookingService::passToken($shared->players()->where('user_id', $lucas->id)->sole()), $this->court(2))['result']);
        $this->travelTo(CarbonImmutable::parse('2026-10-23 23:00', Clock::ZONE));
        // La partie de 19 h 30 de Lucas (setUp) devient manquée ; la partie partagée reste utilisée.
        $this->assertSame(1, $service->markMissed());
        $this->assertSame('used', $shared->fresh()->status);
        $this->assertSame('confirmed', $counter->fresh()->status);
        $this->assertSame(4, DB::table('booking_status_histories')->where('to_status', 'missed')->where('reason', 'Aucun passage à la borne pendant le créneau.')->count());

        // Quatre absences pour Inès : un signalement, sans aucune restriction. Une seule pour Lucas : rien.
        $flag = FraudFlag::where('type', 'no_show')->sole();
        $this->assertSame($ines->id, $flag->user_id);
        $this->assertSame('4 absences en trois mois, sans passage à la borne.', $flag->details);
        $this->assertSame('active', $ines->fresh()->status);

        // Un seul signalement par période : relancer la commande n'en crée pas d'autre.
        $this->artisan('bookings:mark-missed')->assertSuccessful();
        $this->assertSame(1, FraudFlag::where('type', 'no_show')->count());
    }
}
