<?php

namespace Tests\Feature\Padel;

use App\Exceptions\BookingException;
use App\Models\Court;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\User;
use App\Services\BookingService;
use App\Services\Clock;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $lucas;

    private User $marc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));
        $this->lucas = User::where('email', 'lucas.martin@example.test')->first();
        $this->marc = User::where('email', 'marc.dumont@example.test')->first();
    }

    public function test_only_staff_can_open_the_dashboard(): void
    {
        $this->actingAs($this->lucas)->get('/admin')->assertForbidden();
        $this->actingAs($this->marc)->get('/admin')->assertOk();
        // La règle vient d'un seul endroit : la Gate « manage-club ».
        $this->assertFalse($this->lucas->can('manage-club'));
        $this->assertTrue($this->marc->can('manage-club'));
    }

    public function test_dashboard_counts_todays_bookings_and_revenue(): void
    {
        $service = app(BookingService::class);
        $service->confirmPayment($service->hold($this->lucas, Court::where('name', 'Terrain 1')->first(), Clock::slotStart('2026-10-23', '18:00')), $this->lucas);

        $this->actingAs($this->marc)->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->component('admin/dashboard')
            ->where('stats.bookings_today', 1)
            ->where('stats.revenue_today_cents', 4800)
            ->has('today', 1)
            ->where('today.0.player', 'Lucas Martin')
            ->missing('users'));
        // La page Clients ne liste que les joueurs ; le personnel a sa propre page.
        $this->actingAs($this->marc)->get('/admin/clients')->assertInertia(fn (Assert $page) => $page
            ->component('admin/clients')
            ->has('users.data', 4));
        $this->actingAs($this->lucas)->get('/admin/clients')->assertForbidden();
    }

    public function test_a_booking_for_another_day_appears_in_the_latest_bookings(): void
    {
        $service = app(BookingService::class);
        $service->confirmPayment($service->hold($this->lucas, Court::where('name', 'Terrain 1')->first(), Clock::slotStart('2026-10-25', '18:00')), $this->lucas);

        // Jouée dans deux jours : absente des réservations du jour, en tête des dernières réservations.
        $this->actingAs($this->marc)->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->has('today', 0)
            ->has('latest', 1)
            ->where('latest.0.player', 'Lucas Martin')
            ->where('latest.0.day', '2026-10-25')
            ->where('latest.0.played', '25/10 18:00 – 19:30'));
    }

    public function test_the_month_calendar_lists_the_bookings_of_the_requested_month_only(): void
    {
        $service = app(BookingService::class);
        $court = Court::where('name', 'Terrain 1')->first();
        $service->confirmPayment($service->hold($this->lucas, $court, Clock::slotStart('2026-10-25', '18:00')), $this->lucas);
        $service->confirmPayment($service->hold($this->lucas, $court, Clock::slotStart('2026-11-02', '18:00')), $this->lucas);

        // Vue Mois du tableau de bord : tous terrains, seulement le mois demandé.
        $this->actingAs($this->marc)->getJson('/admin/bookings/month?month=2026-10')->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.day', '2026-10-25')
            ->assertJsonPath('0.time', '18:00')
            ->assertJsonPath('0.court', 'Terrain 1')
            ->assertJsonPath('0.player', 'Lucas Martin');
        $this->actingAs($this->marc)->getJson('/admin/bookings/month?month=2026-13')->assertSessionHasErrors('month');
        $this->actingAs($this->lucas)->getJson('/admin/bookings/month?month=2026-10')->assertForbidden();
    }

    public function test_the_dashboard_shows_the_occupancy_of_each_court_and_hour_this_month(): void
    {
        $service = app(BookingService::class);
        $ines = User::where('email', 'ines.laurent@example.test')->first();
        [$court1, $court2] = [Court::where('name', 'Terrain 1')->first(), Court::where('name', 'Terrain 2')->first()];
        $book = fn (User $u, Court $c, string $date, string $time) => $service->confirmPayment($service->hold($u, $c, Clock::slotStart($date, $time)), $u);

        $this->travelTo(CarbonImmutable::parse('2026-10-01 07:00', Clock::ZONE));
        $book($this->lucas, $court1, '2026-10-01', '18:00');
        $this->travelTo(CarbonImmutable::parse('2026-10-02 07:00', Clock::ZONE));
        $book($this->lucas, $court1, '2026-10-02', '18:00');
        $book($ines, $court2, '2026-10-02', '18:00');
        $service->cancelByClub($book($ines, $court1, '2026-10-02', '19:30'), $this->marc, 'Terrain inondé après l’orage.');

        // Deux jours écoulés : pris les deux jours fait 100 %, pris un seul jour 50 %, annulé ne compte pas.
        $rate = fn (array $grid, string $court, string $time) => collect(collect($grid)->firstWhere('court', $court)['slots'])->firstWhere('time', $time)['rate'];
        $this->actingAs($this->marc)->get('/admin')->assertInertia(fn (Assert $page) => $page
            ->where('stats.cancellations_month', 1)
            // Trois parties jouées sur 7 et 30 jours de 110 créneaux (6 × 9 au padel, 4 × 14 au foot).
            ->where('stats.occupancy_7d', 0.4)
            ->where('stats.occupancy_30d', 0.1)
            ->where('occupancy_grid', fn ($grid) => $rate($grid->all(), 'Terrain 1', '18:00') === 100
                && $rate($grid->all(), 'Terrain 2', '18:00') === 50
                && $rate($grid->all(), 'Terrain 1', '19:30') === 0));
    }

    public function test_the_manager_downloads_the_invoices_and_credit_notes_of_a_month_for_the_accountant(): void
    {
        $service = app(BookingService::class);
        $ines = User::where('email', 'ines.laurent@example.test')->first();
        $court1 = Court::where('name', 'Terrain 1')->first();
        $book = fn (User $u, string $date, string $time) => $service->confirmPayment($service->hold($u, $court1, Clock::slotStart($date, $time)), $u);

        // Un nom qui commence par = deviendrait une formule dans Excel. La facture émise ne change plus : le nom vient du compte.
        $this->lucas->update(['name' => '=1+1']);
        $this->travelTo(CarbonImmutable::parse('2026-10-02 07:00', Clock::ZONE));
        $book($this->lucas, '2026-10-02', '18:00');
        $service->cancelByClub($book($ines, '2026-10-02', '19:30'), $this->marc, 'Terrain inondé après l’orage.');
        // Une facture de novembre n'a rien à faire dans l'export d'octobre.
        $this->travelTo(CarbonImmutable::parse('2026-11-02 07:00', Clock::ZONE));
        $book($this->lucas, '2026-11-02', '18:00');
        [$lucasInvoice, $inesInvoice] = Invoice::orderBy('id')->limit(2)->get()->all();
        $note = CreditNote::sole();

        $this->actingAs($this->lucas)->get('/admin/accounting-export?month=2026-10')->assertForbidden();
        $this->actingAs($this->marc)->get('/admin/accounting-export?month=2026-13')->assertSessionHasErrors('month');
        $response = $this->actingAs($this->marc)->get('/admin/accounting-export?month=2026-10')->assertOk()
            ->assertDownload('export-comptable-2026-10.csv');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $csv);
        $rows = array_map(fn (string $line) => str_getcsv($line, ';'), explode("\n", trim(substr($csv, 3))));
        $money = fn (int $cents) => number_format($cents / 100, 2, ',', '');
        $this->assertCount(4, $rows);
        $this->assertSame(['Facture', $lucasInvoice->number, '02/10/2026', "'=1+1", '', '', '',
            $money($lucasInvoice->net_cents), $money($lucasInvoice->vat_cents), $money($lucasInvoice->total_cents)], $rows[1]);
        $this->assertSame($inesInvoice->number, $rows[2][1]);
        // La note de crédit renvoie à sa facture et compte en négatif.
        $this->assertSame(['Note de crédit', $note->number, '02/10/2026', $inesInvoice->customer_name, '', '', $inesInvoice->number,
            $money(-$note->net_cents), $money(-$note->vat_cents), $money(-$note->total_cents)], $rows[3]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'staff', 'event' => 'accounting-exported', 'causer_id' => $this->marc->id]);
    }

    public function test_a_suspended_player_can_no_longer_book(): void
    {
        $this->actingAs($this->marc)->post("/admin/users/{$this->lucas->id}/suspend", ['reason' => 'Trois absences sans prévenir ce mois-ci.', 'days' => 7])->assertRedirect();
        $this->assertSame('suspended', $this->lucas->refresh()->status);

        $this->expectException(BookingException::class);
        app(BookingService::class)->hold($this->lucas, Court::where('name', 'Terrain 1')->first(), Clock::slotStart('2026-10-23', '18:00'));
    }

    public function test_a_player_suspended_during_the_hold_cannot_pay(): void
    {
        $service = app(BookingService::class);
        $booking = $service->hold($this->lucas, Court::where('name', 'Terrain 1')->first(), Clock::slotStart('2026-10-23', '18:00'));
        $this->actingAs($this->marc)->post("/admin/users/{$this->lucas->id}/suspend", ['reason' => 'Trois absences sans prévenir ce mois-ci.', 'days' => 7]);

        $this->expectException(BookingException::class);
        $service->confirmPayment($booking, $this->lucas->refresh());
    }

    public function test_a_suspended_player_is_logged_out_on_the_next_request(): void
    {
        $this->actingAs($this->marc)->post("/admin/users/{$this->lucas->id}/suspend", ['reason' => 'Trois absences sans prévenir ce mois-ci.', 'days' => 7]);

        $this->actingAs($this->lucas->refresh())->get('/bookings')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_accounts_can_be_searched_by_name_or_email(): void
    {
        $this->actingAs($this->marc)->get('/admin/clients?q=peeters')->assertInertia(fn (Assert $page) => $page
            ->where('search', 'peeters')
            ->has('users.data', 1)
            ->where('users.data.0.email', 'thomas.peeters@example.test'));
    }

    public function test_account_search_suggests_matching_names_and_emails(): void
    {
        $this->actingAs($this->marc)->getJson('/admin/clients/suggest?q=thomas')
            ->assertOk()
            ->assertJsonFragment(['Thomas Peeters'])
            ->assertJsonFragment(['thomas.peeters@example.test']);
        $this->actingAs($this->marc)->getJson('/admin/clients/suggest?q=')->assertOk()->assertExactJson([]);
        $this->actingAs($this->lucas)->getJson('/admin/clients/suggest?q=thomas')->assertForbidden();
    }

    public function test_a_suspended_player_can_be_reactivated(): void
    {
        $yassin = User::where('email', 'yassin.benali@example.test')->first();
        $this->actingAs($this->marc)->post("/admin/users/{$yassin->id}/reactivate")->assertRedirect();
        $this->assertSame('active', $yassin->refresh()->status);
    }

    public function test_staff_accounts_cannot_be_suspended_and_players_cannot_suspend(): void
    {
        $this->actingAs($this->marc)->post("/admin/users/{$this->marc->id}/suspend")->assertForbidden();
        $this->actingAs($this->lucas)->post("/admin/users/{$this->lucas->id}/suspend", ['reason' => 'Trois absences sans prévenir ce mois-ci.', 'days' => 7])->assertForbidden();
        $this->assertSame('active', $this->marc->refresh()->status);
    }
}
