<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A saved lead filter, not a saved list of lead ids.
 *
 * Membership is re-evaluated every time the segment is used, so a segment
 * cannot go stale between saving it and sending to it. The send itself is what
 * freezes recipients (see MarketingCampaignService::prepare).
 */
class LeadSegment extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'rules', 'is_shared', 'last_count', 'created_by'];

    protected $casts = [
        'rules' => 'array',
        'is_shared' => 'boolean',
        'last_count' => 'integer',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Mine, plus whatever a teammate published. Sharing is within the sales team
     * only — lead_segments.share is not granted outside admin/sales.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $w) => $w
            ->where('created_by', $user->id)
            ->orWhere('is_shared', true));
    }

    public function isOwnedBy(?int $userId): bool
    {
        return $this->created_by === $userId;
    }

    /**
     * Whether this user may edit it: the owner, or anyone who may publish
     * segments for the team.
     */
    public function editableBy(User $user): bool
    {
        return $this->isOwnedBy($user->id) || $user->can('lead_segments.share');
    }

    public function ruleGroupCount(): int
    {
        return count($this->rules['groups'] ?? []);
    }
}
