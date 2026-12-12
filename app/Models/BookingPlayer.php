<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BookingPlayer extends Model
{
    public $timestamps = false;

    protected $fillable = ['booking_id', 'user_id', 'guest_email', 'is_organizer', 'share_cents', 'status', 'reminded_at', 'match_reminded_at'];

    protected function casts(): array
    {
        return ['is_organizer' => 'boolean', 'reminded_at' => 'immutable_datetime', 'match_reminded_at' => 'immutable_datetime'];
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

    /** @return HasOne<AccessPass, $this> */
    public function accessPass(): HasOne
    {
        return $this->hasOne(AccessPass::class);
    }
}
