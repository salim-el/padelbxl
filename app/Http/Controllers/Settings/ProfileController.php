<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\AccountStatusHistory;
use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'phone' => $request->user()->phone,
            'level' => $request->user()->level,
            'remindMatch' => $request->user()->remind_match,
            'remindShare' => $request->user()->remind_share,
            'status' => $request->session()->get('status'),
        ]);
    }

    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->safe()->only(['name', 'email', 'level']));
        $request->user()->forceFill($request->safe()->only(['phone', 'locale', 'remind_match', 'remind_share']));
        // La langue choisie vaut tout de suite pour l'interface.
        if ($request->has('locale')) {
            $request->session()->put('locale', $request->validated('locale'));
        }

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return to_route('profile.edit');
    }

    public function destroy(Request $request, BookingService $bookings): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
            'erase_now' => ['boolean'],
        ]);

        $user = $request->user();

        // Une réservation à venir doit d'abord être annulée, pour que les règles de remboursement s'appliquent.
        // Organisateur, ou invité qui a payé lui-même sa part : dans les deux cas, la partie à venir le concerne.
        $upcoming = Booking::whereNull('walk_in_name')->whereIn('status', ['pending_payment', 'confirmed'])->where('starts_at', '>', now())
            ->where(fn ($q) => $q->where('organizer_id', $user->id)
                ->orWhereHas('players', fn ($p) => $p->where('user_id', $user->id)->where('is_organizer', false)->where('status', 'paid')))
            ->exists();
        if ($upcoming) {
            return back()->withErrors(['password' => __('Annulez d’abord vos réservations à venir.')]);
        }
        // Le dernier administrateur reste : sans lui, plus personne ne gère les comptes du personnel.
        if ($user->isAdmin() && ! User::where('role', 'admin')->whereKeyNot($user->id)->exists()) {
            return back()->withErrors(['password' => __('Le dernier administrateur ne peut pas supprimer son compte.')]);
        }

        // Une invitation encore ouverte se refuse : la place se libère et l'organisateur est prévenu.
        $invitations = BookingService::invitationsOf(BookingPlayer::query(), $user)->where('status', 'invited')
            ->whereHas('booking', fn ($q) => $q->where('status', 'confirmed')->where('starts_at', '>', now()->addHours(BookingService::FREE_CANCELLATION_HOURS)))
            ->with('booking')->get();
        foreach ($invitations as $player) {
            $bookings->declineShare($player->booking, $user);
        }

        Auth::logout();

        // Soft delete : réservations et factures restent liées au compte, anonymisé après 30 jours (accounts:anonymize).
        // Le délai laisse au joueur le temps de revenir sur une erreur ; il peut aussi demander l'effacement tout de suite.
        AccountStatusHistory::create(['user_id' => $user->id, 'from_status' => $user->status, 'to_status' => 'deactivated', 'reason' => 'Désactivé par son titulaire.']);
        $user->forceFill(['status' => 'deactivated'])->save();
        // Les jetons d'API ne survivent pas à la désactivation : un compte réactivé repart sans accès resté ouvert.
        $user->tokens()->delete();
        $user->delete();
        if ($request->boolean('erase_now')) {
            $user->anonymize();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
