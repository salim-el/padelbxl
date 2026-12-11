<?php

namespace Tests\Feature\Padel;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Models\Court;
use App\Models\FraudFlag;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\GuaranteeDeclined;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\StoreCreditService;
use App\Services\StripeCheckout;
use App\Services\StripePayments;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;
use Stripe\Checkout\Session;
use Stripe\Refund as StripeRefund;
use Tests\TestCase;

/** F9 : Stripe en mode test. La passerelle est simulée : aucun appel ne part vers Stripe pendant les tests. */
class StripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $lucas;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-10-20 10:00', Clock::ZONE));
        $this->lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        // Partie de 19 h 30 le 23/10, aux heures pleines : 48 €.
        $this->booking = app(BookingService::class)->hold($this->lucas, Court::where('name', 'Terrain 1')->firstOrFail(), Clock::slotStart('2026-10-23', '19:30'));
    }

    private function stripeSession(int $amount, string $status = 'paid', string $purpose = 'booking', ?string $fingerprint = null): Session
    {
        $intent = ['id' => 'pi_test_1', 'object' => 'payment_intent', 'payment_method' => 'pm_card_visa', 'amount_received' => $amount];
        if ($fingerprint !== null) {
            $intent['latest_charge'] = ['id' => 'ch_test_1', 'object' => 'charge', 'payment_method_details' => ['type' => 'card', 'card' => ['fingerprint' => $fingerprint]]];
        }

        return Session::constructFrom([
            'id' => 'cs_test_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
            'mode' => 'payment', 'payment_status' => $status, 'currency' => 'eur',
            'metadata' => ['booking' => $this->booking->public_id, 'purpose' => $purpose, 'user' => (string) $this->lucas->id],
            'payment_intent' => $intent,
        ]);
    }

    private function setupSession(): Session
    {
        return Session::constructFrom([
            'id' => 'cs_test_setup', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_setup',
            'mode' => 'setup', 'status' => 'complete', 'payment_status' => 'no_payment_required',
            'metadata' => ['booking' => $this->booking->public_id, 'purpose' => 'guarantee', 'user' => (string) $this->lucas->id],
            'setup_intent' => ['id' => 'seti_test_1', 'object' => 'setup_intent', 'payment_method' => 'pm_card_setup'],
        ]);
    }

    /** @param callable(MockInterface): void $expect */
    private function stripe(callable $expect): void
    {
        $this->mock(StripePayments::class, function (MockInterface $mock) use ($expect) {
            $mock->shouldReceive('enabled')->andReturn(true);
            $expect($mock);
        });
    }

    private function pay(array $extra = []): TestResponse
    {
        return $this->actingAs($this->lucas)->post("/bookings/{$this->booking->public_id}/pay", ['accept_terms' => '1', ...$extra]);
    }

    public function test_the_organizer_pays_on_the_stripe_page_and_the_return_confirms_once(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('checkout')->once()->withArgs(fn ($b, $u, $amount, $label) => $amount === 4800 && str_starts_with($label, 'Terrain 1'))->andReturn($this->stripeSession(4800));
            $mock->shouldReceive('session')->with('cs_test_1')->andReturn($this->stripeSession(4800));
            $mock->shouldNotReceive('refund');
        });

        $this->pay()->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');
        $this->assertSame('pending_payment', $this->booking->fresh()->status);

        $back = "/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1";
        $this->actingAs($this->lucas)->get($back)->assertRedirect("/bookings/{$this->booking->public_id}")->assertSessionHas('success');
        $this->assertSame('confirmed', $this->booking->fresh()->status);
        $this->assertSame(['pi_test_1', 4800], [Payment::sole()->provider_reference, Payment::sole()->amount_cents]);
        // Un rafraîchissement de la page de retour ne paie ni ne confirme une seconde fois.
        $this->actingAs($this->lucas)->get($back)->assertRedirect("/bookings/{$this->booking->public_id}");
        $this->assertSame(1, Payment::count());
    }

    public function test_the_card_fingerprint_stays_on_the_payment_and_a_card_used_by_two_accounts_is_flagged(): void
    {
        // Inès a déjà payé une partie avec cette carte.
        $ines = User::where('email', 'ines.laurent@example.test')->firstOrFail();
        $hers = app(BookingService::class)->hold($ines, Court::where('name', 'Terrain 2')->firstOrFail(), Clock::slotStart('2026-10-23', '19:30'));
        Payment::create(['booking_id' => $hers->id, 'payer_id' => $ines->id, 'method' => 'card', 'provider_reference' => 'pi_test_ines', 'amount_cents' => 4800, 'status' => 'succeeded', 'paid_at' => now()]);
        Payment::where('provider_reference', 'pi_test_ines')->update(['card_fingerprint' => 'fp_meme_carte']);
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('checkout')->andReturn($this->stripeSession(4800, fingerprint: 'fp_meme_carte'));
            $mock->shouldReceive('session')->andReturn($this->stripeSession(4800, fingerprint: 'fp_meme_carte'));
        });

        $this->pay();
        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1");

        $payment = Payment::where('provider_reference', 'pi_test_1')->sole();
        $this->assertSame('fp_meme_carte', $payment->card_fingerprint);
        // L'empreinte ne part jamais vers une page.
        $this->assertArrayNotHasKey('card_fingerprint', $payment->toArray());
        // Le signalement attend le gérant : la réservation reste confirmée.
        $flag = FraudFlag::where('type', 'shared_card')->sole();
        $this->assertSame([$this->lucas->id, 'open'], [$flag->user_id, $flag->status]);
        $this->assertSame('confirmed', $this->booking->fresh()->status);

        // Un compte effacé ne laisse pas l'empreinte de sa carte derrière lui.
        $this->lucas->anonymize();
        $this->assertNull($payment->fresh()->card_fingerprint);
    }

    public function test_a_payment_arriving_after_the_ten_minutes_is_refunded_in_full(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('checkout')->andReturn($this->stripeSession(4800));
            $mock->shouldReceive('session')->andReturn($this->stripeSession(4800));
            $mock->shouldReceive('refund')->once()->with('pi_test_1', 4800, 'late-pi_test_1')->andReturn(StripeRefund::constructFrom(['id' => 're_test_1', 'status' => 'succeeded']));
        });

        $this->pay();
        $this->travel(11)->minutes();

        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1")->assertSessionHasErrors('booking');
        $this->assertNotSame('confirmed', $this->booking->fresh()->status);
        $this->assertSame(0, Payment::count());
    }

    public function test_a_credit_spent_meanwhile_or_a_lost_order_confirms_nothing_and_refunds(): void
    {
        $this->stripe(function (MockInterface $mock) {
            // Avoir de 10 € au départ : Stripe encaisse 38 €. L'avoir est dépensé ailleurs avant le retour.
            $mock->shouldReceive('checkout')->once()->withArgs(fn ($b, $u, $amount) => $amount === 3800)->andReturn($this->stripeSession(3800));
            $mock->shouldReceive('session')->andReturn($this->stripeSession(3800));
            $mock->shouldReceive('refund')->twice()->with('pi_test_1', 3800, 'late-pi_test_1')->andReturn(StripeRefund::constructFrom(['id' => 're_test_1', 'status' => 'succeeded']));
        });
        $credit = app(StoreCreditService::class)->grant($this->lucas, 1000, 'goodwill');

        $this->pay();
        $credit->update(['remaining_cents' => 0]);
        $back = "/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1";
        $this->actingAs($this->lucas)->get($back)->assertSessionHasErrors('booking');
        $this->assertSame([0, 'pending_payment'], [Payment::count(), $this->booking->fresh()->status]);

        // Commande perdue (cache vidé) : rien n'est deviné, le paiement est rendu.
        Cache::flush();
        $this->actingAs($this->lucas)->get($back)->assertSessionHasErrors('booking');
        $this->assertSame(0, Payment::count());
    }

    public function test_without_a_stripe_key_production_refuses_to_simulate_a_card_payment(): void
    {
        config(['services.stripe.secret' => null]);
        $this->app->detectEnvironment(fn () => 'production');

        // Sans clé Stripe en production, la place serait gratuite : rien n'est confirmé.
        try {
            app(BookingService::class)->confirmPayment($this->booking, $this->lucas);
            $this->fail('Le paiement simulé aurait dû être refusé.');
        } catch (BookingException) {
        }
        $this->assertSame([0, 'pending_payment'], [Payment::count(), $this->booking->fresh()->status]);
    }

    public function test_a_refunded_order_is_never_replayed(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('checkout')->once()->andReturn($this->stripeSession(3800));
            $mock->shouldReceive('session')->andReturn($this->stripeSession(3800));
            $mock->shouldReceive('refund')->twice()->with('pi_test_1', 3800, 'late-pi_test_1')->andReturn(StripeRefund::constructFrom(['id' => 're_test_1', 'status' => 'succeeded']));
        });
        $credit = app(StoreCreditService::class)->grant($this->lucas, 1000, 'goodwill');

        $this->pay();
        $credit->update(['remaining_cents' => 0]);
        $back = "/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1";
        $this->actingAs($this->lucas)->get($back)->assertSessionHasErrors('booking');

        // Le paiement est déjà rendu : même si l'avoir revient, un rechargement ne confirme rien.
        $credit->update(['remaining_cents' => 1000]);
        $this->actingAs($this->lucas)->get($back)->assertSessionHasErrors('booking');
        $this->assertSame([0, 'pending_payment'], [Payment::count(), $this->booking->fresh()->status]);
    }

    public function test_a_full_credit_still_registers_the_guarantee_card_and_no_share_is_paid_for_pretend(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('setupCard')->once()->andReturn($this->setupSession());
            $mock->shouldReceive('session')->with('cs_test_setup')->andReturn($this->setupSession());
            $mock->shouldNotReceive('checkout');
        });
        // L'avoir de Lucas couvre sa part de 24 € : il enregistre quand même sa carte, et rien d'autre ne passe par Stripe.
        app(StoreCreditService::class)->grant($this->lucas, 6000, 'goodwill');
        $this->pay(['guests' => ['ines.laurent@example.test'], 'accept_guarantee' => '1'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_setup');
        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_setup")
            ->assertRedirect("/bookings/{$this->booking->public_id}")->assertSessionHas('success');
        $this->assertSame(['confirmed', 'pm_card_setup'], [$this->booking->fresh()->status, $this->booking->fresh()->guarantee_payment_method_id]);

        // La part d'Inès passerait par une carte simulée : refusée, sa place n'est pas offerte.
        $this->expectExceptionMessage('pas encore possible par carte en ligne');
        app(BookingService::class)->payShare($this->booking, User::where('email', 'ines.laurent@example.test')->firstOrFail());
    }

    public function test_an_unpaid_session_or_another_booking_confirms_nothing(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('session')->andReturn($this->stripeSession(0, 'unpaid'));
        });

        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1")->assertRedirect("/bookings/{$this->booking->public_id}/checkout");
        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=faux")->assertNotFound();
        $this->actingAs(User::where('email', 'ines.laurent@example.test')->firstOrFail())->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1")->assertNotFound();
        $this->assertSame(0, Payment::count());
    }

    public function test_a_shared_price_registers_the_card_first_and_the_guarantee_pays_the_unpaid_share_on_stripe(): void
    {
        $this->stripe(function (MockInterface $mock) {
            // Lucas et Inès : 24 € chacun. Lucas enregistre d'abord sa carte, puis paie sa part par carte ou Bancontact.
            $mock->shouldReceive('setupCard')->once()->andReturn($this->setupSession());
            $mock->shouldReceive('session')->with('cs_test_setup')->andReturn($this->setupSession());
            $mock->shouldReceive('checkout')->once()->withArgs(fn ($b, $u, $amount) => $amount === 2400)->andReturn($this->stripeSession(2400));
            $mock->shouldReceive('session')->with('cs_test_1')->andReturn($this->stripeSession(2400));
            $mock->shouldReceive('chargeGuarantee')->once()->withArgs(fn ($organizer, $method, $amount) => $organizer->is($this->lucas) && $method === 'pm_card_setup' && $amount === 2400)->andReturn('pi_guarantee_1');
        });

        $this->pay(['guests' => ['ines.laurent@example.test'], 'accept_guarantee' => '1'])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_setup');
        // La notification de Stripe arrive avant le retour : elle n'ouvre pas la page de paiement, le retour s'en charge.
        $this->assertNull(app(StripeCheckout::class)->complete($this->setupSession()));
        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_setup")->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');
        $this->actingAs($this->lucas)->get("/bookings/{$this->booking->public_id}/paid?session_id=cs_test_1");
        $booking = $this->booking->fresh();
        // La garantie est la carte enregistrée, pas le moyen qui a payé la part.
        $this->assertSame(['confirmed', 'pm_card_setup'], [$booking->status, $booking->guarantee_payment_method_id]);
        $this->assertNotNull($booking->guarantee_accepted_at);

        // À moins de 24 h, Inès n'a pas payé : la carte de garantie paie sa part chez Stripe.
        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));
        $this->assertSame(1, app(BookingService::class)->chargeUnpaidShares());
        $guarantee = Payment::where('provider_reference', 'pi_guarantee_1')->sole();
        $this->assertTrue($guarantee->is_guarantee_charge);
        $this->assertSame('covered', BookingPlayer::find($guarantee->booking_player_id)->status);
    }

    public function test_a_declined_guarantee_card_leaves_the_share_unpaid_without_stopping_the_others(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('chargeGuarantee')->andReturnUsing(fn ($organizer, $method) => $method === 'pm_card_chargeDeclined'
                ? throw new BookingException('La carte de garantie a été refusée.')
                : 'pi_guarantee_2');
        });
        $service = app(BookingService::class);
        $booking = $service->confirmPayment($this->booking, $this->lucas, [], 'card', ['ines.laurent@example.test'], 0, 'pi_test_2', 'pm_card_chargeDeclined');
        // Seconde partie, garantie par une carte qui passe : la part refusée, lue en premier, n'arrête pas la boucle.
        $other = $service->confirmPayment(
            $service->hold($this->lucas, Court::where('name', 'Terrain 2')->firstOrFail(), Clock::slotStart('2026-10-23', '19:30')),
            $this->lucas,
            [],
            'card',
            ['marc.dumont@example.test'],
            0,
            'pi_test_3',
            'pm_card_visa'
        );

        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));

        $this->assertSame(1, $service->chargeUnpaidShares());
        $this->assertSame('invited', $booking->players()->where('is_organizer', false)->sole()->status);
        $this->assertSame('covered', $other->players()->where('is_organizer', false)->sole()->status);
        // L'organisateur est prévenu une seule fois, même si la garantie est retentée au passage suivant.
        $this->assertSame(0, $service->chargeUnpaidShares());
        Notification::assertSentToTimes($this->lucas, GuaranteeDeclined::class, 1);
    }

    public function test_a_stripe_payment_is_refunded_on_stripe_with_its_reference(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('refund')->once()->withArgs(fn ($intent, $amount) => $intent === 'pi_test_3' && $amount === 4800)->andReturn(StripeRefund::constructFrom(['id' => 're_test_3', 'status' => 'succeeded']));
        });
        $service = app(BookingService::class);
        $booking = $service->confirmPayment($this->booking, $this->lucas, [], 'card', [], 0, 'pi_test_3');

        $service->cancel($booking, $this->lucas);

        $this->assertSame(['re_test_3', 4800], [Refund::sole()->stripe_refund_id, Refund::sole()->amount_cents]);
    }

    public function test_after_a_declined_guarantee_the_organizer_pays_the_share_himself_on_stripe(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('chargeGuarantee')->andThrow(new BookingException('La carte de garantie a été refusée.'));
            $mock->shouldReceive('checkout')->once()->withArgs(fn ($b, $u, $amount, $label, $purpose) => $amount === 2400 && $purpose === 'cover')
                ->andReturn($this->stripeSession(2400, 'paid', 'cover'));
            $mock->shouldReceive('session')->andReturn($this->stripeSession(2400, 'paid', 'cover'));
        });
        $service = app(BookingService::class);
        $booking = $service->confirmPayment($this->booking, $this->lucas, [], 'card', ['ines.laurent@example.test'], 0, 'pi_test_2', 'pm_card_chargeDeclined');
        $share = $booking->players()->where('is_organizer', false)->sole();
        $this->travelTo(CarbonImmutable::parse('2026-10-23 08:00', Clock::ZONE));
        $service->chargeUnpaidShares();

        $this->actingAs($this->lucas)->get("/bookings/{$booking->public_id}")->assertInertia(fn (Assert $page) => $page->where('players.1.coverable', true));
        $this->actingAs($this->lucas)->post("/bookings/{$booking->public_id}/cover/{$share->id}")->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_1');
        $this->actingAs($this->lucas)->get("/bookings/{$booking->public_id}/paid?session_id=cs_test_1")->assertSessionHas('success');

        $payment = Payment::where('booking_player_id', $share->id)->sole();
        $this->assertSame(['covered', $this->lucas->id, 'pi_test_1'], [$share->fresh()->status, $payment->payer_id, $payment->provider_reference]);
    }

    public function test_a_share_still_unpaid_when_the_match_starts_raises_one_late_payment_flag(): void
    {
        $this->stripe(function (MockInterface $mock) {
            $mock->shouldReceive('chargeGuarantee')->andThrow(new BookingException('La carte de garantie a été refusée.'));
        });
        $service = app(BookingService::class);
        $service->confirmPayment($this->booking, $this->lucas, [], 'card', ['ines.laurent@example.test'], 0, 'pi_test_2', 'pm_card_chargeDeclined');
        $this->travelTo(CarbonImmutable::parse('2026-10-23 19:45', Clock::ZONE));
        // Un joueur est passé à la borne : la réservation est utilisée, la part reste due.
        $service->markUsed($this->booking->fresh());

        $service->chargeUnpaidShares();
        $service->chargeUnpaidShares();

        // Le match n'est pas annulé : le gérant reçoit un seul signal « paiement en retard ».
        $this->assertSame('used', $this->booking->fresh()->status);
        $this->assertSame(1, FraudFlag::where('user_id', $this->lucas->id)->where('type', 'late_payment')->count());
    }
}
