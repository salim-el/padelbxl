<?php

namespace Tests\Feature\Padel;

use App\Models\Booking;
use App\Models\Court;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StoreCredit;
use App\Models\StoreCreditUsage;
use App\Models\User;
use App\Notifications\CreditExpiring;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\DisputeService;
use App\Services\InvoicePdf;
use App\Services\StoreCreditService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** F15 : l'avoir se déduit en priorité au paiement, vaut un an, et ce qu'il a payé revient en avoir. */
class StoreCreditTest extends TestCase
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

    /** Partie de 19 h 30 le 23/10, aux heures pleines : 48 €. */
    private function book(): Booking
    {
        $court = Court::where('name', 'Terrain 1')->firstOrFail();

        return $this->bookings->confirmPayment($this->bookings->hold($this->lucas, $court, Clock::slotStart('2026-10-23', '19:30')), $this->lucas);
    }

    private function credit(int $cents, ?\DateTimeInterface $expires = null): StoreCredit
    {
        $credit = app(StoreCreditService::class)->grant($this->lucas, $cents, 'goodwill');
        if ($expires) {
            $credit->update(['expires_at' => $expires]);
        }

        return $credit;
    }

    public function test_a_credit_large_enough_pays_the_whole_booking(): void
    {
        $credit = $this->credit(6000);
        $payment = Payment::where('booking_id', $this->book()->id)->sole();

        $this->assertSame('card', $payment->method);
        $this->assertNull($payment->provider_reference);
        $this->assertSame(4800, $payment->amount_cents);
        $this->assertSame(1200, $credit->fresh()->remaining_cents);
        $this->assertSame(1200, StoreCreditService::balance($this->lucas));
        $this->assertStringContainsString('par avoir', app(InvoicePdf::class)->html(Invoice::where('payment_id', $payment->id)->sole()));
    }

    public function test_the_card_pays_only_what_the_credit_does_not_cover(): void
    {
        // Créé en second, l'avoir qui expire dans un mois doit pourtant servir le premier.
        $new = $this->credit(1000);
        $old = $this->credit(500, now()->addMonth());
        $payment = Payment::where('booking_id', $this->book()->id)->sole();

        $this->assertSame('card', $payment->method);
        $this->assertSame(4800, $payment->amount_cents);
        // L'avoir qui expire le plus tôt sert d'abord.
        $this->assertSame([0, 0], [$old->fresh()->remaining_cents, $new->fresh()->remaining_cents]);
        $this->assertSame(1500, StoreCreditService::creditPart($payment));
        $this->assertSame([$old->id, $new->id], StoreCreditUsage::where('payment_id', $payment->id)->orderBy('id')->pluck('store_credit_id')->all());
    }

    public function test_an_expired_credit_is_not_used(): void
    {
        $credit = $this->credit(6000, now()->subDay());
        $payment = Payment::where('booking_id', $this->book()->id)->sole();

        $this->assertSame('card', $payment->method);
        $this->assertSame(0, StoreCreditService::creditPart($payment));
        $this->assertSame(6000, $credit->fresh()->remaining_cents);
        $this->assertSame(0, StoreCreditService::balance($this->lucas));
    }

    public function test_a_credit_is_valid_for_one_year(): void
    {
        $this->assertTrue($this->credit(1000)->expires_at->equalTo(now()->addYear()));
    }

    public function test_what_a_credit_paid_comes_back_as_credit_and_the_rest_on_the_card(): void
    {
        $this->credit(1000);
        $booking = $this->book();
        $this->bookings->cancel($booking, $this->lucas);

        $refunds = Refund::where('payment_id', Payment::where('booking_id', $booking->id)->sole()->id)->get()->keyBy('method');
        $this->assertSame(1000, $refunds['store_credit']->amount_cents);
        $this->assertSame(3800, $refunds['original_payment']->amount_cents);
        // Une seule note de crédit pour les 48 €.
        $this->assertSame($refunds['store_credit']->credit_note_id, $refunds['original_payment']->credit_note_id);
        $this->assertSame(4800, CreditNote::sole()->total_cents);
        $back = StoreCredit::where('refund_id', $refunds['store_credit']->id)->sole();
        $this->assertSame(['refund', 1000], [$back->origin, $back->remaining_cents]);
        $this->assertSame(1000, StoreCreditService::balance($this->lucas));
    }

    public function test_the_player_sees_his_credit_in_his_space_and_at_checkout(): void
    {
        $this->credit(1000);
        $this->actingAs($this->lucas)->get('/bookings')
            ->assertInertia(fn (Assert $page) => $page->where('store_credit.cents', 1000)->where('store_credit.first_expires', '20 octobre 2027'));

        $court = Court::where('name', 'Terrain 1')->firstOrFail();
        $booking = $this->bookings->hold($this->lucas, $court, Clock::slotStart('2026-10-23', '19:30'));
        $this->get("/bookings/{$booking->getRouteKey()}/checkout")->assertInertia(fn (Assert $page) => $page->where('credit_cents', 1000));
    }

    public function test_the_manager_can_accept_a_request_as_credit(): void
    {
        $booking = $this->book();
        $this->travelTo(CarbonImmutable::parse('2026-10-24 09:00', Clock::ZONE));
        $dispute = app(DisputeService::class)->open($this->lucas, $booking, 'Hospitalisation la veille du match, certificat joint.', null);
        $marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();

        $this->actingAs($marc)->get("/admin/disputes/{$dispute->id}");
        $this->actingAs($marc)->post("/admin/disputes/{$dispute->id}/decision", ['decision' => 'accepted_credit', 'decision_note' => 'Certificat valable, avoir accordé.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['accepted_credit', 4800], [$dispute->fresh()->status, $dispute->fresh()->refunded_cents]);
        $refund = Refund::sole();
        $this->assertSame('store_credit', $refund->method);
        $credit = StoreCredit::where('refund_id', $refund->id)->sole();
        $this->assertSame(['dispute', 4800], [$credit->origin, $credit->amount_cents]);
        $this->assertSame(4800, StoreCreditService::balance($this->lucas));
    }

    public function test_the_manager_grants_a_goodwill_credit_and_its_reason_stays_in_the_log(): void
    {
        $marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
        $data = ['cents' => 1500, 'reason' => 'Éclairage en panne pendant la partie.'];
        $this->actingAs($marc)->post("/admin/users/{$this->lucas->id}/credits", $data)->assertSessionHasNoErrors();

        $this->assertSame(1500, StoreCreditService::balance($this->lucas));
        $this->assertSame('goodwill', StoreCredit::where('user_id', $this->lucas->id)->sole()->origin);
        $this->assertSame($data['reason'], Activity::where('event', 'credit-granted')->sole()->properties['reason']);

        // Un joueur ne s'offre rien, et un motif trop court est refusé.
        $this->actingAs($this->lucas)->post("/admin/users/{$this->lucas->id}/credits", $data)->assertForbidden();
        $this->actingAs($marc)->post("/admin/users/{$this->lucas->id}/credits", ['cents' => 1500, 'reason' => 'Court'])->assertSessionHasErrors('reason');
    }

    public function test_the_player_is_reminded_once_30_days_before_a_credit_expires(): void
    {
        $soon = $this->credit(1500, now()->addDays(20));
        $later = $this->credit(2000, now()->addDays(60));
        $this->credit(500, now()->addDays(10))->update(['remaining_cents' => 0]);
        $this->credit(800, now()->subDay());

        // Seul l'avoir qui finit dans 20 jours est rappelé : pas celui à 60 jours, ni l'épuisé, ni l'expiré.
        $this->artisan('credits:remind-expiring')->assertSuccessful();
        Notification::assertSentToTimes($this->lucas, CreditExpiring::class, 1);
        Notification::assertSentTo(
            $this->lucas,
            CreditExpiring::class,
            fn (CreditExpiring $n) => str_contains($n->toMail($this->lucas)->introLines[0], '15,00 €')
                && str_contains($n->toMail($this->lucas)->introLines[0], '9 novembre 2026')
        );
        $this->assertNotNull($soon->fresh()->reminded_at);
        $this->assertNull($later->fresh()->reminded_at);

        // Un seul rappel par avoir, même si la tâche repasse.
        $this->artisan('credits:remind-expiring');
        Notification::assertSentToTimes($this->lucas, CreditExpiring::class, 1);

        // Compte fermé : l'avoir entre dans les 30 jours, mais personne n'est prévenu.
        $this->lucas->delete();
        $this->travel(35)->days();
        $this->artisan('credits:remind-expiring');
        Notification::assertSentToTimes($this->lucas, CreditExpiring::class, 1);
        $this->assertNotNull($later->fresh()->reminded_at);
    }
}
