<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A WhatsApp message in ("in") or out ("out"). Body and payload hold customer
 * data, so they are encrypted at rest.
 */
#[Fillable(['business_id', 'customer_id', 'wa_message_id', 'direction', 'type', 'body', 'payload', 'status', 'processed_at'])]
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'payload' => 'encrypted:array',
            'processed_at' => 'datetime',
        ];
    }
}
