<?php

namespace App\Http\Controllers;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\WaitlistEntry;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\StripeCheckout;
use App\Services\StripePayments;
use App\Services\StoreCreditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** Parties où l'organisateur cherche des joueurs, et liste d'attente quand elles sont complètes. */
class OpenMatchController extends Controller
{
    public function __construct(private BookingService $bookings)
    {
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $matches = BookingService::openMatches()->with('court', 'players')->where('organizer_id', '!=', $user->id)
            ->orderBy('starts_at')->limit(50)->get();
        $waiting = WaitlistEntry::where('user_id', $user->id)->whereIn('booking_id', $matches->pluck('id'))->pluck('booking_id')->all();

        return Inertia::render('open-matches/index', [
            // Ni nom ni adresse des joueurs : la liste est visible par tout le club.
            'matches' => $matches->map(function (Booking $b) use ($user, $waiting) {
                $start = Clock::local($b->starts_at);
                $open = $b->players->filter(fn ($p) => ! $p->is_organizer && $p->guest_email === null);

                return [
                    'id' => $b->public_id,
                    'court' => $b->court->name,
                    'date' => $start->locale(app()->getLocale())->isoFormat(__('dddd D MMMM YYYY')),
                    'time' => $start->format('H:i') . ' – ' . Clock::local($b->ends_at)->format('H:i'),
                    'share_cents' => $open->first()->share_cents,
                    // F11 : niveau demandé dans l'appel ; nul pour une partie ouverte avant cette fonction.
                    'level' => $b->level_min === null ? null : ($b->level_min === $b->level_max ? (string) $b->level_min : $b->level_min . '–' . $b->level_max),
                    'free' => $open->whereNull('user_id')->where('status', 'invited')->count(),
                    'joined' => $b->players->contains('user_id', $user->id),
                    'waiting' => in_array($b->id, $waiting, true),
                ];
            })->all(),
            // F15 : la place se paie d'abord avec l'avoir, comme la réservation.
            'credit_cents' => StoreCreditService::balance($user),
        ]);
    }

    public function join(Request $request, Booking $booking, StripePayments $stripe, StripeCheckout $checkout): SymfonyResponse
    {
        $request->validate(['accept_terms' => ['accepted']]);
        try {
            // F9 : avec Stripe, la part se paie sur la page de Stripe ; la place est prise au retour, si elle est encore libre.
            $card = $stripe->enabled() ? $this->bookings->openSpotAmount($booking, $request->user()) : 0;
            if ($card > 0) {
                $label = $booking->court->name . ' – ' . Clock::local($booking->starts_at)->format('d/m/Y H:i');

                return Inertia::location($checkout->start($booking, $request->user(), 'join', $card, $label, route('open-matches.index'))->url);
            }
            $this->bookings->joinOpenMatch($booking, $request->user(), received: $stripe->enabled() ? 0 : null);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return to_route('bookings.share', $booking)->with('success', __('Place réservée et part réglée. Votre QR code est prêt.'));
    }

    public function wait(Request $request, Booking $booking): RedirectResponse
    {
        try {
            $this->bookings->joinWaitlist($booking, $request->user());
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }

        return back()->with('success', __('Vous êtes sur la liste d’attente. Un e-mail vous prévient si une place se libère.'));
    }

    public function leave(Request $request, Booking $booking): RedirectResponse
    {
        $this->bookings->leaveWaitlist($booking, $request->user());

        return back()->with('success', __('Vous avez quitté la liste d’attente.'));
    }
}
