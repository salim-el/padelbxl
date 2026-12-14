<?php

namespace App\Services;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Models\Court;
use App\Models\FraudFlag;
use App\Models\Payment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;

/**
 * F9 : un paiement fait sur la page de Stripe. La commande attend dans le cache ; elle se termine une seule fois,
 * au retour du joueur ou à la notification signée de Stripe, selon ce qui arrive en premier.
 */
class StripeCheckout
{
    public function __construct(private BookingService $bookings, private StripePayments $stripe, private MatchCallService $calls)
    {
    }

    /**
     * Ouvre la page de Stripe et met la commande de côté, un jour au plus.
     *
     * @param  string  $purpose  booking, share, join, move ou cover
     * @param  array<string, mixed>  $order
     */
    public function start(Booking $booking, User $user, string $purpose, int $cents, string $label, string $cancelUrl, array $order = []): Session
    {
        $session = $this->stripe->checkout($booking, $user, $cents, $label, $purpose, $cancelUrl);
        Cache::put('checkout:' . $session->id, ['purpose' => $purpose, 'user' => $user->id] + $order, now()->addDay());

        return $session;
    }

    /**
     * F10 : pour partager le prix, l'organisateur paie sa part par carte sur une seule page, et cette carte reste
     * enregistrée en garantie. Si son avoir paie toute la part, la page de Stripe enregistre seulement la carte.
     *
     * @param  array<string, mixed>  $order
     */
    public function startGuarantee(Booking $booking, User $user, int $cents, string $label, string $cancelUrl, array $order): Session
    {
        if ($cents > 0) {
            $session = $this->stripe->checkout($booking, $user, $cents, $label, 'booking', $cancelUrl, keepCard: true);
            Cache::put('checkout:' . $session->id, ['purpose' => 'booking', 'user' => $user->id, 'keep_card' => true] + $order, now()->addDay());

            return $session;
        }
        $session = $this->stripe->setupCard($booking, $user, $cancelUrl);
        Cache::put('checkout:' . $session->id, ['purpose' => 'guarantee', 'user' => $user->id, 'cents' => $cents, 'label' => $label, 'cancel' => $cancelUrl] + $order, now()->addDay());

        return $session;
    }

    /**
     * Termine le paiement d'une session payée. Rend la commande, ou null s'il n'y avait rien à faire (déjà terminée).
     * Si la commande ne peut plus être honorée (trop tard, place prise, montant changé), le paiement est rendu en entier
     * et une BookingException porte le message pour le joueur.
     *
     * @param  bool  $back  retour du joueur (paid()), et non notification de Stripe
     * @return array<string, mixed>|null
     */
    public function complete(Session $session, bool $back = false): ?array
    {
        if ($session->mode === 'setup') {
            return $this->guarantee($session, $back);
        }
        $intent = $session->payment_intent;
        if ($session->payment_status !== 'paid' || $intent === null || Payment::where('provider_reference', $intent->id)->exists()) {
            return null;
        }
        $order = Cache::get('checkout:' . $session->id);
        $booking = Booking::where('public_id', (string) ($session->metadata['booking'] ?? ''))->first();
        try {
            // Rien n'est deviné : sans la commande, la bonne réservation et la bonne devise, le paiement est rendu.
            if (! is_array($order) || $booking === null || $session->currency !== config('services.stripe.currency')
                || (string) ($session->metadata['user'] ?? '') !== (string) $order['user']) {
                throw new BookingException(__('Le montant payé ne correspond plus à la commande.'));
            }
            $user = User::findOrFail($order['user']);
            $paid = $intent->amount_received;
            match ($order['purpose']) {
                // F10 : la carte de garantie est celle qui vient de payer la part (keep_card).
                'booking' => $this->bookings->confirmPayment(
                    $booking,
                    $user,
                    $order['items'],
                    'card',
                    $order['guests'],
                    $order['open'],
                    $intent->id,
                    $order['guarantee'] ?? (($order['keep_card'] ?? false) ? $this->paymentMethod($intent) : null),
                    received: $paid
                ),
                'share' => $this->bookings->payShare($booking, $user, $intent->id, $paid),
                'cover' => $this->bookings->coverShare($booking, BookingPlayer::findOrFail($order['player']), $intent->id, $paid),
                'join' => $this->bookings->joinOpenMatch($booking, $user, $intent->id, $paid),
                'move' => $this->bookings->move($booking, $user, Court::findOrFail($order['court']), CarbonImmutable::parse($order['starts_at']), $intent->id, $paid),
            };
            Cache::forget('checkout:' . $session->id);
        } catch (BookingException $e) {
            // Retour du joueur et notification de Stripe en même temps : l'un a terminé, l'autre n'a rien à rendre.
            if (Payment::where('provider_reference', $intent->id)->exists()) {
                return null;
            }
            // La commande est rendue : un rechargement de la page de retour ne doit plus pouvoir la terminer.
            Cache::forget('checkout:' . $session->id);
            try {
                $this->stripe->refund($intent->id, $intent->amount_received, 'late-' . $intent->id);
            } catch (BookingException $refusal) {
                report($refusal);
                // Sur une notification, l'erreur remonte : Stripe la renvoie plus tard et le remboursement est retenté.
                if (! $back) {
                    throw new \RuntimeException('Remboursement refusé, notification à rejouer.', 0, $refusal);
                }
            }
            $late = ($order['purpose'] ?? null) === 'booking' && $booking !== null
                && ($booking->fresh()->status !== 'pending_payment' || $booking->hold_expires_at?->isPast());
            throw new BookingException($late
                ? __('Le paiement est arrivé après les dix minutes : le créneau a été libéré et le paiement vous est remboursé en entier.')
                : __(':reason Le paiement vous est remboursé en entier.', ['reason' => $e->getMessage()]));
        }
        $this->recordCard($intent, $user);
        if ($order['purpose'] === 'booking') {
            $this->publishCall($booking, $order);
        }

        return $order;
    }

