<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** F19 : code de secours à usage unique, valable pour un seul créneau. Le code clair n'est montré qu'une fois. */
class EmergencyCode extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['booking_id', 'code_hash', 'issued_by', 'expires_at', 'used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
