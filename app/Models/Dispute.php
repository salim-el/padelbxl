<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** F17 : demande exceptionnelle d'un joueur sur une réservation ; F27 : décision motivée du gérant. */
class Dispute extends Model
{
    public const UPDATED_AT = null;

    public const OPEN = ['received', 'in_review'];

    public const DECISIONS = ['accepted_full', 'accepted_partial', 'accepted_credit', 'rejected'];

    protected $fillable = ['booking_id', 'user_id', 'appeal_of_id', 'reason', 'attachment_path', 'status', 'decision_note', 'refunded_cents', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * La demande dont cette contestation attaque la décision.
     *
     * @return BelongsTo<self, $this>
     */
    public function appealOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'appeal_of_id');
    }

    /** @return HasOne<self, $this> */
    public function appeal(): HasOne
    {
        return $this->hasOne(self::class, 'appeal_of_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