    /** Carte qui a payé la part, gardée en garantie ; Stripe la donne par son identifiant ou en objet développé. */
    private function paymentMethod(PaymentIntent $intent): ?string
    {
        $method = $intent->payment_method;

        return is_string($method) ? $method : $method?->id;
    }

    /**
     * F30 : l'empreinte de la carte reste sur le paiement. Une carte déjà payée par un autre compte ouvre un
     * signalement ; le gérant l'examine, rien n'est bloqué. Bancontact ne donne pas d'empreinte.
     */
    private function recordCard(PaymentIntent $intent, User $user): void
    {
        $charge = $intent->latest_charge ?? null;
        $fingerprint = $charge instanceof Charge ? ($charge->payment_method_details['card']['fingerprint'] ?? null) : null;
        if ($fingerprint === null) {
            return;
        }
        Payment::where('provider_reference', $intent->id)->update(['card_fingerprint' => $fingerprint]);
        $others = Payment::where('card_fingerprint', $fingerprint)->where('payer_id', '<>', $user->id)->distinct()->count('payer_id');
        if ($others > 0) {
            FraudFlag::firstOrCreate(
                ['user_id' => $user->id, 'type' => 'shared_card', 'status' => 'open'],
                ['details' => sprintf('Carte déjà utilisée par %d autre(s) compte(s).', $others)],
            );
        }
    }

    /**
     * Carte de garantie enregistrée. Si l'avoir paie toute la part de l'organisateur, la réservation se confirme ;
     * sinon, au retour du joueur, la page de paiement de sa part s'ouvre. La notification de Stripe ne l'ouvre pas :
     * personne n'est là pour payer.
     *
     * @return array<string, mixed>|null
     */
    private function guarantee(Session $session, bool $back): ?array
    {
        $order = Cache::get('checkout:' . $session->id);
        $method = $session->setup_intent?->payment_method;
        $booking = Booking::where('public_id', (string) ($session->metadata['booking'] ?? ''))->first();
        if ($session->status !== 'complete' || ! is_array($order) || $method === null || $booking === null
            || (string) ($session->metadata['user'] ?? '') !== (string) $order['user'] || ($order['cents'] > 0 && ! $back)
            || Cache::pull('checkout:' . $session->id) === null) {
            return null;
        }
        $user = User::findOrFail($order['user']);
        if ($order['cents'] > 0) {
            $next = $this->start($booking, $user, 'booking', $order['cents'], $order['label'], $order['cancel'], ['guarantee' => $method] + $order);

            return ['next' => $next->url] + $order;
        }
        // L'avoir paie toute la part : received 0 refuse un avoir dépensé entre-temps.
        $this->bookings->confirmPayment($booking, $user, $order['items'], 'card', $order['guests'], $order['open'], guaranteeMethod: $method, received: 0);
        $this->publishCall($booking, $order);

        return $order;
    }

    /**
     * Après la confirmation, appel aux joueurs du niveau demandé. Un e-mail qui échoue n'annule pas une réservation payée.
     *
     * @param  array<string, mixed>  $order
     */
    private function publishCall(Booking $booking, array $order): void
    {
        if ($order['open'] > 0) {
            try {
                $this->calls->publish($booking, (int) $order['level_min'], (int) $order['level_max']);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
