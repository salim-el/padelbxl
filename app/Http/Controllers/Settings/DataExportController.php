<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AccountStatusHistory;
use App\Models\Booking;
use App\Models\BookingPlayer;
use App\Models\Consent;
use App\Models\CreditNote;
use App\Models\Dispute;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\StoreCredit;
use App\Models\SuspensionAppeal;
use App\Models\WaitlistEntry;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Droit à la portabilité (RGPD, art. 20) : les données du joueur dans un fichier JSON lisible par une machine.
 * Seules les siennes : ni nom ni e-mail d'un partenaire, d'un invité ou de l'organisateur d'une autre partie.
 */
class DataExportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $booking = fn (Booking $b) => [
            'id' => $b->public_id,
            'court' => $b->court->name,
            'starts_at' => $b->starts_at->toIso8601String(),
            'ends_at' => $b->ends_at->toIso8601String(),
            'status' => $b->status,
        ];
        $payments = Payment::where('payer_id', $user->id)->with('booking')->orderBy('paid_at')->get();
        $invoices = Invoice::whereIn('payment_id', $payments->pluck('id'))->orderBy('issued_at')->get();

        $data = [
            'exported_at' => now()->toIso8601String(),
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'locale' => $user->locale,
                'account_type' => $user->account_type,
                'company_name' => $user->company_name,
                'vat_number' => $user->vat_number,
                'billing_address' => $user->billing_address,
                'role' => $user->role,
                'status' => $user->status,
                'two_factor_enabled' => $user->hasTwoFactor(),
                'created_at' => $user->created_at?->toIso8601String(),
                // Données que le joueur a fournies lui-même (art. 20) ou qui le concernent (art. 15).
                'phone' => $user->phone,
                'birth_date' => $user->birth_date?->toDateString(),
                'guardian_email' => $user->guardian_email,
                'level' => $user->level,
                'suspended_until' => $user->suspended_until?->toIso8601String(),
                'deactivated_at' => $user->deactivated_at?->toIso8601String(),
            ],
            // Preuve de chaque acceptation des conditions : version, date et adresse IP enregistrée.
            'consents' => Consent::with('document')->where('user_id', $user->id)->orderBy('accepted_at')->orderBy('id')->get()->map(fn (Consent $c) => [
                'document' => $c->document?->type,
                'version' => $c->document?->version,
                'locale' => $c->document?->locale,
                'accepted_at' => $c->accepted_at?->toIso8601String(),
                'ip_address' => $c->ip_address,
            ])->all(),
            // Le texte et la décision, pas le nom du membre du personnel qui a décidé.
            'disputes' => Dispute::with('booking.court')->where('user_id', $user->id)->orderBy('created_at')->get()->map(fn (Dispute $d) => [
                'booking' => $booking($d->booking),
                'reason' => $d->reason,
                'has_attachment' => $d->attachment_path !== null,
                'status' => $d->status,
                'decision_note' => $d->decision_note,
                'refunded_cents' => $d->refunded_cents,
                'created_at' => $d->created_at?->toIso8601String(),
                'decided_at' => $d->decided_at?->toIso8601String(),
            ])->all(),
            'suspension_appeals' => SuspensionAppeal::where('user_id', $user->id)->orderBy('created_at')->get()->map(fn (SuspensionAppeal $a) => [
                'message' => $a->message,
                'status' => $a->status,
                'decision_note' => $a->decision_note,
                'created_at' => $a->created_at?->toIso8601String(),
                'decided_at' => $a->decided_at?->toIso8601String(),
            ])->all(),
            'account_status_history' => AccountStatusHistory::where('user_id', $user->id)->orderBy('created_at')->get()->map(fn (AccountStatusHistory $h) => [
                'from' => $h->from_status,
                'to' => $h->to_status,
                'reason' => $h->reason,
                'until' => $h->until?->toIso8601String(),
                'at' => $h->created_at?->toIso8601String(),
            ])->all(),
            // Réservations faites pour un client du comptoir exclues : ce sont les données de ce client.
            'bookings_as_organizer' => Booking::with('court', 'items.product', 'players')->where('organizer_id', $user->id)->whereNull('walk_in_name')
                ->orderBy('starts_at')->get()->map(fn (Booking $b) => [
                    ...$booking($b),
                    'price_cents' => $b->price_cents,
                    'vat_rate' => (float) $b->vat_rate,
                    'cancelled_at' => $b->cancelled_at?->toIso8601String(),
                    'items' => $b->items->map(fn ($i) => ['name' => $i->product->name, 'quantity' => $i->quantity, 'unit_price_cents' => $i->unit_price_cents])->all(),
                    // Le nombre de partenaires, jamais leur identité.
                    'partners' => $b->players->where('is_organizer', false)->count(),
                    'my_share_cents' => $b->players->firstWhere('is_organizer', true)?->share_cents,
                ])->all(),
            'invitations' => BookingService::invitationsOf(BookingPlayer::with('booking.court'), $user)->get()
                ->sortBy('booking.starts_at')->values()->map(fn (BookingPlayer $p) => [
                    'booking' => $booking($p->booking),
                    'share_cents' => $p->share_cents,
                    'share_status' => $p->status,
                ])->all(),
            'payments' => $payments->map(fn (Payment $p) => [
                'booking' => $p->booking->public_id,
                'amount_cents' => $p->amount_cents,
                'method' => $p->method,
                'status' => $p->status,
                'paid_at' => $p->paid_at?->toIso8601String(),
            ])->all(),
            'invoices' => $invoices->map(fn (Invoice $i) => ['number' => $i->number, 'issued_at' => $i->issued_at->toIso8601String(), 'total_cents' => $i->total_cents])->all(),
            'credit_notes' => CreditNote::whereIn('invoice_id', $invoices->pluck('id'))->orderBy('issued_at')->get()
                ->map(fn (CreditNote $n) => ['number' => $n->number, 'issued_at' => $n->issued_at->toIso8601String(), 'total_cents' => $n->total_cents])->all(),
            'store_credits' => StoreCredit::where('user_id', $user->id)->orderBy('created_at')->get()->map(fn (StoreCredit $c) => [
                'amount_cents' => $c->amount_cents,
                'remaining_cents' => $c->remaining_cents,
                'origin' => $c->origin,
                'created_at' => $c->created_at?->toIso8601String(),
                'expires_at' => $c->expires_at->toIso8601String(),
            ])->all(),
            'waitlist' => WaitlistEntry::with('booking.court')->where('user_id', $user->id)->get()->map(fn (WaitlistEntry $w) => [
                'booking' => $booking($w->booking),
                'joined_at' => $w->created_at?->toIso8601String(),
            ])->all(),
        ];
        activity('account')->causedBy($user)->performedOn($user)->event('data-exported')->log('Export des données personnelles');

        return response()->json($data, 200, ['Content-Disposition' => 'attachment; filename="padelbxl-mes-donnees.json"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
