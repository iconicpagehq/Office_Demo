<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\ContentApproval;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\User;
use App\Notifications\ContentPlanDecisionNotification;
use App\Notifications\ContentPlanSentNotification;
use App\Rbac\Rbac;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly batch approval: the team sends a brand's month to its client, and the
 * client approves it as a whole after flagging any posts that need changes.
 */
class ContentMonthlyPlanService
{
    /** Statuses a client may see once a post belongs to a sent plan. */
    public const REVIEW_STATUSES = ['pending_review', 'changes_requested', 'approved'];

    public function __construct(private readonly ContentCalendarService $calendar)
    {
    }

    /** A brand's posts in one month that belong to the brand's own customer. */
    public function monthPosts(Brand $brand, Carbon $month): Builder
    {
        return ContentPost::query()
            ->where('brand_id', $brand->id)
            ->where('client_id', $brand->customer_id)
            ->whereBetween('scheduled_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()]);
    }

    /**
     * Posts a send would put in front of the client. A changes_requested post
     * counts only if the client flagged it: an internal rejection stays internal.
     */
    public function sendable(Brand $brand, Carbon $month): Builder
    {
        return $this->monthPosts($brand, $month)
            ->where('approval_required', true)
            ->where(fn (Builder $q) => $q
                ->whereIn('status', ['planned', 'pending_review'])
                ->orWhere(fn (Builder $flagged) => $flagged
                    ->where('status', 'changes_requested')
                    ->whereNotNull('monthly_plan_id')));
    }

    public function send(Brand $brand, Carbon $month, User $actor): ContentMonthlyPlan
    {
        $customer = $brand->client;
        if (! $customer || ! $customer->portal_enabled || $customer->status !== 'active') {
            $this->fail('brand_id', 'This brand needs an active customer with the client portal enabled.');
        }

        $plan = DB::transaction(function () use ($brand, $month, $actor) {
            $posts = $this->sendable($brand, $month)->lockForUpdate()->get();
            if ($posts->isEmpty()) {
                $this->fail('month', 'No posts are ready to send. Set the month\'s posts to Planned or Pending Review first.');
            }

            $plan = ContentMonthlyPlan::where('brand_id', $brand->id)
                ->whereDate('month', $month->copy()->startOfMonth())
                ->first() ?? new ContentMonthlyPlan(['brand_id' => $brand->id, 'month' => $month->copy()->startOfMonth()]);

            $plan->fill([
                'client_id'   => $brand->customer_id,
                'status'      => ContentMonthlyPlan::SENT,
                'sent_at'     => now(),
                'sent_by'     => $actor->id,
                'decided_at'  => null,
                'decided_by'  => null,
                'client_note' => null,
            ])->save();

            foreach ($posts as $post) {
                $old = $post->status;
                $post->update(['monthly_plan_id' => $plan->id, 'status' => 'pending_review', 'client_visible' => true]);
                $this->calendar->logActivity($post, $actor, 'sent_to_client', 'status', $old, 'pending_review', 'Sent to the client in the monthly plan.');
            }

            return $plan;
        });

        $this->notify(
            User::query()->where('is_active', true)
                ->whereHas('portalCustomers', fn ($q) => $q->where('customers.id', $plan->client_id))
                ->get(),
            new ContentPlanSentNotification($plan)
        );

        return $plan;
    }

    /** What the client sees of a plan. */
    public function clientPosts(ContentMonthlyPlan $plan): Builder
    {
        return ContentPost::query()
            ->where('monthly_plan_id', $plan->id)
            ->where('client_id', $plan->client_id)
            ->where('client_visible', true)
            ->whereIn('status', [...self::REVIEW_STATUSES, 'scheduled', 'published']);
    }

    /**
     * Changes whenever what is awaiting approval changes, so a client can only
     * approve the content that was on their screen.
     */
    public function fingerprint(ContentMonthlyPlan $plan): string
    {
        $pending = $this->clientPosts($plan)->where('status', 'pending_review')->with('media')->orderBy('id')->get();

        return hash('sha256', json_encode($pending->map(fn (ContentPost $post) => [
            $post->id, $post->title, $post->caption, $post->hashtags, $post->drive_link,
            (string) $post->scheduled_at, $post->media->pluck('id')->all(),
        ])->all()));
    }

    /** Flag one post with a comment, or withdraw the flag (comment null). */
    public function flagPost(ContentMonthlyPlan $plan, int $postId, User $client, ?string $comment): ContentPost
    {
        return DB::transaction(function () use ($plan, $postId, $client, $comment) {
            $this->lockOpen($plan);
            $from = $comment === null ? 'changes_requested' : 'pending_review';
            $post = $this->clientPosts($plan)->whereKey($postId)->firstOrFail();

            // Re-wording an existing flag is allowed.
            if ($post->status !== $from && ! ($comment !== null && $post->status === 'changes_requested')) {
                $this->fail('post', 'This post can no longer be changed here. Reload the plan.');
            }

            $old = $post->status;
            $new = $comment === null ? 'pending_review' : 'changes_requested';
            $post->update(['status' => $new]);

            if ($comment !== null) {
                $this->record($post, $client, 'changes_requested', $comment);
            }
            $this->calendar->logActivity($post, $client, $comment === null ? 'change_request_withdrawn' : 'changes_requested', 'status', $old, $new, $comment ?? 'Client withdrew the change request.');

            return $post;
        });
    }

    public function approvePost(ContentMonthlyPlan $plan, int $postId, User $client): ContentPost
    {
        return DB::transaction(function () use ($plan, $postId, $client) {
            $this->lockOpen($plan);
            $post = $this->clientPosts($plan)->whereKey($postId)->lockForUpdate()->firstOrFail();

            if (in_array($post->status, ['approved', 'scheduled', 'published'], true)) {
                return $post;
            }
            if (! in_array($post->status, ['pending_review', 'changes_requested'], true)) {
                $this->fail('post', 'This post can no longer be approved here. Reload the plan.');
            }

            $old = $post->status;
            $this->record($post, $client, 'approved', null);
            $this->calendar->logActivity($post, $client, 'approved', 'status', $old, 'approved', 'Approved by the client.');
            $post->update(['status' => 'approved', 'approved_at' => now()]);

            return $post;
        });
    }

    public function approve(ContentMonthlyPlan $plan, User $client, string $fingerprint): ContentMonthlyPlan
    {
        DB::transaction(function () use ($plan, $client, $fingerprint) {
            $this->lockOpen($plan);

            if ($this->clientPosts($plan)->where('status', 'changes_requested')->exists()) {
                $this->fail('plan', 'Some posts are marked for changes. Send the change requests, or withdraw them first.');
            }
            if (! hash_equals($this->fingerprint($plan), $fingerprint)) {
                $this->fail('fingerprint', 'This plan changed since you opened it. Reload and review it again.');
            }

            $posts = $this->clientPosts($plan)->where('status', 'pending_review')->lockForUpdate()->get();
            if ($posts->isEmpty() && ! $this->clientPosts($plan)->whereIn('status', ['approved', 'scheduled', 'published'])->exists()) {
                $this->fail('plan', 'There is nothing awaiting approval in this plan.');
            }

            foreach ($posts as $post) {
                $this->record($post, $client, 'approved', null);
                $this->calendar->logActivity($post, $client, 'approved', 'status', $post->status, 'approved', 'Approved by the client with the monthly plan.');
                $post->update(['status' => 'approved', 'approved_at' => now()]);
                if ($post->scheduled_at) {
                    $this->calendar->schedulePost($post, $client, $post->scheduled_at);
                }
            }

            $plan->update(['status' => ContentMonthlyPlan::APPROVED, 'decided_at' => now(), 'decided_by' => $client->id, 'client_note' => null]);
        });

        $this->notifyTeam($plan, $client);

        return $plan;
    }

    public function requestChanges(ContentMonthlyPlan $plan, User $client, ?string $note): ContentMonthlyPlan
    {
        DB::transaction(function () use ($plan, $client, $note) {
            $this->lockOpen($plan);

            if (blank($note) && ! $this->clientPosts($plan)->where('status', 'changes_requested')->exists()) {
                $this->fail('note', 'Add a note, or mark at least one post for changes.');
            }

            $plan->update(['status' => ContentMonthlyPlan::CHANGES_REQUESTED, 'decided_at' => now(), 'decided_by' => $client->id, 'client_note' => $note]);
        });

        $this->notifyTeam($plan, $client);

        return $plan;
    }

    /** Lock the plan row and require that it is still awaiting the client. */
    private function lockOpen(ContentMonthlyPlan $plan): void
    {
        $status = ContentMonthlyPlan::whereKey($plan->id)->lockForUpdate()->value('status');

        if ($status !== ContentMonthlyPlan::SENT) {
            $this->fail('plan', 'This plan is not awaiting your approval.');
        }
    }

    private function record(ContentPost $post, User $user, string $action, ?string $comment): void
    {
        ContentApproval::create([
            'content_post_id' => $post->id,
            'reviewer_id'     => $user->id,
            'action'          => $action,
            'comment'         => $comment,
            'created_at'      => now(),
        ]);
    }

    private function notifyTeam(ContentMonthlyPlan $plan, User $client): void
    {
        $team = User::query()->where('is_active', true)
            ->where(fn (Builder $q) => $q
                ->whereKey($plan->sent_by)
                ->orWhereHas('roles', fn ($r) => $r->where('name', 'marketing_manager')->where('guard_name', Rbac::GUARD)))
            ->get();

        $this->notify($team, new ContentPlanDecisionNotification($plan, $client));
    }

    private function notify(Collection $users, object $notification): void
    {
        foreach ($users as $user) {
            try {
                $user->notify($notification);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
