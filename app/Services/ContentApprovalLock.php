<?php

namespace App\Services;

use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\User;
use App\Notifications\ContentPlanSentNotification;
use Illuminate\Validation\ValidationException;

/**
 * Two rules for posts that require approval, enforced on every save:
 *  - no approved, scheduled or published status without an approval on record;
 *  - changing what was approved withdraws the approval.
 */
class ContentApprovalLock
{
    /** What the approver saw. Media and platforms are checked where they change. */
    private const CONTENT = ['title', 'post_type', 'caption', 'hashtags', 'drive_link'];

    private const LOCKED = ['approved', 'scheduled', 'published'];

    /** True when only the client, through a monthly plan, can approve. */
    public static function needsClient(ContentPost $post): bool
    {
        if (! $post->approval_required) {
            return false;
        }
        if ($post->monthly_plan_id !== null) {
            return true;
        }
        $customer = $post->brand?->client;

        return $customer !== null && $customer->portal_enabled && $customer->status === 'active';
    }

    public static function updating(ContentPost $post): void
    {
        if (! $post->approval_required) {
            return;
        }

        $from = $post->getOriginal('status');

        if (self::isApprovedAndUnpublished($post) && self::contentChanged($post)) {
            self::clear($post);

            return;
        }

        if (! $post->isDirty('status')) {
            return;
        }

        if (in_array($post->status, ['pending_review', 'changes_requested'], true)) {
            $post->approved_at = null;
        } elseif (in_array($post->status, self::LOCKED, true)
            && ! in_array($from, self::LOCKED, true)
            && $post->approved_at === null) {
            throw ValidationException::withMessages([
                'status' => self::needsClient($post)
                    ? 'The client has not approved this post. Send it in the month plan first.'
                    : 'This post has not been approved yet. Submit it for review first.',
            ]);
        }
    }

    /** For changes that are not columns on the post: media and platforms. */
    public static function withdraw(ContentPost $post): void
    {
        if ($post->approval_required && self::isApprovedAndUnpublished($post)) {
            self::clear($post);
            $post->save();
        }
    }

    public static function updated(ContentPost $post): void
    {
        if (! $post->approvalWithdrawn) {
            return;
        }
        $post->approvalWithdrawn = false;

        $post->platformSchedules()->where('status', '!=', 'published')->update(['status' => 'planned']);

        $actor = auth()->user();
        app(ContentCalendarService::class)->logActivity(
            $post,
            $actor instanceof User ? $actor : null,
            'approval_withdrawn',
            'status',
            null,
            'pending_review',
            'Approved content was changed, so it needs approval again.'
        );

        // Put it back in front of the client.
        $plan = $post->monthly_plan_id ? ContentMonthlyPlan::find($post->monthly_plan_id) : null;
        if ($plan && $plan->status === ContentMonthlyPlan::APPROVED) {
            $plan->update(['status' => ContentMonthlyPlan::SENT, 'decided_at' => null, 'decided_by' => null]);

            User::query()->where('is_active', true)
                ->whereHas('portalCustomers', fn ($q) => $q->where('customers.id', $plan->client_id))
                ->get()
                ->each(function (User $user) use ($plan) {
                    try {
                        $user->notify(new ContentPlanSentNotification($plan));
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
        }
    }

    private static function isApprovedAndUnpublished(ContentPost $post): bool
    {
        $from = $post->getOriginal('status');

        return $from !== 'published'
            && ($post->getOriginal('approved_at') !== null || in_array($from, ['approved', 'scheduled'], true));
    }

    private static function contentChanged(ContentPost $post): bool
    {
        if ($post->isDirty('scheduled_at')) {
            return true;
        }

        // Browsers resubmit textareas with CRLF; that alone is not an edit.
        $clean = fn ($value) => trim(str_replace("\r\n", "\n", (string) $value));

        foreach (self::CONTENT as $field) {
            // A month is approved by topic, so the creative's first link may follow.
            // Replacing or removing a link still withdraws the approval.
            if ($field === 'drive_link' && $clean($post->getOriginal($field)) === '') {
                continue;
            }
            if ($post->isDirty($field) && $clean($post->getOriginal($field)) !== $clean($post->getAttribute($field))) {
                return true;
            }
        }

        return false;
    }

    private static function clear(ContentPost $post): void
    {
        $post->approved_at = null;
        $post->is_missed = false;
        if (! in_array($post->status, ['cancelled', 'changes_requested'], true)) {
            $post->status = 'pending_review';
        }
        $post->approvalWithdrawn = true;
    }
}
