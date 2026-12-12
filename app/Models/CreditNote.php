<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CreditNote extends Model
{
    public $timestamps = false;

    protected $fillable = ['number', 'invoice_id', 'issued_at', 'net_cents', 'vat_cents', 'total_cents', 'reason'];

    protected function casts(): array
    {
        return ['issued_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
