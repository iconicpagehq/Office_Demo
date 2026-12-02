<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A note the team leaves on a thread. Never sent, never shown to the customer.
 *
 * Its own table rather than a wa_messages row with a flag, because wa_messages
 * is the record of what actually went over WhatsApp and is joined into exports,
 * the lead timeline and the invoice thread. Mixing internal commentary in there
 * would eventually show a customer what a colleague thought of them.
 */
class WaInternalNote extends Model
{
    protected $fillable = [
        'conversation_id',
        'lead_id',
        'user_id',
        'body',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function bodyExcerpt(int $limit = 90): string
    {
        return Str::limit(trim((string) $this->body), $limit);
    }
}
