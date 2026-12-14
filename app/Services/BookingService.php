<?php

namespace App\Services;

use App\Exceptions\BookingException;
use App\Models\AccessPass;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingPlayer;
use App\Models\Chargeback;
use App\Models\Court;
use App\Models\CourtClosure;
use App\Models\CreditNote;
use App\Models\FraudFlag;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Notifications\AccessPassLink;
use App\Notifications\BookingConfirmed;
use App\Notifications\GuaranteeDeclined;
use App\Notifications\MatchCancelled;
use App\Notifications\MatchMoved;
use App\Notifications\MatchReminder;
use App\Notifications\ShareDeclined;
use App\Notifications\ShareInvitation;
use App\Notifications\ShareReminder;
use App\Notifications\SlotFreed;
use App\Notifications\SpotAvailable;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class BookingService
{
    public const HOLD_MINUTES = 10;

    public const MAX_ACTIVE = 3;

    // Motif de l'historique posé par expireHolds quand les dix minutes passent sans paiement.
    private const HOLD_TIMEOUT = 'Dix minutes sans paiement.';

    /** Compteur d'annulations : au-delà de trois en trente jours, le gérant est prévenu. Rien n'est bloqué (RGPD, art. 22). */
    public const CANCELLATIONS_BEFORE_FLAG = 3;

    /** F31 : au-delà de trois absences en trois mois, le gérant est prévenu. Rien n'est bloqué non plus. */
    public const NO_SHOWS_BEFORE_FLAG = 3;

    public const FREE_CANCELLATION_HOURS = 24;

    /** Invitations par organisateur, par jour et par sport : quatre parties partagées (12 au padel, 36 au foot), pas un relais d'e-mails. */
    public const MAX_SHARED_GAMES_PER_DAY = 4;

    /** Espaces des verrous PostgreSQL de transaction (pg_advisory_xact_lock), libérés au commit. */
    private const LOCK_COURT = 1;

    private const LOCK_PLAYER = 2;

    public function __construct(private SlotService $slots, private StoreCreditService $credits, private StripePayments $stripe)
    {
    }

    /**
     * F9 : ce que la carte paiera à la confirmation, calculé avant d'ouvrir la page de Stripe :
     * part de l'organisateur (les centimes indivisibles lui restent, comme dans splitShares) et articles, moins l'avoir.
     *
     * @param  array<int, int>  $items
     */
    public function cardAmount(Booking $booking, User $user, array $items, int $guests, int $openSpots): int
    {
        $sport = $booking->court->sport;
        // Places ouvertes hors padel : splitShares les refusera, rien ne doit partir chez Stripe.
        if ($openSpots > 0 && $sport !== 'padel') {
            return 0;
        }
        $others = $guests + $openSpots;
        $total = $booking->price_cents - intdiv($booking->price_cents, $others + 1) * $others;
        $items = array_filter($items);
        foreach (Product::whereIn('id', array_keys($items))->where('is_active', true)->get() as $product) {
            // Article d'un autre sport : reserveItems le refusera, même raison.
            if ($product->sport !== null && $product->sport !== $sport) {
                return 0;
            }
            $total += $product->price_cents * $items[$product->id];
        }

        return max(0, $total - StoreCreditService::balance($user));
    }

    // F9 : montants que la carte paiera sur la page de Stripe. 0 quand l'avoir couvre tout, ou quand la demande sera
    // refusée de toute façon : elle passe alors par le chemin direct, qui refuse sans rien encaisser.

    /** Part de ce joueur invité, moins son avoir. */
    public function shareAmount(Booking $booking, User $user): int
    {
        $player = self::invitedPlayer($booking, $user);
        if ($player === null || $player->status !== 'invited' || $booking->status !== 'confirmed' || ! $booking->starts_at->isFuture()) {
            return 0;
        }

        return max(0, $player->share_cents - StoreCreditService::balance($user));
    }

    /** Part d'une place ouverte encore libre, moins l'avoir. */
    public function openSpotAmount(Booking $booking, User $user): int
    {
        if (! self::openMatches()->whereKey($booking->id)->exists() || $booking->organizer_id === $user->id || self::invitedPlayer($booking, $user) !== null) {
            return 0;
        }
        $share = $booking->players()->where('is_organizer', false)->whereNull('user_id')->whereNull('guest_email')->where('status', 'invited')->value('share_cents');

        return $share === null ? 0 : max(0, (int) $share - StoreCreditService::balance($user));
    }

    /** F14 : supplément que l'organisateur paie pour un déplacement permis, moins son avoir ; 0 si sa part ne monte pas. */
    public function moveAmount(Booking $booking, User $user, Court $court, CarbonImmutable $startUtc): int
    {
        $rule = $this->slots->priceFor($startUtc, $court->sport);
        $movable = $booking->organizer_id === $user->id && $booking->walk_in_name === null && $booking->status === 'confirmed'
            && now()->lte($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS)) && $booking->court->sport === $court->sport
            && ! (self::shared($booking) && now()->gt($startUtc->subHours(self::FREE_CANCELLATION_HOURS)));
        if ($rule === null || ! $movable) {
            return 0;
        }
        $players = $booking->players()->get();
        $organizer = $players->firstWhere('is_organizer', true);
        $share = self::movedShares($players, $this->slots->priceCents($rule, $startUtc))[$organizer->id];

        return max(0, $share - $organizer->share_cents - StoreCreditService::balance($user));
    }

    /** Sérialise ce qui touche au planning d'un terrain : réservations et fermetures. À appeler dans une transaction. */
    public static function lockCourt(int $courtId): void
    {
        DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [self::LOCK_COURT, $courtId]);
    }

    /** Sérialise les réservations d'un même joueur (plafond de trois). À appeler dans une transaction, après lockCourt. */
    public static function lockPlayer(int $userId): void
    {
        DB::select('select pg_advisory_xact_lock(?::int, ?::int)', [self::LOCK_PLAYER, $userId]);
    }

    /** Libère les créneaux bloqués dont les dix minutes sont écoulées. */
    public function expireHolds(): int
    {
        $ids = Booking::where('status', 'pending_payment')->where('hold_expires_at', '<', now())->pluck('id');
        $expired = 0;
        foreach ($ids as $id) {
            // Un paiement a pu se terminer entre la recherche et ici : on relit la ligne sous verrou avant d'expirer.
            $expired += DB::transaction(function () use ($id) {
                $booking = Booking::whereKey($id)->lockForUpdate()->first();
                if ($booking === null || $booking->status !== 'pending_payment' || ! $booking->hold_expires_at?->isPast()) {
                    return 0;
                }
                $this->transition($booking, 'expired', self::HOLD_TIMEOUT);

                return 1;
            });
        }

        return $expired;
    }

    /**
     * F31 : une réservation confirmée dont le créneau est fini sans aucun passage à la borne devient manquée.
     * Le client du comptoir n'a pas de QR code : sa réservation n'est jamais manquée.
     */
    public function markMissed(): int
    {
        $ids = Booking::where('status', 'confirmed')->whereNull('walk_in_name')->where('ends_at', '<=', now())->pluck('id');
        $missed = 0;
        foreach ($ids as $id) {
            // Un passage tardif à la borne a pu arriver entre la recherche et ici : on relit la ligne sous verrou.
            $missed += DB::transaction(function () use ($id) {
                $booking = Booking::whereKey($id)->lockForUpdate()->first();
                if ($booking === null || $booking->status !== 'confirmed') {
                    return 0;
                }
                $this->transition($booking, 'missed', 'Aucun passage à la borne pendant le créneau.');

                return 1;
            });
        }
        $this->flagNoShows();

        return $missed;
    }

    /**
     * F31 : au-delà de trois absences en trois mois, le joueur est signalé au gérant. Le système signale seulement (RGPD, art. 22).
     * Une absence, c'est le QR code d'un joueur jamais scanné pendant une partie finie : un joueur passé ne couvre pas les autres.
     */
    private function flagNoShows(): void
    {
        $since = now()->subMonths(3);
        $absent = DB::table('booking_players')
            ->join('bookings', 'bookings.id', '=', 'booking_players.booking_id')
            ->join('access_passes', 'access_passes.booking_player_id', '=', 'booking_players.id')
            ->whereNotNull('booking_players.user_id')
            ->whereIn('bookings.status', ['used', 'missed'])->where('bookings.ends_at', '>', $since)
            ->whereNull('access_passes.used_at')->whereNull('access_passes.revoked_at')
            ->groupBy('booking_players.user_id')->havingRaw('count(*) > ?', [self::NO_SHOWS_BEFORE_FLAG])
            ->selectRaw('booking_players.user_id, count(*) as absences')->get();
        foreach ($absent as $row) {
            // Un seul signalement par période : classé, il ne revient pas à chaque nouvelle absence.
            if (! FraudFlag::where('user_id', $row->user_id)->where('type', 'no_show')->where('created_at', '>', $since)->exists()) {
                FraudFlag::create(['user_id' => $row->user_id, 'type' => 'no_show', 'details' => sprintf('%d absences en trois mois, sans passage à la borne.', $row->absences)]);
            }
        }
    }

    /** @param array{walk_in_name: string, walk_in_contact: string}|null $walkIn client du comptoir, sans compte */
    public function hold(User $user, Court $court, CarbonImmutable $startUtc, ?array $walkIn = null): Booking
    {
        if ($user->status !== 'active' || $user->email_verified_at === null) {
            throw new BookingException(__('Votre compte doit être actif et votre e-mail confirmé pour réserver.'));
        }
        if (! in_array(Clock::local($startUtc)->format('H:i'), Clock::slots($court->sport), true) || ! $startUtc->isFuture() || $startUtc->gt(now()->addDays(30))) {
            throw new BookingException(__('Ce créneau n’existe pas ou n’est plus réservable.'));
        }
        $rule = $this->slots->priceFor($startUtc, $court->sport);
        if ($rule === null || ! $court->is_active) {
            throw new BookingException(__('Ce terrain n’est pas réservable à cette heure.'));
        }
        $end = $startUtc->addMinutes(Clock::slotMinutes($court->sport));

        $this->expireHolds();

        return DB::transaction(function () use ($user, $court, $startUtc, $end, $rule, $walkIn) {
            // Verrous dans un ordre fixe (terrain puis joueur) : une fermeture et une réservation du même terrain,
            // ou deux réservations du même joueur, passent l'une après l'autre.
            self::lockCourt($court->id);
            self::lockPlayer($user->id);
            if (CourtClosure::where('court_id', $court->id)->where('starts_at', '<', $end)->where('ends_at', '>', $startUtc)->exists()) {
                throw new BookingException(__('Ce terrain est fermé sur ce créneau.'));
            }
            // La limite de trois réservations vise un joueur, pas le gérant qui encode pour des clients au comptoir.
            $active = Booking::where('organizer_id', $user->id)->whereNull('walk_in_name')->whereIn('status', ['pending_payment', 'confirmed'])->where('starts_at', '>', now())->count();
            if ($walkIn === null && $active >= self::MAX_ACTIVE) {
                throw new BookingException(__('Vous avez déjà trois réservations à venir.'));
            }
            try {
                // Point de sauvegarde : un refus de la contrainte ne casse pas la transaction englobante.
                $booking = DB::transaction(fn () => Booking::create([
                    'public_id' => (string) Str::uuid(),
                    'court_id' => $court->id,
                    'organizer_id' => $user->id,
                    'pricing_rule_id' => $rule->id,
                    'starts_at' => $startUtc,
                    'ends_at' => $end,
                    'status' => 'pending_payment',
                    'price_cents' => $this->slots->priceCents($rule, $startUtc),
                    'vat_rate' => $rule->vat_rate,
                    'hold_expires_at' => now()->addMinutes(self::HOLD_MINUTES),
                    ...($walkIn ?? []),
                ]));
            } catch (QueryException $e) {
                // 23P01 : la contrainte d'exclusion refuse un chevauchement.
                if ($e->getCode() === '23P01') {
                    throw new BookingException(__('Créneau indisponible. Il vient d’être réservé par quelqu’un d’autre.'));
                }
                throw $e;
            }
            BookingPlayer::create(['booking_id' => $booking->id, 'user_id' => $user->id, 'is_organizer' => true, 'share_cents' => $booking->price_cents, 'status' => 'invited']);
            $this->history($booking, null, 'pending_payment', 'Réservation créée.', $user->id);

            return $booking;
        });
    }

    /**
     * Réservation au comptoir : créneau bloqué puis payé sur place (espèces ou terminal) dans la même transaction,
     * donc jamais de créneau à moitié réservé si le paiement échoue.
     */
    public function counter(User $staff, Court $court, CarbonImmutable $startUtc, string $name, string $contact, string $method): Booking
    {
        return DB::transaction(function () use ($staff, $court, $startUtc, $name, $contact, $method) {
            $booking = $this->hold($staff, $court, $startUtc, ['walk_in_name' => $name, 'walk_in_contact' => $contact]);

            return $this->confirmPayment($booking, $staff, [], $method);
        });
    }

    /**
     * Paiement simulé de l'alpha. En production, la confirmation viendra de la notification signée de Stripe.
     *
     * @param  array<int, int>  $items  quantité par identifiant d'article
     * @param  list<string>  $guests  e-mails des joueurs qui paient leur part, trois au plus
     * @param  int  $openSpots  places proposées aux autres membres du club, en plus des invités
     * @param  string|null  $reference  F9 : paiement Stripe déjà encaissé (pi_…) ; null, paiement simulé
     * @param  string|null  $guaranteeMethod  F9 : carte Stripe gardée en garantie d'un prix partagé
     * @param  int|null  $received  F9 : montant que Stripe a encaissé ; la commande doit tomber juste, avoir compris
     */
    public function confirmPayment(Booking $booking, User $user, array $items = [], string $method = 'card', array $guests = [], int $openSpots = 0, ?string $reference = null, ?string $guaranteeMethod = null, ?int $received = null): Booking
    {
        return DB::transaction(function () use ($booking, $user, $items, $method, $guests, $openSpots, $reference, $guaranteeMethod, $received) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($user->status !== 'active') {
                throw new BookingException(__('Votre compte est suspendu. Le paiement est refusé.'));
            }
            if ($booking->status !== 'pending_payment' || $booking->hold_expires_at?->isPast()) {
                throw new BookingException(__('Les dix minutes sont écoulées. Le créneau a été libéré, rien n’a été débité.'));
            }
            $player = $booking->players()->where('is_organizer', true)->firstOrFail();
            if ($guests !== [] || $openSpots > 0) {
                $this->splitShares($booking, $player, $user, $guests, $openSpots);
                // F10 : avec Stripe, la garantie se débite sur la carte enregistrée. L'avoir seul ne répond pas des parts des autres.
                if ($guaranteeMethod === null && $this->stripe->enabled()) {
                    throw new BookingException(__('Un prix partagé se garantit par une carte enregistrée.'));
                }
                // L'organisateur a accepté la garantie avant de payer ; avec Stripe, sa carte est enregistrée pour la débiter.
                $booking->update(['guarantee_accepted_at' => now(), 'guarantee_payment_method_id' => $guaranteeMethod]);
            }
            $lines = [$this->courtLine($booking, $player)];
            foreach ($this->reserveItems($booking, array_filter($items)) as $item) {
                $lines[] = ['label' => $item->product->name, 'quantity' => $item->quantity, 'unit' => $item->unit_price_cents, 'vat' => (float) $item->vat_rate];
            }
            // Au comptoir, le membre du personnel encaisse : aucun avoir n'entre en jeu.
            $payment = $this->charge($booking, $player, $user, $lines, $method, useCredit: $method === 'card', reference: $reference, received: $received);
            $player->update(['status' => 'paid']);
            $booking->update(['hold_expires_at' => null]);
            $this->transition($booking, 'confirmed', 'Paiement reçu.', $user->id);
            // F16 : e-mail de confirmation. Un ticket du comptoir reçoit déjà son lien vers le QR code.
            if ($booking->walk_in_name === null) {
                self::mailAfterCommit(fn () => $user->notify((new BookingConfirmed($booking, $payment->amount_cents))->locale($user->locale ?? app()->getLocale())));
            }

            return $booking->fresh();
        });
    }

    /** Un joueur invité règle sa part : il reçoit sa propre facture et son propre QR code. */
    public function payShare(Booking $booking, User $user, ?string $reference = null, ?int $received = null): BookingPlayer
    {
        return DB::transaction(function () use ($booking, $user, $reference, $received) {
            // Le verrou sur la réservation sérialise ce paiement avec la garantie de l'organisateur.
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $player = self::invitedPlayer($booking, $user) ?? throw new BookingException(__('Cette invitation n’existe pas.'));
            if ($player->status !== 'invited') {
                throw new BookingException(__('Votre part est déjà réglée.'));
            }
            if ($booking->status !== 'confirmed' || ! $booking->starts_at->isFuture()) {
                throw new BookingException(__('Cette partie n’accepte plus de paiement.'));
            }
            if ($user->status !== 'active') {
                throw new BookingException(__('Votre compte est suspendu. Le paiement est refusé.'));
            }
            if ($user->email_verified_at === null) {
                throw new BookingException(__('Votre compte doit être actif et votre e-mail confirmé pour réserver.'));
            }
            // Une invitation envoyée à une adresse sans compte est rattachée au compte créé ensuite avec cette adresse.
            $player->update(['user_id' => $user->id]);
            $this->charge($booking, $player, $user, [$this->courtLine($booking, $player)], 'card', useCredit: true, reference: $reference, received: $received);
            $player->update(['status' => 'paid']);

            return $player->fresh();
        });
    }

    /**
     * Carte de garantie : à 24 h du match, l'organisateur paie les parts encore impayées.
     * C'est le moment où une annulation cesse d'être remboursée, le club ne porte donc jamais le risque.
     */
    public function chargeUnpaidShares(): int
    {
        $ids = BookingPlayer::where('status', 'invited')->where('is_organizer', false)
            // Après le passage à la borne (used), la part reste due : la garantie la reprend, sinon un signal remonte.
            // Un jour après la fin du match, la carte n'est plus retentée : le gérant règle la part lui-même.
            ->whereHas('booking', fn ($q) => $q->whereIn('status', ['confirmed', 'used'])->where('starts_at', '<=', now()->addHours(self::FREE_CANCELLATION_HOURS))
                ->where('ends_at', '>', now()->subDay()))
            ->pluck('id');
        $charged = 0;
        foreach ($ids as $id) {
            try {
                $charged += DB::transaction(function () use ($id) {
                    $booking = Booking::whereKey(BookingPlayer::whereKey($id)->value('booking_id'))->lockForUpdate()->firstOrFail();
                    $player = BookingPlayer::findOrFail($id);
                    // Relu sous verrou : le joueur a pu payer entre la recherche et le verrou.
                    if ($player->status !== 'invited' || ! in_array($booking->status, ['confirmed', 'used'], true)) {
                        return 0;
                    }
                    $this->coverByOrganizer($booking, $player, guarantee: true);

                    return 1;
                });
            } catch (BookingException $e) {
                // F9 : carte de garantie refusée. Les autres parts sont quand même débitées. Au passage suivant, la même clé
                // d'idempotence fait rejouer le refus par Stripe : la carte n'est pas redébitée en boucle. L'organisateur,
                // prévenu une fois, règle la part lui-même ; après le match, un signalement remonte au gérant.
                report($e);
                $this->guaranteeDeclined($id);
            }
        }

        return $charged;
    }

    /**
     * F10 : rappel à 48 h. Chaque invité dont la part reste impayée reçoit un seul e-mail, avant le débit de la garantie à 24 h.
     */
    public function remindUnpaidShares(): int
    {
        $players = BookingPlayer::with('booking.court', 'user')->where('status', 'invited')->where('is_organizer', false)->whereNull('reminded_at')
            // F21 : un membre peut refuser ce rappel dans son profil ; un invité sans compte le reçoit toujours.
            ->where(fn ($q) => $q->whereNull('user_id')->orWhereHas('user', fn ($u) => $u->where('remind_share', true)))
            ->whereHas('booking', fn ($q) => $q->where('status', 'confirmed')
                ->where('starts_at', '<=', now()->addHours(48))
                ->where('starts_at', '>', now()->addHours(self::FREE_CANCELLATION_HOURS)))
            ->get();
        foreach ($players as $player) {
            $player->update(['reminded_at' => now()]);
            $mail = (new ShareReminder($player->booking, $player->share_cents))->locale($player->user?->locale ?? app()->getLocale());
            // Un e-mail qui échoue est journalisé : le rappel n'est pas retenté, la garantie reste le filet.
            try {
                $player->user ? $player->user->notify($mail) : Notification::route('mail', $player->guest_email)->notify($mail);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $players->count();
    }

    /**
     * F16 : rappel du match entre 30 h et 24 h avant, tant que l'annulation est encore gratuite.
     * Six heures de marge : le serveur gratuit dort quand personne ne visite le site.
     * Chaque joueur le reçoit une fois, sauf le membre qui l'a refusé dans son profil (F21).
     */
    public function remindMatches(): int
    {
        $players = BookingPlayer::with('booking.court', 'user')->whereIn('status', ['invited', 'paid', 'covered'])->whereNull('match_reminded_at')
            ->where(fn ($q) => $q->whereNotNull('guest_email')->whereNull('user_id')
                ->orWhereHas('user', fn ($u) => $u->where('remind_match', true)))
            ->whereHas('booking', fn ($q) => $q->where('status', 'confirmed')
                ->where('starts_at', '<=', now()->addHours(self::FREE_CANCELLATION_HOURS + 6))
                ->where('starts_at', '>', now()->addHours(self::FREE_CANCELLATION_HOURS)))
            ->get();
        foreach ($players as $player) {
            $player->update(['match_reminded_at' => now()]);
            $mail = (new MatchReminder($player->booking))->locale($player->user?->locale ?? app()->getLocale());
            // Comme pour la part : un e-mail qui échoue est journalisé, il n'est pas renvoyé.
            try {
                $player->user ? $player->user->notify($mail) : Notification::route('mail', $player->guest_email)->notify($mail);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $players->count();
    }

    /**
     * F10 : l'organisateur règle lui-même une part que sa carte de garantie n'a pas pu payer, sur la page de Stripe
     * (ou en paiement simulé sans Stripe).
     */
    public function coverShare(Booking $booking, BookingPlayer $player, ?string $reference = null, ?int $received = null): void
    {
        DB::transaction(function () use ($booking, $player, $reference, $received) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $player = BookingPlayer::whereKey($player->id)->where('booking_id', $booking->id)->firstOrFail();
            if (! self::coverable($booking, $player)) {
                throw new BookingException(__('Cette part ne peut plus être réglée.'));
            }
            $this->coverByOrganizer($booking, $player, guarantee: false, reference: $reference, received: $received);
        });
    }

    /** Part que l'organisateur peut régler lui-même : encore impayée après le passage de la garantie, avant le début du match. */
    public static function coverable(Booking $booking, BookingPlayer $player): bool
    {
        return ! $player->is_organizer && $player->status === 'invited' && $booking->status === 'confirmed'
            && now()->gt($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS)) && $booking->starts_at->isFuture();
    }

    /** La part passe à l'organisateur : débit sur sa carte (garantie ou page de Stripe), puis QR code pour l'invité sans compte. */
    private function coverByOrganizer(Booking $booking, BookingPlayer $player, bool $guarantee, ?string $reference = null, ?int $received = null): void
    {
        $this->charge($booking, $player, $booking->organizer, [$this->courtLine($booking, $player)], 'card', reference: $reference, guarantee: $guarantee, received: $received);
        $player->update(['status' => 'covered']);
        if ($player->user_id === null && $player->guest_email !== null) {
            self::mailAfterCommit(fn () => Notification::route('mail', $player->guest_email)->notify(new AccessPassLink($player)));
        }
    }

    /**
     * F10 : carte de garantie refusée. L'organisateur est prévenu une fois et règle la part depuis sa réservation.
     * Le match commencé, une part encore impayée devient un signal « paiement en retard » ; le match n'est pas annulé.
     */
    private function guaranteeDeclined(int $playerId): void
    {
        $player = BookingPlayer::with('booking.organizer', 'booking.court')->find($playerId);
        if ($player === null || $player->status !== 'invited') {
            return;
        }
        $booking = $player->booking;
        if (! $booking->starts_at->isFuture()) {
            FraudFlag::firstOrCreate(['user_id' => $booking->organizer_id, 'type' => 'late_payment', 'details' => sprintf(
                'Part de %s € impayée pour la réservation %s : la carte de garantie a été refusée.',
                number_format($player->share_cents / 100, 2, ',', ' '),
                $booking->public_id
            )]);

            return;
        }
        if (Cache::add('guarantee-declined:' . $playerId, true, now()->addDay())) {
            $organizer = $booking->organizer;
            self::mailAfterCommit(fn () => $organizer->notify((new GuaranteeDeclined($booking, $player->share_cents))->locale($organizer->locale ?? app()->getLocale())));
        }
    }

    /** Ligne invitée de ce joueur sur la réservation, retrouvée par son compte ou par l'adresse invitée. */
    public static function invitedPlayer(Booking $booking, User $user): ?BookingPlayer
    {
        return self::invitationsOf($booking->players()->getQuery(), $user)->first();
    }

    /**
     * Restreint aux invitations de ce joueur. L'adresse invitée ne compte que si son e-mail est confirmé :
     * sinon n'importe qui s'inscrirait avec l'adresse d'un autre pour prendre sa place.
     *
     * @param  Builder<BookingPlayer>  $players
     * @return Builder<BookingPlayer>
     */
    public static function invitationsOf(Builder $players, User $user): Builder
    {
        return $players->where('is_organizer', false)->where(fn ($q) => $q->where('user_id', $user->id)
            ->when($user->email_verified_at !== null, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('user_id')->whereRaw('lower(guest_email) = ?', [mb_strtolower($user->email)]))));
    }

    /**
     * Parties ouvertes encore joignables : confirmées, à plus de 24 h, avec au moins une place née ouverte.
     * Après 24 h, la garantie de l'organisateur a payé les places vides : il n'y a plus rien à prendre.
     * Padel seulement : au foot, la place d'un invité qui refuse reste à l'organisateur, payée par sa garantie.
     *
     * @return Builder<Booking>
     */
    public static function openMatches(): Builder
    {
        return Booking::where('status', 'confirmed')->whereNull('walk_in_name')
            ->whereHas('court', fn ($q) => $q->where('sport', 'padel'))
            ->where('starts_at', '>', now()->addHours(self::FREE_CANCELLATION_HOURS))
            ->whereHas('players', fn ($q) => $q->where('is_organizer', false)->whereNull('guest_email'));
    }

    /** Un membre du club prend une place ouverte et paie sa part tout de suite. */
    public function joinOpenMatch(Booking $booking, User $user, ?string $reference = null, ?int $received = null): BookingPlayer
    {
        return DB::transaction(function () use ($booking, $user, $reference, $received) {
            $booking = $this->lockJoinable($booking, $user);
            $spot = $booking->players()->where('is_organizer', false)->whereNull('user_id')->whereNull('guest_email')
                ->where('status', 'invited')->lockForUpdate()->first()
                ?? throw new BookingException(__('Cette partie est complète. Inscrivez-vous sur la liste d’attente.'));
            $spot->forceFill(['user_id' => $user->id, 'joined_at' => now()])->save();
            $this->charge($booking, $spot, $user, [$this->courtLine($booking, $spot)], 'card', useCredit: true, reference: $reference, received: $received);
            $spot->update(['status' => 'paid']);
            WaitlistEntry::where('booking_id', $booking->id)->where('user_id', $user->id)->delete();

            return $spot->fresh();
        });
    }

    public function joinWaitlist(Booking $booking, User $user): WaitlistEntry
    {
        return DB::transaction(function () use ($booking, $user) {
            $booking = $this->lockJoinable($booking, $user);
            if ($booking->players()->where('is_organizer', false)->whereNull('user_id')->whereNull('guest_email')->where('status', 'invited')->exists()) {
                throw new BookingException(__('Une place est encore libre : prenez-la directement.'));
            }

            return WaitlistEntry::firstOrCreate(['booking_id' => $booking->id, 'user_id' => $user->id]);
        });
    }

    public function leaveWaitlist(Booking $booking, User $user): void
    {
        WaitlistEntry::where('booking_id', $booking->id)->where('user_id', $user->id)->delete();
    }

    /**
     * Un invité refuse avant 24 h : au padel, sa place devient ouverte et la liste d'attente est prévenue.
     * Au foot, la place n'est pas ouverte (openMatches) : la garantie de l'organisateur la paie à 24 h, et il en est prévenu.
     * Après 24 h, la garantie a déjà payé sa part et la place n'est plus à rendre.
     */
    public function declineShare(Booking $booking, User $user): void
    {
        DB::transaction(function () use ($booking, $user) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $player = self::invitedPlayer($booking, $user) ?? throw new BookingException(__('Cette invitation n’existe pas.'));
            if ($player->status !== 'invited' || $booking->status !== 'confirmed' || now()->gt($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS))) {
                throw new BookingException(__('Cette invitation ne peut plus être refusée.'));
            }
            $email = (string) $player->guest_email;
            $player->update(['user_id' => null, 'guest_email' => null]);
            foreach (WaitlistEntry::with('user')->where('booking_id', $booking->id)->get() as $entry) {
                self::mailAfterCommit(fn () => $entry->user?->notify((new SpotAvailable($booking))->locale($entry->user->locale ?? app()->getLocale())));
            }
            // L'organisateur l'apprend tout de suite, tant qu'il peut encore annuler sans frais.
            $organizer = $booking->organizer;
            self::mailAfterCommit(fn () => $organizer->notify((new ShareDeclined($booking, $email, $player->share_cents))->locale($organizer->locale ?? app()->getLocale())));
        });
    }

    /** Verrouille une partie ouverte et vérifie que ce membre peut y entrer. */
    private function lockJoinable(Booking $booking, User $user): Booking
    {
        $booking = self::openMatches()->whereKey($booking->id)->lockForUpdate()->first()
            ?? throw new BookingException(__('Cette partie n’accepte plus de joueurs.'));
        if ($user->status !== 'active' || $user->email_verified_at === null) {
            throw new BookingException(__('Votre compte doit être actif et votre e-mail confirmé pour réserver.'));
        }
        if ($booking->organizer_id === $user->id || self::invitedPlayer($booking, $user) !== null) {
            throw new BookingException(__('Vous faites déjà partie de cette partie.'));
        }

        return $booking;
    }

    /** @param list<string> $guests */
    private function splitShares(Booking $booking, BookingPlayer $organizer, User $user, array $guests, int $openSpots): void
    {
        $guests = array_values(array_unique(array_map(fn ($e) => mb_strtolower(trim($e)), $guests)));
        $others = count($guests) + $openSpots;
        $max = $booking->court->maxPlayers();
        if ($booking->walk_in_name !== null || $openSpots < 0 || $others > $max - 1 || in_array(mb_strtolower($user->email), $guests, true)) {
            throw new BookingException(__('Invitez au plus :count autres joueurs, sans vous compter.', ['count' => $max - 1]));
        }
        // L'appel aux joueurs repose sur le niveau de padel (1 à 7) : au foot, le prix se partage par invitation seulement.
        if ($openSpots > 0 && $booking->court->sport !== 'padel') {
            throw new BookingException(__('Les places ouvertes aux membres concernent seulement le padel.'));
        }
        if (now()->gt($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS))) {
            throw new BookingException(__('Le prix ne se partage que pour un match dans plus de 24 h.'));
        }
        // Seules les adresses e-mail comptent : une place ouverte n'envoie aucun message.
        // Compté par sport : un match de foot complet (9 invités) ne mange pas le quota du padel.
        $sport = $booking->court->sport;
        $sentToday = BookingPlayer::where('is_organizer', false)->whereNotNull('guest_email')->where('joined_at', '>', now()->subDay())
            ->whereHas('booking', fn ($q) => $q->where('organizer_id', $user->id)->whereHas('court', fn ($q) => $q->where('sport', $sport)))->count();
        if ($sentToday + count($guests) > self::MAX_SHARED_GAMES_PER_DAY * ($max - 1)) {
            throw new BookingException(__('Vous avez envoyé trop d’invitations aujourd’hui. Réessayez demain.'));
        }
        $share = intdiv($booking->price_cents, $others + 1);
        // Les centimes qui ne se divisent pas restent à l'organisateur.
        $organizer->update(['share_cents' => $booking->price_cents - $share * $others]);
        for ($i = 0; $i < $openSpots; $i++) {
            // Place ouverte : ni compte ni adresse, le premier membre qui paie la prend.
            BookingPlayer::create(['booking_id' => $booking->id, 'user_id' => null, 'guest_email' => null, 'is_organizer' => false, 'share_cents' => $share, 'status' => 'invited']);
        }
        foreach ($guests as $email) {
            // Un compte dont l'e-mail n'est pas confirmé ne prouve pas qu'il possède l'adresse : l'invitation reste alors à l'adresse.
            $invited = User::whereRaw('lower(email) = ?', [$email])->whereNotNull('email_verified_at')->first();
            BookingPlayer::create([
                // guest_email garde toujours l'adresse tapée : c'est la seule que l'organisateur reverra.
                'booking_id' => $booking->id, 'user_id' => $invited?->id, 'guest_email' => $email,
                'is_organizer' => false, 'share_cents' => $share, 'status' => 'invited',
            ]);
            // Envoyé seulement si le paiement aboutit : une transaction annulée n'invite personne.
            self::mailAfterCommit(function () use ($booking, $user, $share, $email, $invited) {
                $mail = (new ShareInvitation($booking, strtok($user->name, ' '), $share))->locale($invited?->locale ?? app()->getLocale());
                $invited ? $invited->notify($mail) : Notification::route('mail', $email)->notify($mail);
            });
        }
    }

    private function courtLine(Booking $booking, BookingPlayer $player): array
    {
        return ['label' => $booking->court->name . ' – ' . Clock::local($booking->starts_at)->format('d/m/Y H:i'), 'quantity' => 1, 'unit' => $player->share_cents, 'vat' => (float) $booking->vat_rate];
    }

    /**
     * Encaisse les lignes, émet la facture au nom de celui qui paie et le QR code du joueur.
     *
     * @param  list<array{label: string, quantity: int, unit: int, vat: float}>  $lines
     * @param  string|null  $reference  paiement Stripe déjà encaissé sur la page de paiement
     * @param  bool  $guarantee  débit de la carte de garantie de l'organisateur pour une part restée impayée
     * @param  int|null  $received  montant déjà encaissé par Stripe pour ces lignes
     */
    private function charge(Booking $booking, BookingPlayer $player, User $payer, array $lines, string $method, bool $useCredit = false, ?string $reference = null, bool $guarantee = false, ?int $received = null): Payment
    {
        $amount = array_sum(array_map(fn ($l) => $l['quantity'] * $l['unit'], $lines));
        // F15 : l'avoir du joueur se déduit en priorité ; la carte ne paie que le reste. La garantie n'y touche pas.
        $credits = $useCredit ? $this->credits->lockUsable($payer) : collect();
        $byCredit = min($amount, (int) $credits->sum('remaining_cents'));
        // F9 : avoirs verrouillés, la part de la carte doit égaler ce que Stripe a encaissé. Un avoir utilisé entre-temps
        // ailleurs ferait sinon payer moins que la commande ; la transaction est annulée et le paiement remboursé.
        if ($received !== null && $amount - $byCredit !== $received) {
            throw new BookingException(__('Le montant payé ne correspond plus à la commande.'));
        }
        // F9 : la carte gardée en garantie est débitée chez Stripe, hors session.
        if ($guarantee && $this->stripe->enabled() && $booking->guarantee_payment_method_id !== null) {
            $reference = $this->stripe->chargeGuarantee(
                $payer,
                $booking->guarantee_payment_method_id,
                $amount,
                'Garantie – ' . $lines[0]['label'],
                'guarantee-' . $player->id . '-' . $amount
            );
        }
        // F9 : Stripe actif, une carte n'est jamais débitée « pour de faux ». Sans référence Stripe, seul l'avoir peut
        // payer : sinon la place serait gratuite (part d'invité, partie ouverte, supplément, partie partagée sans carte gardée).
        // En production, Stripe est obligatoire : sans clé, la carte n'est pas simulée, le paiement est refusé.
        if ($method === 'card' && $byCredit < $amount && $reference === null && ($this->stripe->enabled() || app()->isProduction())) {
            throw new BookingException(__('Ce paiement n’est pas encore possible par carte en ligne. Rien n’a été débité.'));
        }
        $payment = Payment::create([
            'booking_id' => $booking->id,
            'booking_player_id' => $player->id,
            // Le client du comptoir n'a pas de compte : son paiement n'a pas de payeur.
            'payer_id' => $booking->walk_in_name === null ? $payer->id : null,
            'method' => $method,
            // Espèces, terminal du club et avoir n'ont pas de référence chez un prestataire de paiement.
            'provider_reference' => $reference ?? ($method === 'card' && $byCredit < $amount ? 'test_' . Str::uuid() : null),
            'amount_cents' => $amount,
            'status' => 'succeeded',
            'paid_at' => now(),
            'is_guarantee_charge' => $guarantee,
        ]);
        $this->credits->spend($credits, $payment, $byCredit);
        // La TVA se calcule ligne par ligne : 6 % sur le terrain, 21 % sur le matériel.
        foreach ($lines as &$l) {
            $l['total'] = $l['quantity'] * $l['unit'];
            $l['net'] = (int) round($l['total'] / (1 + $l['vat'] / 100));
        }
        unset($l);
        $net = array_sum(array_column($lines, 'net'));
        $invoice = Invoice::create([
            'number' => $this->nextNumber('invoice', 'F'),
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'issued_at' => now(),
            'customer_name' => $booking->walk_in_name ?? $payer->name,
            'customer_company' => $booking->walk_in_name ? null : $payer->company_name,
            'customer_vat' => $booking->walk_in_name ? null : $payer->vat_number,
            'customer_address' => $booking->walk_in_name ? null : $payer->billing_address,
            'net_cents' => $net,
            'vat_rate' => $booking->vat_rate,
            'vat_cents' => $amount - $net,
            'total_cents' => $amount,
        ]);
        foreach ($lines as $l) {
            InvoiceLine::create([
                'invoice_id' => $invoice->id, 'label' => $l['label'], 'quantity' => $l['quantity'], 'unit_price_cents' => $l['unit'],
                'vat_rate' => $l['vat'], 'net_cents' => $l['net'], 'vat_cents' => $l['total'] - $l['net'], 'total_cents' => $l['total'],
            ]);
        }
        // Un joueur garde un seul QR code : la garantie qui reprend une part déjà payée ne lui en crée pas un second.
        AccessPass::firstOrCreate(['booking_player_id' => $player->id], [
            'token_hash' => hash('sha256', self::passToken($player)),
            'valid_from' => $booking->starts_at->subMinutes(15),
            'valid_until' => $booking->ends_at,
        ]);

        return $payment;
    }

    /**
     * Rembourse tout ou partie d'un paiement : note de crédit qui renvoie à la facture, puis remboursement.
     * Un montant partiel se répartit entre net et TVA dans la même proportion que la facture (6 % et 21 % mêlés).
     * À appeler dans une transaction.
     *
     * @param  bool  $asCredit  tout rendre en avoir (demande exceptionnelle acceptée en avoir)
     */
    /**
     * @param  float|null  $vatRate  taux de ce qui est rendu, s'il est connu (une baisse du terrain seul)
     * @param  bool  $external  la banque a déjà rendu l'argent (contestation perdue) : la note de crédit le constate, sans appel à Stripe
     */
    public function refund(Payment $payment, int $amount, string $note, string $code, bool $asCredit = false, ?float $vatRate = null, bool $external = false): CreditNote
    {
        // Verrou sur le paiement : deux remboursements simultanés ne peuvent pas dépasser le montant payé.
        $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
        $refundable = self::refundable($payment);
        if ($amount <= 0 || $amount > $refundable) {
            throw new BookingException(__('Ce montant dépasse ce qui reste remboursable sur ce paiement.'));
        }
        $invoice = Invoice::where('payment_id', $payment->id)->firstOrFail();
        // F15 : ce qu'un avoir a payé revient en avoir, le reste retourne au moyen de paiement d'origine.
        $toCredit = $external ? 0 : ($asCredit ? $amount : min($amount, StoreCreditService::creditPart($payment)));
        // F9 : un paiement encaissé par Stripe est remboursé chez Stripe, avant de prendre un numéro de note de crédit :
        // le compteur des numéros reste ainsi verrouillé le moins longtemps possible. Si Stripe refuse, la transaction
        // est annulée et rien n'est noté ; la clé d'idempotence évite un second remboursement si on rejoue.
        // Clé stable d'un essai à l'autre : l'identifiant de la note de crédit change à chaque essai (une séquence ne recule pas).
        $card = $amount - $toCredit;
        $stripeRefund = $card > 0 && ! $external && $this->stripe->enabled() && str_starts_with((string) $payment->provider_reference, 'pi_')
            ? $this->stripe->refund($payment->provider_reference, $card, 'refund-' . $payment->id . '-' . ($payment->amount_cents - $refundable) . '-' . $card)
            : null;
        // Le remboursement qui solde le paiement prend ce qui reste hors TVA : la somme des notes de crédit
        // retombe ainsi au centime près sur la facture, même après plusieurs remboursements partiels.
        // Une note ne compte que pour ce qu'elle a vraiment rendu : la part échouée chez Stripe est retirée.
        // Une baisse du terrain seul porte la TVA du terrain, pas le taux moyen d'une facture avec du matériel.
        $net = match (true) {
            $amount === $refundable => $invoice->net_cents - CreditNote::where('invoice_id', $invoice->id)->get()->sum(function (CreditNote $note) {
                $returned = (int) Refund::where('credit_note_id', $note->id)->where('status', '<>', 'failed')->sum('amount_cents');

                return (int) round($note->net_cents * $returned / $note->total_cents);
            }),
            $vatRate !== null => (int) round($amount / (1 + $vatRate / 100)),
            default => (int) round($invoice->net_cents * $amount / $invoice->total_cents),
        };
        $creditNote = CreditNote::create([
            'number' => $this->nextNumber('credit_note', 'NC'),
            'invoice_id' => $invoice->id,
            'issued_at' => now(),
            'net_cents' => $net,
            'vat_cents' => $amount - $net,
            'total_cents' => $amount,
            'reason' => $note,
        ]);
        // Une seule note de crédit couvre les deux remboursements.
        foreach (['store_credit' => $toCredit, 'original_payment' => $card] as $method => $part) {
            if ($part === 0) {
                continue;
            }
            $stripe = $method === 'original_payment' ? $stripeRefund : null;
            $refund = Refund::create([
                'payment_id' => $payment->id, 'amount_cents' => $part, 'reason' => $code, 'method' => $method,
                'status' => self::refundStatus($stripe?->status), 'credit_note_id' => $creditNote->id, 'stripe_refund_id' => $stripe?->id,
            ]);
            if ($method === 'store_credit') {
                $this->credits->grant(User::findOrFail($payment->payer_id), $part, $asCredit ? 'dispute' : 'refund', $refund);
            }
        }
        self::settleStatus($payment);

        return $creditNote;
    }

    /** Notification de Stripe : un remboursement en attente aboutit ou échoue. Un échec ne compte plus dans le total remboursé. */
    public function refundUpdated(string $stripeRefundId, string $stripeStatus): void
    {
        DB::transaction(function () use ($stripeRefundId, $stripeStatus) {
            $refund = Refund::where('stripe_refund_id', $stripeRefundId)->lockForUpdate()->first();
            if ($refund === null) {
                return;
            }
            // Stripe ne garantit pas l'ordre des notifications. Un remboursement réussi ne repasse pas en attente,
            // et un échec reste un échec.
            $status = self::refundStatus($stripeStatus);
            if ($refund->status === 'failed' || ($refund->status === 'succeeded' && $status === 'pending')) {
                return;
            }
            $refund->update(['status' => $status]);
            $payment = Payment::whereKey($refund->payment_id)->lockForUpdate()->firstOrFail();
            if (in_array($payment->status, ['succeeded', 'partially_refunded', 'refunded'], true)) {
                // Seul un refus de la banque est réessayé. Pendant une contestation bancaire, le gérant tranche.
                if ($stripeStatus === 'failed' && $refund->method === 'original_payment'
                    && ! Chargeback::where('payment_id', $payment->id)->where('status', 'open')->exists()) {
                    $this->replaceFailedRefund($refund, $payment);
                }
                self::settleStatus($payment);
            }
        });
    }

    /** Un remboursement refusé par la banque est réessayé une fois chez Stripe, puis rendu en avoir au payeur. */
    private function replaceFailedRefund(Refund $failed, Payment $payment): void
    {
        $tries = Refund::where('credit_note_id', $failed->credit_note_id)->where('method', 'original_payment')->where('status', 'failed')->count();
        // Stripe injoignable : l'exception annule tout, la notification répond 503 et Stripe la renvoie.
        // La clé d'idempotence empêche alors un second remboursement.
        $stripeRefund = $tries < 2
            ? $this->stripe->refund($payment->provider_reference, $failed->amount_cents, 'refund-retry-' . $failed->id)
            : null;
        $method = $stripeRefund ? 'original_payment' : 'store_credit';
        $refund = Refund::create([
            'payment_id' => $payment->id, 'amount_cents' => $failed->amount_cents, 'reason' => $failed->reason, 'method' => $method,
            'status' => self::refundStatus($stripeRefund?->status), 'credit_note_id' => $failed->credit_note_id, 'stripe_refund_id' => $stripeRefund?->id,
        ]);
        if ($method === 'store_credit') {
            $this->credits->grant(User::findOrFail($payment->payer_id), $failed->amount_cents, 'refund', $refund);
        }
    }

    /** F9 : état d'un remboursement selon Stripe. Sans Stripe (avoir, comptoir, paiement simulé), il est fait tout de suite. */
    public static function refundStatus(?string $stripeStatus): string
    {
        return match ($stripeStatus) {
            null, 'succeeded' => 'succeeded',
            'failed', 'canceled' => 'failed',
            default => 'pending',
        };
    }

    /** L'état du paiement suit ce qui est rendu ou en cours de l'être ; un remboursement en échec n'y entre pas. */
    private static function settleStatus(Payment $payment): void
    {
        $left = self::refundable($payment);
        $payment->update(['status' => match (true) {
            $left === 0 => 'refunded',
            $left < $payment->amount_cents => 'partially_refunded',
            default => 'succeeded',
        }]);
    }

    /** Ce qui reste remboursable sur un paiement, une fois retirés les remboursements déjà faits. */
    public static function refundable(Payment $payment): int
    {
        return $payment->amount_cents - (int) Refund::where('payment_id', $payment->id)->where('status', '<>', 'failed')->sum('amount_cents');
    }

    /**
     * Rembourse le solde de chaque paiement. Un paiement déjà remboursé en partie (demande exceptionnelle)
     * rend ce qui lui reste, pas son montant de départ. À appeler dans une transaction.
     *
     * @param  iterable<Payment>  $payments
     */
    private function refundRest(iterable $payments, string $note, string $code): int
    {
        $total = 0;
        foreach ($payments as $payment) {
            $rest = self::refundable($payment);
            if ($rest > 0) {
                $this->refund($payment, $rest, $note, $code);
                $total += $rest;
            }
        }

        return $total;
    }

    /**
     * F14 : l'organisateur déplace sa réservation vers un autre créneau libre, au plus tard 24 h avant le match.
     * La même réservation change de créneau : l'ancien est libéré, chaque QR code ne vaut plus que pour le nouveau.
     * La différence de prix est encaissée (l'avoir d'abord) ou remboursée avec une note de crédit.
     */
    public function move(Booking $booking, User $user, Court $court, CarbonImmutable $startUtc, ?string $reference = null, ?int $received = null): Booking
    {
        if (! in_array(Clock::local($startUtc)->format('H:i'), Clock::slots($court->sport), true) || ! $startUtc->isFuture() || $startUtc->gt(now()->addDays(30))) {
            throw new BookingException(__('Ce créneau n’existe pas ou n’est plus réservable.'));
        }
        $rule = $this->slots->priceFor($startUtc, $court->sport);
        if ($rule === null || ! $court->is_active) {
            throw new BookingException(__('Ce terrain n’est pas réservable à cette heure.'));
        }
        $end = $startUtc->addMinutes(Clock::slotMinutes($court->sport));

        return DB::transaction(function () use ($booking, $user, $court, $startUtc, $end, $rule, $reference, $received) {
            // Même ordre de verrous que hold() : le terrain d'arrivée, puis la réservation.
            self::lockCourt($court->id);
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->organizer_id !== $user->id || $booking->walk_in_name !== null || $booking->status !== 'confirmed') {
                throw new BookingException(__('Cette réservation ne peut plus être déplacée.'));
            }
            if (now()->gt($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS))) {
                throw new BookingException(__('Une réservation se déplace au plus tard 24 h avant le match.'));
            }
            if ($booking->court_id === $court->id && $booking->starts_at->equalTo($startUtc)) {
                throw new BookingException(__('C’est déjà le créneau de votre réservation.'));
            }
            // F10 : le prix ne se partage que pour un match dans plus de 24 h, un déplacement non plus.
            if (self::shared($booking) && now()->gt($startUtc->subHours(self::FREE_CANCELLATION_HOURS))) {
                throw new BookingException(__('Le prix ne se partage que pour un match dans plus de 24 h.'));
            }
            // Durée et tarif changent d'un sport à l'autre : une partie de padel ne devient pas un match de foot.
            if ($booking->court->sport !== $court->sport) {
                throw new BookingException(__('Une réservation se déplace sur un terrain du même sport.'));
            }
            if (CourtClosure::where('court_id', $court->id)->where('starts_at', '<', $end)->where('ends_at', '>', $startUtc)->exists()) {
                throw new BookingException(__('Ce terrain est fermé sur ce créneau.'));
            }
            // Le matériel loué suit la partie : il doit rester libre sur le nouveau créneau.
            // Articles verrouillés avant de compter, comme dans reserveItems() : deux déplacements ne prennent pas la même raquette.
            $items = $booking->items()->get();
            $products = Product::whereIn('id', $items->pluck('product_id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                $product = $products[$item->product_id];
                $used = (int) BookingItem::where('product_id', $product->id)
                    ->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::ACTIVE)->where('id', '!=', $booking->id)->where('starts_at', '<', $end)->where('ends_at', '>', $startUtc))
                    ->sum('quantity');
                if ($product->kind === 'rental' && $used + $item->quantity > $product->stock) {
                    throw new BookingException(__('Plus assez de « :product » sur ce créneau : il en reste :left.', ['product' => $product->name, 'left' => max(0, $product->stock - $used)]));
                }
            }
            $from = $booking->court->name . ' – ' . Clock::local($booking->starts_at)->format('d/m/Y H:i');
            $price = $this->slots->priceCents($rule, $startUtc);
            $players = $booking->players()->with('user')->get();
            $shares = self::movedShares($players, $price);
            $organizer = $players->firstWhere('is_organizer', true);
            // F9 : un supplément payé chez Stripe pour un prix qui a baissé depuis (prix flash) n'est pas gardé : il est rendu.
            if ($reference !== null && $shares[$organizer->id] <= $organizer->share_cents) {
                throw new BookingException(__('Le montant payé ne correspond plus à la commande.'));
            }
            try {
                // Point de sauvegarde, comme dans hold() : la contrainte d'exclusion refuse un créneau pris entre-temps.
                DB::transaction(fn () => $booking->update([
                    'court_id' => $court->id, 'pricing_rule_id' => $rule->id, 'starts_at' => $startUtc, 'ends_at' => $end, 'price_cents' => $price, 'vat_rate' => $rule->vat_rate,
                ]));
            } catch (QueryException $e) {
                if ($e->getCode() === '23P01') {
                    throw new BookingException(__('Créneau indisponible. Il vient d’être réservé par quelqu’un d’autre.'));
                }
                throw $e;
            }
            $booking->setRelation('court', $court);
            foreach ($players as $player) {
                $left = $player->share_cents - $shares[$player->id];
                $back = $player->status === 'paid' ? max(0, $left) : 0;
                $player->update(['share_cents' => $shares[$player->id]]);
                // Plus cher : l'organisateur paie le supplément, l'avoir d'abord. Une part encore impayée attend son joueur.
                if ($left < 0 && $player->is_organizer) {
                    $line = $this->courtLine($booking, $player);
                    $this->charge($booking, $player, $user, [[...$line, 'label' => 'Supplément de déplacement : ' . $line['label'], 'unit' => -$left]], 'card', useCredit: true, reference: $reference, received: $received);
                }
                // Moins cher : chacun récupère sa différence sur ses derniers paiements, avec une note de crédit.
                foreach ($this->openPayments($booking)->where('booking_player_id', $player->id)->sortByDesc('id') as $payment) {
                    $part = min($left, self::refundable($payment));
                    if ($part > 0) {
                        $this->refund($payment, $part, 'Réservation déplacée sur un créneau moins cher.', 'cancellation_24h', vatRate: (float) $booking->vat_rate);
                        $left -= $part;
                    }
                }
                // Les partenaires apprennent le nouveau créneau et leur part ; l'organisateur, ce qui lui est remboursé (F16).
                if ($player->is_organizer ? $back > 0 : ($player->user !== null || $player->guest_email !== null)) {
                    self::mailAfterCommit(function () use ($booking, $player, $from, $back) {
                        $mail = (new MatchMoved($booking, $player, $from, $back))->locale($player->user?->locale ?? app()->getLocale());
                        $player->user ? $player->user->notify($mail) : Notification::route('mail', $player->guest_email)->notify($mail);
                    });
                }
            }
            AccessPass::whereIn('booking_player_id', $players->pluck('id'))->update(['valid_from' => $startUtc->subMinutes(15), 'valid_until' => $end]);
            $this->history($booking, 'confirmed', 'confirmed', 'Déplacée depuis ' . $from . '.', $user->id);

            return $booking->fresh();
        });
    }

    /**
     * F10 : après un déplacement, le nouveau prix se partage encore en parts égales, les centimes à l'organisateur.
     * Une part déjà réglée ne monte pas : l'organisateur paie seul ce supplément.
     *
     * @param  Collection<int, BookingPlayer>  $players
     * @return array<int, int> nouvelle part de chaque joueur, par id
     */
    /** Partie au prix partagé : au moins un partenaire invité, qui a payé ou que la garantie a couvert. */
    private static function shared(Booking $booking): bool
    {
        return $booking->players()->where('is_organizer', false)->where('status', '!=', 'withdrawn')->exists();
    }

    private static function movedShares(Collection $players, int $price): array
    {
        $equal = intdiv($price, $players->count());
        $shares = [];
        foreach ($players->where('is_organizer', false) as $player) {
            $shares[$player->id] = $player->status === 'invited' ? $equal : min($player->share_cents, $equal);
        }
        $shares[$players->firstWhere('is_organizer', true)->id] = $price - array_sum($shares);

        return $shares;
    }

    public function cancel(Booking $booking, User $user): Booking
    {
        return DB::transaction(function () use ($booking, $user) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->status !== 'confirmed') {
                throw new BookingException(__('Cette réservation ne peut plus être annulée.'));
            }
            if (! $booking->starts_at->isFuture()) {
                throw new BookingException(__('Le créneau a commencé. Seule une demande exceptionnelle reste possible.'));
            }
            $refundable = now()->lte($booking->starts_at->subHours(self::FREE_CANCELLATION_HOURS));
            if ($refundable) {
                $back = [];
                foreach ($this->openPayments($booking) as $payment) {
                    $back[$payment->payer_id] = ($back[$payment->payer_id] ?? 0) + $this->refundRest([$payment], 'Annulation au moins 24 h avant le match.', 'cancellation_24h');
                }
                $this->restock($booking);
                // Les partenaires n'ont rien décidé : ils apprennent l'annulation et ce qui leur est rendu.
                foreach ($booking->players()->where('is_organizer', false)->whereIn('status', ['invited', 'paid'])->get() as $player) {
                    $this->notifyCancelled($booking, $player, $back[$player->user_id] ?? 0, 'L’organisateur a annulé la partie.');
                }
                // F16 : l'organisateur reçoit aussi l'e-mail de son remboursement. Un ticket du comptoir n'a pas de compte.
                if ($booking->walk_in_name === null) {
                    $this->notifyCancelled($booking, $booking->players()->where('is_organizer', true)->firstOrFail(), $back[$booking->organizer_id] ?? 0, 'Annulation à votre demande.');
                }
            }
            if (! $refundable) {
                // Annulée trop tard : l'organisateur supporte seul le prix du terrain.
                // La garantie encaisse ici les parts impayées, sans attendre la tâche planifiée.
                foreach ($booking->players()->where('is_organizer', false)->where('status', 'invited')->get() as $player) {
                    $this->charge($booking, $player, $booking->organizer, [$this->courtLine($booking, $player)], 'card', guarantee: true);
                    $player->update(['status' => 'covered']);
                    $this->notifyCancelled($booking, $player, 0, 'L’organisateur a annulé la partie.');
                }
                // Un partenaire qui avait payé sa part n'a rien décidé : elle lui est rendue et passe sur la garantie.
                foreach ($booking->players()->where('is_organizer', false)->where('status', 'paid')->get() as $player) {
                    $payments = $this->openPayments($booking)->where('booking_player_id', $player->id)->where('payer_id', '!=', $booking->organizer_id);
                    $back = (int) $payments->sum(fn (Payment $payment) => self::refundable($payment));
                    if ($back === 0) {
                        continue;
                    }
                    // La garantie d'abord : si la carte refuse, le partenaire n'a pas été remboursé chez Stripe pour rien.
                    $this->charge($booking, $player, $booking->organizer, [[...$this->courtLine($booking, $player), 'unit' => $back]], 'card', guarantee: true);
                    $this->refundRest($payments, 'Partie annulée par l’organisateur moins de 24 h avant.', 'organizer_cancellation');
                    $player->update(['status' => 'covered']);
                    $this->notifyCancelled($booking, $player, $back, 'L’organisateur a annulé la partie.');
                }
            }
            $this->close($booking, $refundable ? 'cancelled_refunded' : 'cancelled_unrefunded', $refundable ? 'Annulation au moins 24 h avant.' : 'Annulation moins de 24 h avant.', $user->id);
            if ($booking->walk_in_name === null && $booking->organizer_id === $user->id) {
                $this->flagCancellations($user);
            }

            return $booking->fresh();
        });
    }

    /**
     * Compteur d'annulations (réserver puis annuler en boucle) : au-delà de trois en trente jours, le gérant reçoit un signalement.
     * Un seul par période : un signalement classé ne revient pas à chaque annulation suivante.
     */
    private function flagCancellations(User $user): void
    {
        $since = now()->subDays(30);
        if (FraudFlag::where('user_id', $user->id)->where('type', 'repeated_cancellations')->where('created_at', '>', $since)->exists()) {
            return;
        }
        // Seules comptent ses propres annulations : celles du club ne disent rien du joueur.
        $statuses = Booking::where('organizer_id', $user->id)->whereNull('walk_in_name')->where('cancelled_at', '>', $since)
            ->whereExists(fn ($q) => $q->from('booking_status_histories')->whereColumn('booking_id', 'bookings.id')->where('changed_by', $user->id)
                ->whereIn('to_status', ['cancelled_refunded', 'cancelled_unrefunded']))
            ->pluck('status');
        if ($statuses->count() > self::CANCELLATIONS_BEFORE_FLAG) {
            FraudFlag::create(['user_id' => $user->id, 'type' => 'repeated_cancellations', 'details' => sprintf(
                '%d annulations en 30 jours, dont %d à moins de 24 h du match.',
                $statuses->count(),
                $statuses->filter(fn ($s) => $s === 'cancelled_unrefunded')->count()
            )]);
        }
    }

    /**
     * Annulation décidée par le club : le gérant, une demande exceptionnelle acceptée ou un compte suspendu.
     * Chaque payeur retrouve tout ce qu'il a payé, même à moins de 24 h, et chaque joueur est prévenu.
     *
     * @param  string  $reason  motif gardé dans l'historique
     * @param  string|null  $public  motif envoyé aux joueurs, s'il ne doit pas être le même
     */
    public function cancelByClub(Booking $booking, ?User $staff, string $reason, string $code = 'club_cancellation', ?string $public = null): Booking
    {
        return DB::transaction(function () use ($booking, $staff, $reason, $code, $public) {
            $booking = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->status !== 'confirmed' || ! $booking->starts_at->isFuture()) {
                throw new BookingException(__('Cette réservation ne peut plus être annulée.'));
            }
            $back = [];
            foreach ($this->openPayments($booking) as $payment) {
                $back[$payment->payer_id] = ($back[$payment->payer_id] ?? 0) + $this->refundRest([$payment], 'Annulation par le club.', $code);
            }
            $this->restock($booking);
            $this->close($booking, 'cancelled_refunded', 'Annulée par le club : ' . $reason, $staff?->id);
            foreach ($booking->walk_in_name === null ? $booking->players()->get() : [] as $player) {
                $this->notifyCancelled($booking, $player, $back[$player->user_id] ?? 0, $public ?? $reason);
            }
            // Le client du comptoir n'a pas de compte : prévenu à l'e-mail qu'il a laissé, sinon par le gérant.
            if ($booking->walk_in_name !== null && filter_var($booking->walk_in_contact, FILTER_VALIDATE_EMAIL)) {
                $mail = new MatchCancelled($booking, array_sum($back), $public ?? $reason);
                self::mailAfterCommit(fn () => Notification::route('mail', $booking->walk_in_contact)->notify($mail));
            }

            return $booking->fresh();
        });
    }

    /**
     * Un joueur ne joue plus une partie à venir, par décision du club : sa demande exceptionnelle est acceptée en entier.
     * L'organisateur emporte la partie avec lui, un partenaire libère seulement sa place. À appeler dans une transaction.
     */
    public function withdraw(Booking $booking, User $user, ?User $staff, string $reason, string $code): void
    {
        if ($booking->status !== 'confirmed' || ! $booking->starts_at->isFuture()) {
            return;
        }
        if ($booking->organizer_id === $user->id) {
            $this->cancelByClub($booking, $staff, $reason, $code, 'La partie est annulée par le club.');

            return;
        }
        foreach ($booking->players()->where('is_organizer', false)->where('user_id', $user->id)->whereIn('status', ['invited', 'paid'])->get() as $player) {
            $this->leave($player, $user, $reason, $code);
        }
    }

    /**
     * Compte suspendu ou révoqué (cas limite du T03) : ses QR codes sont désactivés, ses réservations à venir
     * annulées et remboursées, ses places chez les autres libérées. À appeler dans une transaction.
     */
    public function releaseAccount(User $user, ?User $staff): int
    {
        $bookings = Booking::where('organizer_id', $user->id)->whereNull('walk_in_name')->where('status', 'confirmed')->where('starts_at', '>', now())->get();
        foreach ($bookings as $booking) {
            $this->cancelByClub($booking, $staff, 'Compte de l’organisateur suspendu.', 'suspension', 'La partie est annulée par le club.');
        }
        // Un créneau encore bloqué sans paiement est libéré tout de suite.
        foreach (Booking::where('organizer_id', $user->id)->whereNull('walk_in_name')->where('status', 'pending_payment')->get() as $booking) {
            $this->transition($booking, 'expired', 'Compte suspendu.', $staff?->id);
        }
        // Ses places dans les parties des autres : sa part lui est rendue, la partie continue sans lui.
        $places = BookingPlayer::where('user_id', $user->id)->where('is_organizer', false)->whereIn('status', ['invited', 'paid'])
            ->whereHas('booking', fn ($q) => $q->where('status', 'confirmed')->where('starts_at', '>', now()))->get();
        foreach ($places as $player) {
            $this->leave($player, $user, 'Compte suspendu.', 'suspension');
        }
        WaitlistEntry::where('user_id', $user->id)->delete();

        return $bookings->count();
    }

    /** Un partenaire quitte une partie par décision du club : sa part lui est rendue, son QR code désactivé, sa place ne coûte rien à l'organisateur. */
    private function leave(BookingPlayer $player, User $user, string $reason, string $code): void
    {
        $this->refundRest($this->openPayments($player->booking)->where('booking_player_id', $player->id)->where('payer_id', $user->id), $reason, $code);
        AccessPass::where('booking_player_id', $player->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $player->update(['status' => 'withdrawn']);
    }

    /**
     * Paiements d'une réservation sur lesquels il reste quelque chose à rendre.
     *
     * @return Collection<int, Payment>
     */
    private function openPayments(Booking $booking): Collection
    {
        return $booking->payments()->whereIn('status', ['succeeded', 'partially_refunded'])->get();
    }

    /** Remboursés avant le match, les articles vendus n'ont pas été remis : ils reviennent en stock. */
    private function restock(Booking $booking): void
    {
        foreach ($booking->items()->whereHas('product', fn ($q) => $q->where('kind', 'sale'))->get() as $item) {
            Product::whereKey($item->product_id)->increment('stock', $item->quantity);
        }
    }

    /** F30 : contestation bancaire ouverte. Une réservation confirmée est gelée ; la borne refuse alors ses QR codes. À appeler dans une transaction. */
    public function freeze(Booking $booking, string $reason): void
    {
        if ($booking->status === 'confirmed') {
            $this->transition($booking, 'frozen', $reason);
        }
    }

    /** Premier passage validé à la borne : la réservation confirmée devient utilisée, par le même chemin que les autres états. */
    public function markUsed(Booking $booking): void
    {
        if ($booking->status === 'confirmed') {
            $this->transition($booking, 'used', 'Accès validé à la borne.');
        }
    }

    /**
     * F30 : contestation close. Gagnée, la réservation redevient confirmée. Perdue, la banque a rendu ce paiement au joueur :
     * une note de crédit le constate, sans second remboursement chez Stripe, même si le match a déjà eu lieu.
     * Pour un match à venir, la part de l'organisateur emporte la partie (les partenaires sont remboursés) ;
     * celle d'un partenaire ne retire que sa place. À appeler dans une transaction.
     */
    public function thaw(Booking $booking, bool $won, string $reason, ?Payment $disputed = null, int $amount = 0): void
    {
        if (! $won && $disputed !== null) {
            $back = min($amount > 0 ? $amount : PHP_INT_MAX, self::refundable($disputed));
            if ($back > 0) {
                $this->refund($disputed, $back, $reason, 'chargeback', external: true);
            }
        }
        if ($booking->status !== 'frozen') {
            return;
        }
        if ($won) {
            $this->transition($booking, 'confirmed', $reason);

            return;
        }
        $player = $disputed?->booking_player_id ? BookingPlayer::find($disputed->booking_player_id) : null;
        if ($player === null || $disputed->payer_id === $booking->organizer_id) {
            $this->refundRest($this->openPayments($booking), 'Partie annulée : contestation bancaire de l’organisateur.', 'chargeback');
            $this->close($booking, 'cancelled_refunded', $reason, null);

            return;
        }
        AccessPass::where('booking_player_id', $player->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $player->update(['status' => 'withdrawn']);
        $this->transition($booking, 'confirmed', $reason . ' La partie continue sans ce joueur.');
    }

    /** Ferme une réservation annulée : plus aucun QR code ne passe, et le changement d'état est tracé. */
    private function close(Booking $booking, string $status, string $reason, ?int $by): void
    {
        AccessPass::whereIn('booking_player_id', $booking->players()->pluck('id'))->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $booking->update(['cancelled_at' => now()]);
        $this->transition($booking, $status, $reason, $by);
        $this->offerFreedSlot($booking);
    }

    /**
     * F13 : le créneau libéré par une annulation est proposé à la liste d'attente de la partie.
     * Tous les inscrits sont prévenus, le premier qui réserve le créneau le prend. La partie n'existe plus, sa liste non plus.
     */
    private function offerFreedSlot(Booking $booking): void
    {
        $entries = WaitlistEntry::with('user')->where('booking_id', $booking->id)->get();
        WaitlistEntry::where('booking_id', $booking->id)->delete();
        if ($entries->isEmpty() || ! $booking->starts_at->isFuture()) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry->user?->status === 'active') {
                self::mailAfterCommit(fn () => $entry->user->notify((new SlotFreed($booking))->locale($entry->user->locale ?? app()->getLocale())));
            }
        }
    }

    /** Prévient un joueur que sa partie est annulée, dans sa langue, une fois la transaction validée. */
    private function notifyCancelled(Booking $booking, BookingPlayer $player, int $refunded, string $reason): void
    {
        $user = $player->user;
        if ($user === null && $player->guest_email === null) {
            return;
        }
        self::mailAfterCommit(function () use ($booking, $player, $user, $refunded, $reason) {
            $mail = (new MatchCancelled($booking, $refunded, $reason))->locale($user?->locale ?? app()->getLocale());
            $user ? $user->notify($mail) : Notification::route('mail', $player->guest_email)->notify($mail);
        });
    }

    /**
     * E-mail envoyé une fois la transaction validée. Un envoi qui échoue est journalisé : il n'annule pas
     * ce qui vient d'être payé ou annulé, et n'arrête pas les e-mails suivants.
     */
    public static function mailAfterCommit(Closure $send): void
    {
        DB::afterCommit(function () use ($send) {
            try {
                $send();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Réserve les articles demandés pour le créneau. Le stock vaut par créneau : un article loué
     * sur une partie qui chevauche celle-ci n'est pas disponible.
     *
     * @param  array<int, int>  $items
     * @return list<BookingItem>
     */
    private function reserveItems(Booking $booking, array $items): array
    {
        $reserved = [];
        // Verrouiller les articles évite que deux paiements simultanés louent la même raquette.
        $products = Product::whereIn('id', array_keys($items))->where('is_active', true)->lockForUpdate()->get()->keyBy('id');
        foreach ($items as $productId => $quantity) {
            $product = $products->get($productId) ?? throw new BookingException(__('Cet article n’est plus proposé.'));
            // Une raquette ne se loue pas pour le foot : l'article suit le sport du terrain (null = tous les terrains).
            if ($product->sport !== null && $product->sport !== $booking->court->sport) {
                throw new BookingException(__('Cet article n’est pas proposé pour ce sport.'));
            }
            $used = (int) BookingItem::where('product_id', $product->id)
                ->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::ACTIVE)->where('id', '!=', $booking->id)
                    ->where('starts_at', '<', $booking->ends_at)->where('ends_at', '>', $booking->starts_at))
                ->sum('quantity');
            if ($product->kind === 'rental' && $used + $quantity > $product->stock) {
                throw new BookingException(__('Plus assez de « :product » sur ce créneau : il en reste :left.', ['product' => $product->name, 'left' => max(0, $product->stock - $used)]));
            }
            // Un article vendu quitte le stock pour de bon (la ligne est déjà verrouillée plus haut).
            if ($product->kind === 'sale') {
                if ($quantity > $product->stock) {
                    throw new BookingException(__('Plus assez de « :product » en stock : il en reste :left.', ['product' => $product->name, 'left' => $product->stock]));
                }
                $product->decrement('stock', $quantity);
            }
            $reserved[] = BookingItem::create(['booking_id' => $booking->id, 'product_id' => $product->id, 'quantity' => $quantity, 'unit_price_cents' => $product->price_cents, 'vat_rate' => $product->vat_rate])->setRelation('product', $product);
        }

        return $reserved;
    }

    /** Jeton du QR code, recalculable à l'affichage. Seule son empreinte est stockée. */
    public static function passToken(BookingPlayer $player): string
    {
        return hash_hmac('sha256', 'booking-player:' . $player->id, (string) config('app.key'));
    }

    /** Numérotation continue par année : l'upsert verrouille la ligne du compteur jusqu'à la fin de la transaction. */
    private function nextNumber(string $type, string $prefix): string
    {
        // L'année de Bruxelles : un paiement le 1er janvier à 00 h 30 appartient à la nouvelle série.
        $year = (int) now(Clock::ZONE)->format('Y');
        $row = DB::selectOne(
            'INSERT INTO document_sequences (type, year, last_number) VALUES (?, ?, 1)
             ON CONFLICT (type, year) DO UPDATE SET last_number = document_sequences.last_number + 1
             RETURNING last_number',
            [$type, $year]
        );

        return sprintf('%s%d-%06d', $prefix, $year, $row->last_number);
    }

    private function transition(Booking $booking, string $to, string $reason, ?int $by = null): void
    {
        $from = $booking->status;
        $booking->update(['status' => $to]);
        $this->history($booking, $from, $to, $reason, $by);
    }

    private function history(Booking $booking, ?string $from, string $to, string $reason, ?int $by): void
    {
        DB::table('booking_status_histories')->insert([
            'booking_id' => $booking->id, 'from_status' => $from, 'to_status' => $to, 'reason' => $reason, 'changed_by' => $by, 'created_at' => now(),
        ]);
    }
}
