<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmailMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'mailbox_id',
        'user_id',
        'uid',
        'message_id',
        'from_name',
        'from_email',
        'to_email',
        'subject',
        'snippet',
        'body_text',
        'body_html',
        'sent_at',
        'is_read',
        'is_starred',
        'ai_category',
        'ai_summary',
        'ai_priority',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'is_read' => 'boolean',
        'is_starred' => 'boolean',
        'ai_priority' => 'integer',
    ];

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(EmailMailbox::class, 'mailbox_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
