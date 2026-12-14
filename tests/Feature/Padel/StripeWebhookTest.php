<?php

namespace Tests\Feature\Padel;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\Chargeback;
use App\Models\Court;
use App\Models\CreditNote;
use App\Models\FraudFlag;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StoreCredit;
use App\Models\User;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\StripePayments;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Stripe\Checkout\Session;
use Stripe\Refund as StripeRefund;
use Tests\TestCase;

/** F9 et F30 : notifications signées de Stripe. La signature est calculée ici avec un secret factice ; rien ne part vers Stripe. */
class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_padelbxl';

    private User $lucas;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        config(['services.stripe.webhook_secret' => self::SECRET]);
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $this->lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $this->booking = app(BookingService::class)->hold($this->lucas, Court::where('name', 'Terrain 1')->firstOrFail(), Clock::slotStart('2026-10-23', '19:30'));
        // Seules enabled() et session() sont simulées : la vérification de signature reste celle du SDK Stripe.
        $this->partialMock(StripePayments::class, function (MockInterface $mock) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('session')->andReturn(Session::constructFrom([
                'id' => 'cs_test_9', 'object' => 'checkout.session', 'mode' => 'payment', 'payment_status' => 'paid', 'currency' => 'eur',
                'metadata' => ['booking' => $this->booking->public_id, 'purpose' => 'booking', 'user' => (string) $this->lucas->id],
                'payment_intent' => ['id' => 'pi_test_9', 'object' => 'payment_intent', 'payment_method' => 'pm_card_visa', 'amount_received' => 4800],
            ]));
        });
    }

    /** @param array<string, mixed> $object */
    private function notify(string $type, array $object, ?string $secret = null): TestResponse
    {
        $payload = json_encode(['id' => 'evt_' . md5($type . json_encode($object)), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $time = time();
        $signature = 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $payload, $secret ?? self::SECRET);

        return $this->call('POST', '/stripe/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $payload);
    }

    private function paid(): Payment
    {
        Cache::put('checkout:cs_test_9', ['purpose' => 'booking', 'user' => $this->lucas->id, 'items' => [], 'guests' => [], 'open' => 0, 'level_min' => null, 'level_max' => null], now()->addDay());
        $this->notify('checkout.session.completed', ['id' => 'cs_test_9', 'object' => 'checkout.session'])->assertOk();

        return Payment::where('provider_reference', 'pi_test_9')->sole();
    }

    public function test_a_wrong_signature_is_refused_without_csrf_token(): void
    {
        $this->notify('checkout.session.completed', ['id' => 'cs_test_9', 'object' => 'checkout.session'], 'whsec_faux')->assertStatus(400);
        $this->assertSame('pending_payment', $this->booking->fresh()->status);
    }

    public function test_the_notification_confirms_a_player_who_closed_the_tab_once_only(): void
    {
        $payment = $this->paid();

        $this->assertSame([4800, 'confirmed'], [$payment->amount_cents, $this->booking->fresh()->status]);
        // Stripe renvoie la même notification : rien n'est refait.
        $this->notify('checkout.session.completed', ['id' => 'cs_test_9', 'object' => 'checkout.session'])->assertOk();
        $this->assertSame(1, Payment::count());
    }

    public function test_a_late_payment_whose_refund_fails_is_retried_by_the_next_notification(): void
    {
        $this->partialMock(StripePayments::class, function (MockInterface $mock) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $mock->shouldReceive('session')->andReturn(Session::constructFrom([
                'id' => 'cs_test_9', 'object' => 'checkout.session', 'mode' => 'payment', 'payment_status' => 'paid', 'currency' => 'eur',
                'metadata' => ['booking' => $this->booking->public_id, 'purpose' => 'booking', 'user' => (string) $this->lucas->id],
                'payment_intent' => ['id' => 'pi_test_9', 'object' => 'payment_intent', 'payment_method' => 'pm_card_visa', 'amount_received' => 4800],
            ]));
            $mock->shouldReceive('refund')->once()->with('pi_test_9', 4800, 'late-pi_test_9')->andThrow(new BookingException('Stripe injoignable.'));
            $mock->shouldReceive('refund')->once()->with('pi_test_9', 4800, 'late-pi_test_9')->andReturn(StripeRefund::constructFrom(['id' => 're_test_9', 'status' => 'succeeded']));
        });
        Cache::put('checkout:cs_test_9', ['purpose' => 'booking', 'user' => $this->lucas->id, 'items' => [], 'guests' => [], 'open' => 0, 'level_min' => null, 'level_max' => null], now()->addDay());
        $this->travel(11)->minutes();

        // Le remboursement échoue : Stripe doit renvoyer la notification, sinon le joueur reste débité.
        $this->notify('checkout.session.completed', ['id' => 'cs_test_9', 'object' => 'checkout.session'])->assertServerError();
        $this->notify('checkout.session.completed', ['id' => 'cs_test_9', 'object' => 'checkout.session'])->assertOk();
        $this->assertSame([0, 'pending_payment'], [Payment::count(), $this->booking->fresh()->status]);
    }

    public function test_a_bank_dispute_freezes_the_booking_and_flags_the_account_without_sanction(): void
    {
        $this->paid();
        $dispute = ['id' => 'dp_test_1', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'fraudulent', 'status' => 'needs_response'];

        $this->notify('charge.dispute.created', $dispute)->assertOk();
        $this->notify('charge.dispute.created', $dispute)->assertOk();

        $this->assertSame('frozen', $this->booking->fresh()->status);
        $this->assertSame(['open', 1], [Chargeback::sole()->status, FraudFlag::count()]);
        $flag = FraudFlag::sole();
        $this->assertSame(['chargeback', 'open'], [$flag->type, $flag->status]);
        // Signalé, jamais suspendu automatiquement.
        $this->assertSame('active', $this->lucas->fresh()->status);

        // Le gérant voit le signalement et le classe.
        $marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
        $this->actingAs($marc)->get('/admin')->assertInertia(fn ($page) => $page->where('flags.0.type', 'chargeback'));
        $this->actingAs($marc)->post("/admin/flags/{$flag->id}/review", ['status' => 'dismissed'])->assertSessionHasNoErrors();
        $this->assertSame(['dismissed', $marc->id], [$flag->fresh()->status, $flag->fresh()->reviewed_by]);
        $this->actingAs($this->lucas)->post("/admin/flags/{$flag->id}/review", ['status' => 'actioned'])->assertForbidden();
    }

    public function test_a_won_dispute_confirms_again_and_a_lost_one_closes_the_booking(): void
    {
        $this->paid();
        $this->notify('charge.dispute.created', ['id' => 'dp_test_2', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'needs_response']);
        $this->notify('charge.dispute.closed', ['id' => 'dp_test_2', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'won'])->assertOk();
        $this->assertSame(['won', 'confirmed'], [Chargeback::sole()->status, $this->booking->fresh()->status]);

        $this->notify('charge.dispute.created', ['id' => 'dp_test_3', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'needs_response']);
        $this->notify('charge.dispute.closed', ['id' => 'dp_test_3', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'lost'])->assertOk();
        $this->assertSame('cancelled_refunded', $this->booking->fresh()->status);
        // La banque a rendu l'argent : une note de crédit le constate pour la comptabilité, sans second remboursement chez Stripe.
        $refund = Refund::sole();
        $this->assertSame([4800, 'chargeback', null], [$refund->amount_cents, $refund->reason, $refund->stripe_refund_id]);
        $this->assertSame(4800, CreditNote::sole()->total_cents);
        $this->assertSame('refunded', Payment::sole()->status);
    }

    public function test_a_closing_that_arrives_before_the_opening_is_not_lost(): void
    {
        $this->paid();
        // Stripe ne garantit pas l'ordre : la clôture arrive d'abord, l'ouverture ensuite.
        $this->notify('charge.dispute.closed', ['id' => 'dp_test_6', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'won'])->assertOk();
        $this->notify('charge.dispute.created', ['id' => 'dp_test_6', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'needs_response'])->assertOk();

        // Gagnée : la réservation n'est pas restée gelée, la contestation est close et reste tracée.
        $this->assertSame(['won', 'confirmed', 1], [Chargeback::sole()->status, $this->booking->fresh()->status, FraudFlag::count()]);

        // Perdue et arrivée seule : l'argent est rendu par la banque, la réservation se ferme quand même.
        $this->notify('charge.dispute.closed', ['id' => 'dp_test_7', 'object' => 'dispute', 'payment_intent' => 'pi_test_9', 'amount' => 4800, 'reason' => 'general', 'status' => 'lost'])->assertOk();
        $this->assertSame('cancelled_refunded', $this->booking->fresh()->status);

        // Une clôture sur un paiement étranger à ArenaBxl reste ignorée.
        $this->notify('charge.dispute.closed', ['id' => 'dp_test_8', 'object' => 'dispute', 'payment_intent' => 'pi_autre_usage', 'amount' => 100, 'reason' => 'general', 'status' => 'won'])->assertOk();
        $this->assertSame(0, Chargeback::where('stripe_dispute_id', 'dp_test_8')->count());
    }

    public function test_a_failed_refund_is_retried_once_then_given_back_as_credit(): void
    {
        $payment = $this->paid();
        $stripe = app(StripePayments::class);
        $stripe->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_9', 'status' => 'pending']));
        app(BookingService::class)->cancel($this->booking->fresh(), $this->lucas);
        $this->assertSame(['pending', 'refunded'], [Refund::sole()->status, $payment->fresh()->status]);

        // La banque refuse : un second essai part chez Stripe, le paiement reste remboursé.
        $stripe->shouldReceive('refund')->once()->with('pi_test_9', 4800, 'refund-retry-' . Refund::sole()->id)
            ->andReturn(StripeRefund::constructFrom(['id' => 're_test_10', 'status' => 'pending']));
        $this->notify('refund.failed', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'failed'])->assertOk();
        $this->assertSame(['failed', 'pending'], Refund::orderBy('id')->pluck('status')->all());
        $this->assertSame('refunded', $payment->fresh()->status);

        // Le second essai échoue aussi : la somme revient en avoir, sur la même note de crédit.
        $this->notify('refund.failed', ['id' => 're_test_10', 'object' => 'refund', 'status' => 'failed'])->assertOk();
        $last = Refund::orderByDesc('id')->first();
        $this->assertSame(['store_credit', 'succeeded', 4800], [$last->method, $last->status, $last->amount_cents]);
        $this->assertSame(1, Refund::pluck('credit_note_id')->unique()->count());
        $this->assertSame(4800, (int) StoreCredit::where('user_id', $this->lucas->id)->sum('remaining_cents'));
        $this->assertSame(['refunded', 0], [$payment->fresh()->status, BookingService::refundable($payment->fresh())]);

        // Une notification rejouée ou inconnue ne rend rien une seconde fois.
        $this->notify('refund.failed', ['id' => 're_test_10', 'object' => 'refund', 'status' => 'failed'])->assertOk();
        $this->notify('refund.updated', ['id' => 're_inconnu', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();
        $this->assertSame(3, Refund::count());
    }

    public function test_stripe_unreachable_for_the_retry_asks_for_the_notification_again(): void
    {
        $payment = $this->paid();
        $stripe = app(StripePayments::class);
        $stripe->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_9', 'status' => 'pending']));
        app(BookingService::class)->cancel($this->booking->fresh(), $this->lucas);

        // Stripe ne répond pas : rien ne change et la notification répond 503 pour être renvoyée.
        $stripe->shouldReceive('refund')->once()->andThrow(new BookingException('Le remboursement n’a pas abouti.'));
        $this->notify('refund.failed', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'failed'])->assertStatus(503);
        $this->assertSame(['pending', 0], [Refund::sole()->status, StoreCredit::count()]);

        // Stripe renvoie la notification, le nouvel essai passe.
        $stripe->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_10', 'status' => 'succeeded']));
        $this->notify('refund.failed', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'failed'])->assertOk();
        $this->assertSame(['failed', 'succeeded'], Refund::orderBy('id')->pluck('status')->all());
        $this->assertSame([0, 'refunded'], [StoreCredit::count(), $payment->fresh()->status]);
    }

    public function test_a_failed_refund_under_a_bank_dispute_is_left_to_the_manager(): void
    {
        $payment = $this->paid();
        app(StripePayments::class)->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_9', 'status' => 'pending']));
        app(BookingService::class)->cancel($this->booking->fresh(), $this->lucas);
        Chargeback::create(['stripe_dispute_id' => 'dp_test_5', 'payment_id' => $payment->id, 'status' => 'open', 'opened_at' => now()]);

        $this->notify('refund.failed', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'failed'])->assertOk();

        $this->assertSame(['failed', 0], [Refund::sole()->status, StoreCredit::count()]);
    }

    public function test_an_old_refund_notification_arriving_late_does_not_undo_the_last_one(): void
    {
        $payment = $this->paid();
        $stripe = app(StripePayments::class);
        $stripe->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_9', 'status' => 'pending']));
        app(BookingService::class)->cancel($this->booking->fresh(), $this->lucas);

        // « Réussi » arrive avant l'ancien « en attente » : le remboursement reste réussi.
        $this->notify('refund.updated', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();
        $this->notify('refund.updated', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'pending'])->assertOk();
        $this->assertSame(['succeeded', 'refunded'], [Refund::sole()->status, $payment->fresh()->status]);

        // Plus tard, la banque le refuse et le nouvel essai passe. Un « réussi » rejoué ensuite ne fait pas revivre l'ancien.
        $stripe->shouldReceive('refund')->once()->andReturn(StripeRefund::constructFrom(['id' => 're_test_10', 'status' => 'succeeded']));
        $this->notify('refund.failed', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'failed'])->assertOk();
        $this->notify('refund.updated', ['id' => 're_test_9', 'object' => 'refund', 'status' => 'succeeded'])->assertOk();
        $this->assertSame(['failed', 'succeeded'], Refund::orderBy('id')->pluck('status')->all());
        $this->assertSame('refunded', $payment->fresh()->status);
    }
}
