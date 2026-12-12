<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    public const ACTIVE = ['pending_payment', 'confirmed', 'used', 'frozen'];

    protected $fillable = ['public_id', 'court_id', 'organizer_id', 'pricing_rule_id', 'starts_at', 'ends_at', 'status', 'price_cents', 'vat_rate', 'hold_expires_at', 'cancelled_at', 'walk_in_name', 'walk_in_contact', 'level_min', 'level_max', 'guarantee_payment_method_id', 'guarantee_accepted_at'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'hold_expires_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'guarantee_accepted_at' => 'immutable_datetime',
            'vat_rate' => 'decimal:2',
        ];
    }

    // Les URL n'exposent que l'identifiant public, jamais le numéro interne.
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /** @return BelongsTo<Court, $this> */
    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    /** @return BelongsTo<User, $this> */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id')->withTrashed();
    }

    /** @return HasMany<BookingPlayer, $this> */
    public function players(): HasMany
    {
        return $this->hasMany(BookingPlayer::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<BookingItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(BookingItem::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
