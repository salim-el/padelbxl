<?php

namespace Tests\Feature\Padel;

use App\Exceptions\BookingException;
use App\Models\AccessPass;
use App\Models\Booking;
use App\Models\Court;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Notifications\MatchMoved;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\InvoicePdf;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** F14 : l'organisateur déplace sa réservation jusqu'à 24 h avant ; la différence de prix est payée ou remboursée. */
class MoveBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $lucas;

    private BookingService $bookings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $this->lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $this->bookings = app(BookingService::class);
    }

    private function court(int $n): Court
    {
        return Court::where('name', "Terrain $n")->firstOrFail();
    }

    /** Heures pleines à 19 h 30 (48 €), heures creuses à 10 h 30 (33,60 €). */
    private function book(string $time, array $guests = []): Booking
    {
        return $this->bookings->confirmPayment($this->bookings->hold($this->lucas, $this->court(1), Clock::slotStart('2026-10-23', $time)), $this->lucas, [], 'card', $guests);
    }

    public function test_the_same_booking_moves_and_its_qr_code_follows_the_new_slot(): void
    {
        $booking = $this->book('19:30');
        $to = Clock::slotStart('2026-10-24', '19:30');

        $moved = $this->bookings->move($booking, $this->lucas, $this->court(2), $to);

        $this->assertSame([$booking->id, $this->court(2)->id, 4800], [$moved->id, $moved->court_id, $moved->price_cents]);
        $this->assertTrue($moved->starts_at->equalTo($to));
        $pass = AccessPass::where('booking_player_id', $moved->players()->sole()->id)->sole();
        $this->assertTrue($pass->valid_from->equalTo($to->subMinutes(15)));
        // Même prix : ni paiement ni remboursement de plus.
        $this->assertSame(1, Payment::where('booking_id', $booking->id)->count());
        $this->assertSame(0, CreditNote::count());
        $this->assertStringContainsString('Déplacée depuis Terrain 1', DB::table('booking_status_histories')->where('booking_id', $booking->id)->latest('id')->value('reason'));
        // L'ancien créneau est libre pour un autre joueur.
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $this->assertSame('pending_payment', $this->bookings->hold($ines, $this->court(1), Clock::slotStart('2026-10-23', '19:30'))->status);
    }

    public function test_a_cheaper_slot_refunds_the_difference_with_a_credit_note(): void
    {
        $booking = $this->book('19:30');

        $this->bookings->move($booking, $this->lucas, $this->court(1), Clock::slotStart('2026-10-23', '10:30'));

        $this->assertSame(1440, CreditNote::sole()->total_cents);
        $this->assertSame('partially_refunded', Payment::where('booking_id', $booking->id)->sole()->status);
        $this->assertSame(3360, $booking->fresh()->players()->sole()->share_cents);
    }

    public function test_a_cheaper_move_credit_note_carries_only_the_court_vat(): void
    {
        // 48 € de terrain à 6 % et deux raquettes à 4 € à 21 % sur la même facture.
        $racket = \App\Models\Product::where('name', 'like', '%raquette%')->firstOrFail();
        $booking = $this->bookings->confirmPayment($this->bookings->hold($this->lucas, $this->court(1), Clock::slotStart('2026-10-23', '19:30')), $this->lucas, [$racket->id => 2]);

        $this->bookings->move($booking, $this->lucas, $this->court(1), Clock::slotStart('2026-10-23', '10:30'));

        // Seul le terrain baisse de 14,40 € : la note porte la TVA du terrain, pas un mélange des deux taux.
        $note = CreditNote::sole();
        $this->assertSame([1440, 1358, 82], [$note->total_cents, $note->net_cents, $note->vat_cents]);

        // Le PDF montre ce qui est rendu, pas les lignes ni la TVA de toute la facture, et il n'annule pas la facture.
        $html = app(InvoicePdf::class)->html($note->invoice()->firstOrFail(), $note);
        $this->assertStringContainsString('TVA 6 % sur 13,58 €', $html);
        $this->assertStringNotContainsString('21 %', $html);
        $this->assertStringContainsString('rectifie en partie', $html);
    }

    public function test_a_dearer_slot_charges_the_difference_on_a_new_invoice(): void
    {
        $booking = $this->book('10:30');

        $this->bookings->move($booking, $this->lucas, $this->court(1), Clock::slotStart('2026-10-23', '19:30'));

        $extra = Payment::where('booking_id', $booking->id)->latest('id')->first();
        $this->assertSame([1440, 'card'], [$extra->amount_cents, $extra->method]);
        $line = InvoiceLine::where('invoice_id', Invoice::where('payment_id', $extra->id)->sole()->id)->sole();
        $this->assertStringStartsWith('Supplément de déplacement', $line->label);
        $this->assertSame(4800, $booking->fresh()->price_cents);
    }

    public function test_a_shared_match_never_moves_to_a_slot_within_24_hours(): void
    {
        $shared = $this->book('19:30', ['ines.laurent@example.test']);
        // Le 21/10 à 9 h, 23 h plus tard : trop tôt pour un prix partagé.
        $soon = Clock::slotStart('2026-10-21', '09:00');

        $this->assertSame(0, $this->bookings->moveAmount($shared, $this->lucas, $this->court(2), $soon));
        try {
            $this->bookings->move($shared, $this->lucas, $this->court(2), $soon);
            $this->fail('Le déplacement aurait dû être refusé.');
        } catch (BookingException $e) {
            $this->assertSame('Le prix ne se partage que pour un match dans plus de 24 h.', $e->getMessage());
        }

        // Sans partenaire, le même créneau reste permis.
        $alone = $this->bookings->confirmPayment($this->bookings->hold($this->lucas, $this->court(3), Clock::slotStart('2026-10-23', '12:00')), $this->lucas);
        $this->assertTrue($this->bookings->move($alone, $this->lucas, $this->court(2), $soon)->starts_at->equalTo($soon));
    }

    public function test_a_move_is_refused_within_24_hours_and_on_a_taken_slot(): void
    {
        $booking = $this->book('19:30');
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $taken = Clock::slotStart('2026-10-24', '21:00');
        $this->bookings->confirmPayment($this->bookings->hold($ines, $this->court(1), $taken), $ines);

        $refused = function (callable $move, string $message) {
            try {
                $move();
                $this->fail('Le déplacement aurait dû être refusé.');
            } catch (BookingException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        };
        $refused(fn () => $this->bookings->move($booking, $this->lucas, $this->court(1), $taken), 'quelqu’un d’autre');
        $refused(fn () => $this->bookings->move($booking, $ines, $this->court(2), Clock::slotStart('2026-10-24', '19:30')), 'ne peut plus être déplacée');

        $this->travelTo(CarbonImmutable::parse('2026-10-22 20:00', Clock::ZONE));
        $refused(fn () => $this->bookings->move($booking, $this->lucas, $this->court(2), Clock::slotStart('2026-10-24', '19:30')), '24 h avant');
        $this->assertSame($this->court(1)->id, $booking->fresh()->court_id);
    }

    public function test_rented_rackets_must_still_be_free_on_the_new_slot(): void
    {
        // Trois raquettes au club : Lucas en loue deux, Inès deux autres sur le créneau visé.
        $racket = Product::where('kind', 'rental')->firstOrFail();
        $racket->update(['stock' => 3]);
        $booking = $this->bookings->confirmPayment($this->bookings->hold($this->lucas, $this->court(1), Clock::slotStart('2026-10-23', '19:30')), $this->lucas, [$racket->id => 2]);
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $to = Clock::slotStart('2026-10-24', '19:30');
        $this->bookings->confirmPayment($this->bookings->hold($ines, $this->court(1), $to), $ines, [$racket->id => 2]);

        $this->expectExceptionMessage('il en reste 1');
        $this->bookings->move($booking, $this->lucas, $this->court(2), $to);
    }

    public function test_the_organizer_moves_from_the_planning_and_others_get_a_404(): void
    {
        $booking = $this->book('19:30');
        $url = "/bookings/{$booking->getRouteKey()}/move";
        $to = ['court_id' => $this->court(2)->id, 'starts_at' => Clock::slotStart('2026-10-24', '19:30')->toIso8601String()];

        $this->actingAs(User::where('email', 'ines.laurent@example.test')->firstOrFail())->post($url, $to)->assertNotFound();
        $this->actingAs($this->lucas)->get("/planning?move={$booking->getRouteKey()}")
            ->assertInertia(fn ($page) => $page->where('moving.id', $booking->getRouteKey())->where('moving.court', 'Terrain 1'));
        $this->actingAs($this->lucas)->get("/bookings/{$booking->getRouteKey()}")->assertInertia(fn ($page) => $page->where('movable', true));

        $this->actingAs($this->lucas)->post($url, $to)->assertRedirect("/bookings/{$booking->getRouteKey()}")->assertSessionHas('success');
        $this->assertSame($this->court(2)->id, $booking->fresh()->court_id);
    }

    public function test_a_shared_match_moves_and_its_price_is_shared_again_in_equal_parts(): void
    {
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $shared = $this->book('19:30', [$ines->email]);
        $this->bookings->payShare($shared, $ines);
        $to = Clock::slotStart('2026-10-23', '10:30');

        $this->bookings->move($shared, $this->lucas, $this->court(1), $to);

        // F10 : 33,60 € en deux parts de 16,80 €. Chacun récupère 7,20 € avec une note de crédit.
        $this->assertSame([1680, 1680], $shared->players()->orderBy('id')->pluck('share_cents')->all());
        $this->assertSame([720, 720], CreditNote::orderBy('id')->pluck('total_cents')->all());
        // Les deux QR codes suivent la partie, et Inès est prévenue.
        $passes = AccessPass::whereIn('booking_player_id', $shared->players()->pluck('id'))->get();
        $this->assertCount(2, $passes);
        $this->assertTrue($passes->every(fn (AccessPass $p) => $p->valid_from->equalTo($to->subMinutes(15))));
        Notification::assertSentTo($ines, MatchMoved::class, fn (MatchMoved $mail) => array_slice($mail->toMail($ines)->introLines, 1, 2)
            === ['Votre part : 16,80 €.', 'Vous êtes remboursé de 7,20 €.']);
        Notification::assertSentTo($this->lucas, MatchMoved::class);
    }

    public function test_a_dearer_slot_never_raises_a_share_already_paid(): void
    {
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $shared = $this->book('10:30', [$ines->email, 'nouveau.joueur@example.test']);
        $this->bookings->payShare($shared, $ines);
        $to = Clock::slotStart('2026-10-23', '19:30');

        // 48 € en trois parts de 16 €. Inès a déjà payé 11,20 € : sa part ne monte pas et l'organisateur paie la différence.
        $this->assertSame(960, $this->bookings->moveAmount($shared, $this->lucas, $this->court(1), $to));
        $this->bookings->move($shared, $this->lucas, $this->court(1), $to);

        $this->assertSame([2080, 1120, 1600], $shared->players()->orderBy('id')->pluck('share_cents')->all());
        $this->assertSame(960, Payment::where('booking_id', $shared->id)->latest('id')->value('amount_cents'));
        Notification::assertSentOnDemand(MatchMoved::class);
        Notification::assertNotSentTo($this->lucas, MatchMoved::class);
    }
}
