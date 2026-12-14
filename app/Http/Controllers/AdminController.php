<?php

namespace App\Http\Controllers;

use App\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\ClubSetting;
use App\Models\Court;
use App\Models\CourtClosure;
use App\Models\Dispute;
use App\Models\FraudFlag;
use App\Models\PricingRule;
use App\Models\SuspensionAppeal;
use App\Models\User;
use App\Services\AccessService;
use App\Services\AccountStatusService;
use App\Services\BookingService;
use App\Services\Clock;
use App\Services\StoreCreditService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class AdminController extends Controller
{
    private const ROLE_LABELS = ['player' => 'Joueur', 'manager' => 'Gérant', 'admin' => 'Administrateur'];

    // Mêmes libellés que la page « Mes demandes » du joueur.
    private const DECISION_LABELS = ['accepted_full' => 'Acceptée', 'accepted_partial' => 'Acceptée en partie', 'accepted_credit' => 'Acceptée en avoir', 'rejected' => 'Refusée'];

    public function index(Request $request): Response
    {
        $this->ensureStaff($request);
        $input = $request->validate(['day' => ['nullable', 'date_format:Y-m-d']]);
        $day = CarbonImmutable::now(Clock::ZONE)->startOfDay();
        // Le gérant choisit le jour de la liste : c'est là qu'il annule une réservation, par exemple avant de fermer un terrain.
        $listed = isset($input['day']) ? CarbonImmutable::parse($input['day'], Clock::ZONE)->startOfDay() : $day;
        $month = $day->startOfMonth();

        $bookingsOf = fn (CarbonImmutable $d) => Booking::with('court', 'organizer')
            ->where('starts_at', '>=', $d->utc())->where('starts_at', '<', $d->addDay()->utc())
            ->whereIn('status', ['pending_payment', 'confirmed', 'used', 'missed', 'cancelled_refunded', 'cancelled_unrefunded', 'frozen'])
            ->orderBy('starts_at')->orderBy('court_id')->get();
        $today = $bookingsOf($day);
        $list = $listed->equalTo($day) ? $today : $bookingsOf($listed);
        $played = $today->whereIn('status', ['confirmed', 'used', 'missed'])->count();
        // Chaque terrain compte ses propres créneaux : 9 de 90 minutes au padel, 14 d'une heure au foot à 5.
        $courts = Court::where('is_active', true)->orderBy('id')->get();
        $slots = $courts->sum(fn (Court $c) => count(Clock::slots($c->sport)));
        // Même mesure sur les N derniers jours, aujourd'hui compris : la tendance que le jour seul ne montre pas.
        $occupancyOver = fn (int $days) => $slots > 0 ? round(100 * Booking::whereIn('status', ['confirmed', 'used', 'missed'])
            ->where('starts_at', '>=', $day->subDays($days - 1)->utc())->where('starts_at', '<', $day->addDay()->utc())
            ->count() / ($slots * $days), 1) : 0;
        // F34 : pour chaque terrain et chaque heure, la part des jours du mois, aujourd'hui compris, où le créneau est pris.
        $taken = Booking::whereIn('status', ['confirmed', 'used', 'missed'])
            ->where('starts_at', '>=', $month->utc())->where('starts_at', '<', $day->addDay()->utc())
            ->get(['court_id', 'starts_at'])
            ->countBy(fn (Booking $b) => $b->court_id . ' ' . Clock::local($b->starts_at)->format('H:i'));

        return Inertia::render('admin/dashboard', [
            'stats' => [
                'bookings_today' => $played,
                'occupancy' => $slots > 0 ? (int) round(100 * $played / $slots) : 0,
                'occupancy_7d' => $occupancyOver(7),
                'occupancy_30d' => $occupancyOver(30),
                'revenue_today_cents' => $this->revenue($day, $day->addDay()),
                'revenue_month_cents' => $this->revenue($month, $month->addMonth()),
                // Toutes les annulations passent par BookingService::close(), qui date cancelled_at.
                'cancellations_month' => Booking::where('cancelled_at', '>=', $month->utc())->where('cancelled_at', '<', $month->addMonth()->utc())->count(),
            ],
            // shortcut: un jour de fermeture du terrain compte comme un créneau libre ; à retirer du calcul si le gérant le demande.
            'occupancy_grid' => $courts->map(fn (Court $c) => [
                'court' => $c->name,
                'sport' => $c->sport,
                'slots' => array_map(fn (string $time) => ['time' => $time, 'rate' => (int) round(100 * ($taken["{$c->id} {$time}"] ?? 0) / $day->day)], Clock::slots($c->sport)),
            ])->all(),
            'day' => $listed->format('Y-m-d'),
            'today' => $list->map(fn (Booking $b) => [
                'id' => $b->public_id,
                'court' => $b->court->name,
                'time' => Clock::local($b->starts_at)->format('H:i') . ' – ' . Clock::local($b->ends_at)->format('H:i'),
                'player' => $b->walk_in_name ? $b->walk_in_name . ' ' . __('(comptoir)') : $b->organizer->name,
                'status' => $b->status,
                // Le club annule aussi un ticket du comptoir : remboursé en entier, comme une réservation en ligne.
                'cancellable' => $b->status === 'confirmed' && $b->starts_at->isFuture() && ($b->walk_in_name !== null || $b->organizer_id !== $request->user()->id),
                // F19 : borne en panne, le gérant donne un code de secours jusqu'à la fin du créneau.
                'emergency' => in_array($b->status, ['confirmed', 'used'], true) && $b->ends_at->isFuture(),
            ])->all(),
            // Dernières réservations payées, quel que soit le jour joué : le gérant voit ce qui vient d'arriver.
            'latest' => Booking::with('court', 'organizer')->whereIn('status', ['confirmed', 'used', 'missed'])
                ->latest('created_at')->latest('id')->limit(10)->get()->map(fn (Booking $b) => [
                    'id' => $b->public_id,
                    'day' => Clock::local($b->starts_at)->format('Y-m-d'),
                    'played' => Clock::local($b->starts_at)->format('d/m H:i') . ' – ' . Clock::local($b->ends_at)->format('H:i'),
                    'court' => $b->court->name,
                    'player' => $b->walk_in_name ? $b->walk_in_name . ' ' . __('(comptoir)') : $b->organizer->name,
                    'booked_at' => Clock::local($b->created_at->toImmutable())->format('d/m H:i'),
                    'status' => $b->status,
                ])->all(),
            // F30 et F18 : signalements à examiner. Le système signale, une personne décide (RGPD, art. 22).
            'flags' => FraudFlag::with('user')->where('status', 'open')->latest('id')->limit(20)->get()->map(fn (FraudFlag $f) => [
                'id' => $f->id, 'type' => $f->type, 'details' => $f->details,
                'user' => ['id' => $f->user->id, 'name' => $f->user->name, 'email' => $f->user->email, 'status' => $f->user->status],
                'created_at' => Clock::local($f->created_at)->format('d/m/Y H:i'),
            ])->all(),
            // Litiges, demandes exceptionnelles et contestations : ce qui attend une décision, sur le même écran.
            'disputes' => Dispute::with(['booking.court', 'user'])->whereIn('status', Dispute::OPEN)->latest('id')->limit(20)->get()->map(fn (Dispute $d) => [
                'id' => $d->id, 'user' => $d->user->name, 'court' => $d->booking->court->name,
                'date' => Clock::local($d->booking->starts_at)->format('d/m/Y H:i'), 'status' => $d->status,
            ])->all(),
            'appeals' => SuspensionAppeal::with('user')->where('status', 'received')->latest('id')->limit(20)->get()->map(fn (SuspensionAppeal $a) => [
                'id' => $a->id, 'user' => $a->user->name, 'created_at' => Clock::local($a->created_at)->format('d/m/Y H:i'),
            ])->all(),
            'settings' => ['opens_at' => substr(app(ClubSetting::class)->opens_at, 0, 5), 'closes_at' => substr(app(ClubSetting::class)->closes_at, 0, 5),
                'slot_minutes' => app(ClubSetting::class)->slot_minutes],
            'courts' => Court::orderBy('id')->get(['id', 'name', 'sport'])->all(),
            // « Terrains et tarifs par discipline » : durée du créneau et joueurs de chaque sport.
            'minutes' => collect(Court::SPORTS)->mapWithKeys(fn (string $s) => [$s => Clock::slotMinutes($s)]),
            'players' => Court::PLAYERS,
            // Tarifs en cours et à venir ; ceux qui sont clos restent en base pour l'historique des prix.
            'rules' => PricingRule::where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()))
                ->orderBy('valid_from')->orderBy('start_time')->get()->map(fn (PricingRule $r) => [
                    'id' => $r->id, 'name' => $r->name, 'day' => $r->day_of_week, 'sport' => $r->sport, 'start' => substr($r->start_time, 0, 5), 'end' => substr($r->end_time, 0, 5),
                    'price_cents' => $r->price_cents, 'vat_rate' => (float) $r->vat_rate,
                    'valid_from' => $r->valid_from->format('d/m/Y'), 'valid_until' => $r->valid_until?->format('d/m/Y'),
                    'upcoming' => $r->valid_from->isFuture(),
                ])->all(),
            'closures' => CourtClosure::with('court')->where('ends_at', '>', now())->orderBy('starts_at')->get()->map(fn (CourtClosure $c) => [
                'id' => $c->id, 'court' => $c->court->name, 'reason' => $c->reason,
                'from' => Clock::local($c->starts_at)->format('d/m/Y H:i'), 'to' => Clock::local($c->ends_at)->format('d/m/Y H:i'),
            ])->all(),
        ]);
    }

    /** Liste des comptes, avec recherche par nom ou e-mail : sortie du tableau de bord pour qu'il reste lisible. */
    public function clients(Request $request): Response
    {
        $this->ensureStaff($request);
        $search = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));

        return Inertia::render('admin/clients', [
            'search' => $search,
            'users' => User::query()
                ->where('role', 'player')
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('name', "%{$search}%")->orWhereLike('email', "%{$search}%")))
                ->orderBy('name')
                ->paginate(15)->withQueryString()->through(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'verified' => $u->email_verified_at !== null,
                    'role' => $u->role,
                    'status' => $u->status,
                    'created_at' => $u->created_at?->setTimezone(Clock::ZONE)->format('d/m/Y'),
                ]),
        ]);
    }

    /** Autocomplétion de la recherche de comptes : noms et e-mails qui commencent par la saisie. */
    public function clientSuggest(Request $request): JsonResponse
    {
        $this->ensureStaff($request);
        $q = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));
        if ($q === '') {
            return response()->json([]);
        }
        // Les jokers de la saisie sont échappés : « 50% » cherche ce texte, pas « n'importe quoi ».
        $prefix = addcslashes($q, '%_\\') . '%';
        $lower = mb_strtolower($q);

        // On ne renvoie que le champ qui commence vraiment par la saisie (une ligne peut matcher par l'autre champ).
        $suggestions = User::query()
            ->where('role', 'player')
            ->where(fn ($w) => $w->whereLike('name', $prefix)->orWhereLike('email', $prefix))
            ->orderBy('name')->limit(10)->get(['name', 'email'])
            ->flatMap(fn (User $u) => [$u->name, $u->email])
            ->filter(fn (string $s) => str_starts_with(mb_strtolower($s), $lower))
            ->unique()->values();

        return response()->json($suggestions);
    }

    /** Réservations d'un mois, tous terrains : alimente la vue calendrier du tableau de bord (chargée à la demande). */
    public function calendarMonth(Request $request): JsonResponse
    {
        $this->ensureStaff($request);
        $month = CarbonImmutable::parse($request->validate(['month' => ['required', 'date_format:Y-m']])['month'] . '-01', Clock::ZONE)->startOfMonth();

        // Une seule requête jointe, sans modèles : un mois chargé compte plusieurs centaines de parties.
        return response()->json(
            Booking::query()->toBase()
                ->join('courts', 'courts.id', '=', 'bookings.court_id')
                ->join('users', 'users.id', '=', 'bookings.organizer_id')
                ->where('bookings.starts_at', '>=', $month->utc())->where('bookings.starts_at', '<', $month->addMonth()->utc())
                ->whereIn('bookings.status', ['pending_payment', 'confirmed', 'used', 'missed', 'cancelled_refunded', 'cancelled_unrefunded', 'frozen'])
                ->orderBy('bookings.starts_at')->orderBy('bookings.court_id')
                ->get(['bookings.public_id', 'bookings.starts_at', 'bookings.status', 'bookings.walk_in_name', 'courts.name as court', 'users.name as organizer'])
                ->map(function (object $b) {
                    $start = Clock::local(CarbonImmutable::parse($b->starts_at));

                    return [
                        'id' => $b->public_id,
                        'day' => $start->format('Y-m-d'),
                        'court' => $b->court,
                        'time' => $start->format('H:i'),
                        'player' => $b->walk_in_name ? $b->walk_in_name . ' ' . __('(comptoir)') : $b->organizer,
                        'status' => $b->status,
                    ];
                })->all()
        );
    }

    /** Journal des actions sensibles (T16) : lecture seule, du plus récent au plus ancien. */
    public function journal(Request $request): Response
    {
        $this->ensureStaff($request);
        $log = $request->validate(['log' => ['nullable', 'in:staff,api']])['log'] ?? null;

        return Inertia::render('admin/journal', [
            'log' => $log,
            'entries' => Activity::with(['causer', 'subject' => fn (MorphTo $m) => $m->morphWith([Dispute::class => ['user', 'booking.court']])])
                ->when($log, fn ($q) => $q->where('log_name', $log))
                ->latest('id')
                ->paginate(25)->withQueryString()->through(fn (Activity $a) => [
                    'id' => $a->id,
                    'at' => $a->created_at->setTimezone(Clock::ZONE)->format('d/m/Y H:i'),
                    'log' => $a->log_name,
                    'event' => $a->event,
                    'description' => __($a->description),
                    'causer' => $a->causer?->getAttribute('name'),
                    'subject' => $this->subjectLabel($a),
                    'details' => $this->details($a),
                ]),
        ]);
    }

    // L'objet visé peut avoir été supprimé (fermeture rouverte, jeton révoqué) : on garde alors une étiquette neutre.
    private function subjectLabel(Activity $a): ?string
    {
        return match (true) {
            $a->subject instanceof User, $a->subject instanceof PricingRule => $a->subject->name,
            $a->subject instanceof CourtClosure => $a->subject->court?->name,
            $a->subject instanceof Booking => $a->subject->walk_in_name ?? $a->subject->court?->name,
            $a->subject instanceof Dispute => $a->subject->user?->name . ' · ' . $a->subject->booking?->court?->name . ', ' . $a->subject->booking?->starts_at?->setTimezone(Clock::ZONE)->format('d/m/Y H:i'),
            $a->subject !== null => $a->subject->name ?? null,
            $a->event === 'closure-deleted' => Court::find($a->properties['court_id'] ?? null)?->name,
            default => null,
        };
    }

    private function details(Activity $a): ?string
    {
        $p = $a->properties;

        return match ($a->event) {
            'price-updated' => number_format($p['old_cents'] / 100, 2, ',', ' ') . ' € → ' . number_format($p['new_cents'] / 100, 2, ',', ' ') . ' €',
            'closure-deleted' => Clock::local(CarbonImmutable::parse($p['from']))->format('d/m/Y H:i') . ' → ' . Clock::local(CarbonImmutable::parse($p['to']))->format('d/m/Y H:i'),
            'staff-invited', 'staff-role-changed' => isset($p['old']) ? __(self::ROLE_LABELS[$p['old']]) . ' → ' . __(self::ROLE_LABELS[$p['role']]) : __(self::ROLE_LABELS[$p['role']]),
            'booking-cancelled-by-club' => $p['reason'] ?? null,
            'dispute-decided' => __(self::DECISION_LABELS[$p['decision']] ?? $p['decision'])
                . (empty($p['refunded_cents']) ? '' : ' · ' . __(':amount remboursés', ['amount' => number_format($p['refunded_cents'] / 100, 2, ',', ' ') . ' €'])),
            'suspension-appeal-decided' => __($p['accepted'] ? 'Acceptée' : 'Refusée'),
            default => null,
        };
    }

    /** Le club annule une réservation en ligne, par exemple avant de fermer un terrain : tout est remboursé et les joueurs sont prévenus. */
    public function cancelBooking(Request $request, Booking $booking, BookingService $bookings): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:200']]);
        // Séparation des tâches : annulée « par le club », sa propre partie serait remboursée en entier même une heure avant.
        // Un ticket du comptoir porte le membre du personnel qui l'a encodé : il n'y joue pas.
        if ($booking->walk_in_name === null && $booking->players()->where('user_id', $request->user()->id)->exists()) {
            return back()->withErrors(['booking' => __('Un autre membre du personnel doit annuler une partie où vous jouez.')]);
        }
        try {
            $bookings->cancelByClub($booking, $request->user(), $data['reason']);
        } catch (BookingException $e) {
            return back()->withErrors(['booking' => $e->getMessage()]);
        }
        activity('staff')->performedOn($booking)->causedBy($request->user())->event('booking-cancelled-by-club')
            ->withProperties(['reason' => $data['reason']])->log('Réservation annulée par le club');

        return back()->with('success', $booking->walk_in_name !== null
            ? __('Annulée. Rendez le montant au client : une note de crédit a été émise.')
            : __('Réservation annulée et remboursée. Les joueurs sont prévenus par e-mail.'));
    }

    /** F19 : la borne ne répond plus. Le gérant vérifie la réservation au téléphone et dicte un code à usage unique. */
    public function emergencyCode(Request $request, Booking $booking, AccessService $access): RedirectResponse
    {
        $this->ensureStaff($request);
        if (! in_array($booking->status, ['confirmed', 'used'], true) || $booking->ends_at->isPast()) {
            return back()->withErrors(['booking' => __('Cette réservation ne donne plus accès au terrain.')]);
        }
        // Séparation des tâches, comme pour l'annulation : on ne s'ouvre pas soi-même la porte.
        if ($booking->walk_in_name === null && $booking->players()->where('user_id', $request->user()->id)->exists()) {
            return back()->withErrors(['booking' => __('Un autre membre du personnel doit donner le code d’une partie où vous jouez.')]);
        }
        $code = $access->issueEmergencyCode($booking, $request->user());
        activity('staff')->performedOn($booking)->causedBy($request->user())->event('emergency-code-issued')
            ->log('Code de secours donné');

        return back()->with('success', __('Code de secours : :code. Une seule entrée, jusqu’à :end. Il ne sera plus affiché.', [
            'code' => $code, 'end' => Clock::local($booking->ends_at)->format('H:i'),
        ]));
    }

    /** F28 : suspension motivée, pour une durée fixe ou jusqu'à nouvelle décision. Le joueur reçoit le motif. */
    public function suspend(Request $request, User $user, AccountStatusService $accounts): RedirectResponse
    {
        $this->ensurePlayer($request, $user);
        abort_unless($user->status === 'active', 422);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'days' => ['nullable', 'integer', 'in:1,3,7,14,30,90'],
        ]);
        $accounts->suspend($user, $request->user(), $data['reason'], $data['days'] ?? null);

        return back()->with('success', __('Le compte de :name est suspendu. Le motif lui est envoyé par e-mail.', ['name' => $user->name]));
    }

    public function reactivate(Request $request, User $user, AccountStatusService $accounts): RedirectResponse
    {
        $this->ensurePlayer($request, $user);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        try {
            $accounts->reactivate($user, $request->user(), $data['reason'] ?? 'Réactivé par le personnel.');
        } catch (BookingException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }

        return back()->with('success', __('Le compte de :name est réactivé.', ['name' => $user->name]));
    }

    /** F28 : révocation définitive pour fraude, après vérification. */
    public function revoke(Request $request, User $user, AccountStatusService $accounts): RedirectResponse
    {
        $this->ensurePlayer($request, $user);
        abort_if($user->status === 'revoked', 422);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $accounts->revoke($user, $request->user(), $data['reason']);

        return back()->with('success', __('Le compte de :name est révoqué.', ['name' => $user->name]));
    }

    /** F15 : geste du club. L'avoir vaut un an comme les autres ; son motif reste dans le journal. */
    public function grantCredit(Request $request, User $user, StoreCreditService $credits): RedirectResponse
    {
        $this->ensurePlayer($request, $user);
        $data = $request->validate([
            'cents' => ['required', 'integer', 'min:100', 'max:100000'],
            'reason' => ['required', 'string', 'min:10', 'max:200'],
        ]);
        $credits->grant($user, $data['cents'], 'goodwill');
        activity('staff')->performedOn($user)->causedBy($request->user())->event('credit-granted')
            ->withProperties(['cents' => $data['cents'], 'reason' => $data['reason']])->log('Avoir offert');

        return back()->with('success', __('Un avoir de :amount est offert à :name.', [
            'amount' => number_format($data['cents'] / 100, 2, ',', ' ') . ' €', 'name' => $user->name,
        ]));
    }

    // Chiffre d'affaires TTC encaissé : factures émises moins notes de crédit sur la période.
    private function revenue(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $sum = fn (string $table) => (int) DB::table($table)->where('issued_at', '>=', $from->utc())->where('issued_at', '<', $to->utc())->sum('total_cents');

        return $sum('invoices') - $sum('credit_notes');
    }

    /** Nouveau prix d'une règle. Les réservations déjà faites gardent le prix figé au moment du paiement. */
    public function updatePrice(Request $request, PricingRule $rule): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate(['price_cents' => ['required', 'integer', 'min:100', 'max:100000']]);
        $old = $rule->price_cents;
        $rule->update(['price_cents' => $data['price_cents']]);
        activity('staff')->performedOn($rule)->event('price-updated')
            ->withProperties(['old_cents' => $old, 'new_cents' => $rule->price_cents])->log('Tarif modifié');

        return back()->with('success', __('Tarif « :name » mis à jour.', ['name' => $rule->name]));
    }

    /**
     * F24 : nouveau tarif, tout de suite ou à une date future (heures creuses, nouvelle saison).
     * Le tarif le plus récent l'emporte sur les mêmes heures ; deux tarifs qui démarrent le même jour ne se chevauchent pas.
     */
    public function storePricingRule(Request $request): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'day_of_week' => ['nullable', 'integer', 'between:1,7'],
            'sport' => ['nullable', Rule::in(Court::SPORTS)],
            'start_time' => ['required', 'date_format:H:i', 'after_or_equal:' . substr(app(ClubSetting::class)->opens_at, 0, 5)],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time', 'before_or_equal:' . substr(app(ClubSetting::class)->closes_at, 0, 5)],
            'price_cents' => ['required', 'integer', 'min:100', 'max:100000'],
            // 6 % : accès aux installations sportives ; 21 % : par exemple un cours vendu seul (circulaire 2022/C/118).
            'vat_rate' => ['required', 'in:6,21'],
            'valid_from' => ['required', 'date', 'after_or_equal:today'],
        ]);
        // Sans sport, le tarif reste du padel, comme avant le foot à 5. Seuls les tarifs du même sport peuvent se chevaucher.
        $data['sport'] ??= 'padel';
        $overlap = PricingRule::where('sport', $data['sport'])->whereDate('valid_from', $data['valid_from'])
            ->where('day_of_week', $data['day_of_week'] ?? null)
            ->where('start_time', '<', $data['end_time'] . ':00')->where('end_time', '>', $data['start_time'] . ':00')->exists();
        if ($overlap) {
            return back()->withErrors(['pricing' => __('Un autre tarif commence le même jour sur ces heures.')]);
        }
        $rule = PricingRule::create($data);
        activity('staff')->performedOn($rule)->event('price-rule-created')
            ->withProperties(['price_cents' => $rule->price_cents, 'vat_rate' => $data['vat_rate'], 'valid_from' => $data['valid_from'], 'day_of_week' => $rule->day_of_week])->log('Tarif créé');

        return back()->with('success', __('Tarif « :name » enregistré.', ['name' => $rule->name]));
    }

    /** F24 : clôturer un tarif à une date ; les réservations déjà payées gardent leur prix. */
    public function closePricingRule(Request $request, PricingRule $rule): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate(['valid_until' => ['required', 'date', 'after_or_equal:today', 'after_or_equal:' . $rule->valid_from->toDateString()]]);
        $rule->update($data);
        activity('staff')->performedOn($rule)->event('price-rule-closed')->withProperties($data)->log('Tarif clôturé');

        return back()->with('success', __('Tarif « :name » valable jusqu’au :date.', ['name' => $rule->name, 'date' => CarbonImmutable::parse($data['valid_until'])->format('d/m/Y')]));
    }

    /**
     * F24 : heures d'ouverture et durée des créneaux. Le changement vaut pour les créneaux à venir : les réservations
     * déjà faites gardent leurs heures (A.7.3).
     */
    public function updateSettings(Request $request): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate([
            'opens_at' => ['required', 'date_format:H:i'],
            'closes_at' => ['required', 'date_format:H:i', 'after:opens_at'],
            'slot_minutes' => ['required', 'integer', 'in:60,90,120'],
        ]);
        $next = new ClubSetting($data);
        if ($next->slots() === []) {
            return back()->withErrors(['settings' => __('Aucun créneau ne tient entre ces heures.')]);
        }
        $settings = ClubSetting::firstOrFail();
        $old = $settings->only(['opens_at', 'closes_at', 'slot_minutes']);
        $settings->update($data);
        app()->forgetScopedInstances();
        activity('staff')->performedOn($settings)->event('club-settings-updated')->withProperties(['old' => $old, 'new' => $data])->log('Horaires modifiés');

        return back()->with('success', __('Horaires enregistrés.'));
    }

    public function storeClosure(Request $request): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'from' => ['required', 'date_format:Y-m-d\TH:i'],
            'to' => ['required', 'date_format:Y-m-d\TH:i', 'after:from'],
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $from = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['from'], Clock::ZONE)->utc();
        $to = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['to'], Clock::ZONE)->utc();
        // Une fermeture ne doit jamais faire disparaître une réservation payée sans que le gérant l'annule d'abord.
        // Même verrou que la réservation : aucune partie ne peut se glisser entre le contrôle et la création.
        $closure = DB::transaction(function () use ($data, $from, $to, $request) {
            BookingService::lockCourt((int) $data['court_id']);
            $conflicts = Booking::where('court_id', $data['court_id'])->whereIn('status', Booking::ACTIVE)
                ->where('starts_at', '<', $to)->where('ends_at', '>', $from)->count();

            return $conflicts > 0 ? $conflicts : CourtClosure::create(['court_id' => $data['court_id'], 'starts_at' => $from, 'ends_at' => $to, 'reason' => $data['reason'], 'created_by' => $request->user()->id]);
        });
        if (is_int($closure)) {
            return back()->withErrors(['closure' => __(':count réservation(s) active(s) sur cette période. Annulez-les d’abord.', ['count' => $closure])]);
        }
        activity('staff')->performedOn($closure)->event('closure-created')->log('Fermeture de terrain ajoutée');

        return back()->with('success', __('Fermeture enregistrée. Le planning n’affiche plus ces créneaux.'));
    }

    public function destroyClosure(Request $request, CourtClosure $closure): RedirectResponse
    {
        $this->ensureStaff($request);
        $closure->delete();
        activity('staff')->performedOn($closure)->event('closure-deleted')
            ->withProperties(['court_id' => $closure->court_id, 'from' => $closure->starts_at, 'to' => $closure->ends_at])->log('Fermeture de terrain supprimée');

        return back()->with('success', __('Fermeture supprimée. Les créneaux sont de nouveau réservables.'));
    }

    /** F30 et F18 : le gérant classe un signalement ; une mesure (suspension, révocation) se prend à part, toujours motivée. */
    public function reviewFlag(Request $request, FraudFlag $flag): RedirectResponse
    {
        $this->ensureStaff($request);
        $data = $request->validate(['status' => ['required', Rule::in(['dismissed', 'actioned'])]]);
        abort_unless($flag->status === 'open', 422);
        $flag->update(['status' => $data['status'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        activity('staff')->performedOn($flag)->causedBy($request->user())->event('flag-reviewed')
            ->withProperties(['status' => $data['status']])->log('Signalement examiné');

        return back()->with('success', __('Signalement classé.'));
    }

    private function ensureStaff(Request $request): void
    {
        abort_unless($request->user()->can('manage-club'), 403);
    }

    // Le personnel ne gère que les comptes joueurs : pas de suspension d'un collègue ni de soi-même.
    private function ensurePlayer(Request $request, User $user): void
    {
        $this->ensureStaff($request);
        abort_unless($user->role === 'player', 403);
    }
}
