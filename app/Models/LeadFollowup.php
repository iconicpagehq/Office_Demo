<?php

namespace App\Models;

use App\Events\FollowupCompleted;
use App\Rbac\Concerns\Auditable;
use App\Rbac\HasDataScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class LeadFollowup extends Model
{
    /** @use HasFactory<\Database\Factories\LeadFollowupFactory> */
    use Auditable, HasFactory, HasDataScope;

    /** Audit module label. */
    /** Audit module label. */
    protected $auditModule = 'followups';

    protected $fillable = [
        'lead_id',
        'user_id',
        'followup_date',
        'followup_type',
        'meeting_link',
        'zoom_meeting_id',
        'zoom_start_url',
        'zoom_password',
        'meeting_duration',
        'agenda',
        'meeting_platform',
        'description',
        'status',
        'reminders_sent',
        'completed_at',
        'wa_conversation_id',
        'wa_reminded_at',
    ];

    protected $casts = [
        'followup_date' => 'datetime',
        'completed_at' => 'datetime',
        'reminders_sent' => 'array',
        'wa_reminded_at' => 'datetime',
        'meeting_duration' => 'integer',
    ];

    /**
     * The WhatsApp thread this follow-up belongs to, when it came from the inbox.
     * Kept beside lead_id rather than replacing it: the lead is still who is
     * being followed up, the conversation is where the context lives.
     */
    public function conversation(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(WaConversation::class, 'wa_conversation_id');
    }

    public function isWhatsapp(): bool
    {
        return $this->followup_type === 'whatsapp';
    }

    /**
     * "Due" is derived, not stored. A pending row whose time has passed is due
     * whether or not the scheduler ran, so the follow-up list cannot go stale
     * just because nobody ticked a flag.
     */
    public function isDue(): bool
    {
        return $this->status === 'pending' && $this->followup_date !== null && $this->followup_date->isPast();
    }

    /**
     * Completion is one fact whether it came from the web form, the mobile app or
     * markAsCompleted() — which is what lets a sequence stop nagging a lead who
     * actually turned up.
     */
    protected static function booted(): void
    {
        static::updated(function (self $followup): void {
            if ($followup->wasChanged('status') && $followup->status === 'completed') {
                $userId = auth()->id();
                DB::afterCommit(fn () => event(new FollowupCompleted($followup, $userId)));
            }
        });
    }

    /**
     * Get the lead that this follow-up belongs to
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * Get the user who created this follow-up
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Check if follow-up is overdue
     */
    public function isOverdue(): bool
    {
        return $this->status === 'pending' && $this->followup_date < now();
    }

    /**
     * Mark follow-up as completed
     */
    public function markAsCompleted(): void
    {
        $this->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);
    }
}
