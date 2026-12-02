<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reusable email body with {{merge}} tags.
 *
 * Templates are content, not configuration: an admin or sales manager writes
 * them, a salesperson only picks one from the lead screen.
 */
class MarketingTemplate extends Model
{
    /** @use HasFactory<\Database\Factories\MarketingTemplateFactory> */
    use HasFactory;

    /** Follow-up events that pick a template automatically instead of by hand. */
    public const EVENT_MEETING_INVITE = 'meeting_invite';

    public const EVENT_MEETING_RESCHEDULED = 'meeting_rescheduled';

    public const EVENT_MEETING_CANCELLED = 'meeting_cancelled';

    public const EVENT_NUDGE = 'nudge';

    public const EVENT_AFTER_MEETING = 'after_meeting';

    public const EVENTS = [
        self::EVENT_MEETING_INVITE,
        self::EVENT_MEETING_RESCHEDULED,
        self::EVENT_MEETING_CANCELLED,
        self::EVENT_NUDGE,
        self::EVENT_AFTER_MEETING,
    ];

    protected $fillable = [
        'name',
        'description',
        'subject',
        'html_body',
        'followup_type',
        'followup_event',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(MarketingCampaign::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MarketingCampaignRecipient::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The template that should fire for a follow-up event, if one exists.
     */
    public static function forEvent(string $event, ?string $followupType = null): ?self
    {
        return static::query()
            ->active()
            ->where('followup_event', $event)
            ->when($followupType, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('followup_type', $followupType)->orWhereNull('followup_type')))
            ->orderByRaw('followup_type is null')
            ->first();
    }

    /**
     * Frozen copy stored on the campaign at first send. Editing the template
     * afterwards must not change what a running send is about to mail.
     *
     * @return array{subject: string, html_body: string, name: string}
     */
    public function snapshot(): array
    {
        return [
            'subject' => (string) $this->subject,
            'html_body' => (string) $this->html_body,
            'name' => (string) $this->name,
        ];
    }

    public function markUsed(): void
    {
        $this->forceFill(['last_used_at' => now()])->saveQuietly();
    }
}
