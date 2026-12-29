<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Brand;
use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Models\SocialAccount;
use App\Models\User;

/**
 * JSON payloads for the Social Content module, shared by the web controllers
 * (which serve both Blade and the React SPA) and the API routes.
 */
trait SerializesContent
{
    protected function contentUser(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'designation' => $user->designation,
        ];
    }

    protected function contentMediaPayload(ContentMedia $media): array
    {
        return [
            'id' => $media->id,
            'file_name' => $media->file_name,
            'mime_type' => $media->mime_type,
            'media_type' => $media->media_type,
            'file_size' => $media->file_size,
            'formatted_size' => $media->formattedFileSize(),
            'caption' => $media->caption,
            'sort_order' => $media->sort_order,
            'is_image' => $media->isImage(),
            'is_video' => $media->isVideo(),
        ];
    }

    protected function contentPostSummary(ContentPost $post): array
    {
        $firstMedia = $post->relationLoaded('media') ? $post->media->first() : null;
        $platforms = $post->relationLoaded('platformSchedules')
            ? $post->platformSchedules->pluck('platform')->unique()->values()->all()
            : [];

        return [
            'id' => $post->id,
            'title' => $post->title,
            'brand_id' => $post->brand_id,
            'brand_name' => $post->brand?->name,
            'brand_color' => $post->brand?->primary_color,
            'client_id' => $post->client_id,
            'client_name' => $post->client?->company ?? $post->client?->name,
            'post_type' => $post->post_type,
            'post_type_label' => $post->postTypeLabel(),
            'post_type_icon' => $post->postTypeIcon(),
            'status' => $post->status,
            'status_label' => $post->statusLabel(),
            'scheduled_at' => optional($post->scheduled_at)->toIso8601String(),
            'scheduled_date' => optional($post->scheduled_at)->format('Y-m-d'),
            'display_time' => optional($post->scheduled_at)->format('h:i A'),
            'published_at' => optional($post->published_at)->toIso8601String(),
            'assignee' => $this->contentUser($post->assignee),
            'reviewer' => $this->contentUser($post->reviewer),
            'platforms' => $platforms,
            'platform_schedules' => $post->relationLoaded('platformSchedules')
                ? $post->platformSchedules->map(fn ($s) => ['id' => $s->id, 'platform' => $s->platform, 'published_url' => $s->published_url])->values()->all()
                : [],
            'media_count' => $post->relationLoaded('media') ? $post->media->count() : (int) ($post->media_count ?? 0),
            'first_media' => $firstMedia ? $this->contentMediaPayload($firstMedia) : null,
            'approval_required' => (bool) $post->approval_required,
            'client_visible' => (bool) $post->client_visible,
            'is_missed' => (bool) $post->is_missed,
            'created_at' => optional($post->created_at)->toIso8601String(),
            'updated_at' => optional($post->updated_at)->toIso8601String(),
        ];
    }

    protected function contentPostPayload(ContentPost $post): array
    {
        $post->loadMissing([
            'brand',
            'client',
            'contentCreator',
            'assignee',
            'reviewer',
            'publisher',
            'media',
            'platformSchedules.socialAccount',
            'approvals.reviewer',
            'activityLogs.user',
            'tasks.assignee',
        ]);

        $user = request()->user();

        return $this->contentPostSummary($post) + [
            'needs_client_approval' => \App\Services\ContentApprovalLock::needsClient($post),
            'caption' => $post->caption,
            'drive_link' => $post->brand?->drive_link ?? $post->drive_link,
            'hashtags' => $post->hashtags,
            'timezone' => $post->timezone,
            'scheduled_time' => optional($post->scheduled_at)->format('H:i'),
            'internal_notes' => $post->internal_notes,
            'failure_reason' => $post->failure_reason,
            'publishing_notes' => $post->publishing_notes,
            'published_url' => $post->published_url,
            'content_creator' => $this->contentUser($post->contentCreator),
            'publisher' => $this->contentUser($post->publisher),
            'brand' => $post->brand ? $this->contentBrandPayload($post->brand) : null,
            'client' => $post->client ? [
                'id' => $post->client->id,
                'name' => $post->client->name,
                'company' => $post->client->company,
            ] : null,
            'media' => $post->media->map(fn (ContentMedia $media) => $this->contentMediaPayload($media))->values(),
            'platform_schedules' => $post->platformSchedules->map(fn ($schedule) => [
                'id' => $schedule->id,
                'platform' => $schedule->platform,
                'platform_label' => SocialAccount::PLATFORMS[$schedule->platform] ?? ucfirst(str_replace('_', ' ', (string) $schedule->platform)),
                'scheduled_at' => optional($schedule->scheduled_at)->toIso8601String(),
                'status' => $schedule->status,
                'social_account' => $schedule->socialAccount ? [
                    'id' => $schedule->socialAccount->id,
                    'account_name' => $schedule->socialAccount->account_name,
                    'username' => $schedule->socialAccount->username,
                ] : null,
            ])->values(),
            'approvals' => $post->approvals->map(fn ($approval) => [
                'id' => $approval->id,
                'action' => $approval->action,
                'comment' => $approval->comment,
                'created_at' => optional($approval->created_at)->toIso8601String(),
                'reviewer' => $this->contentUser($approval->reviewer),
            ])->values(),
            'activity_logs' => $post->activityLogs->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'field_name' => $log->field_name,
                'old_value' => $log->old_value,
                'new_value' => $log->new_value,
                'created_at' => optional($log->created_at)->toIso8601String(),
                'user' => $this->contentUser($log->user),
            ])->values(),
            'tasks' => $post->tasks->map(fn ($task) => [
                'id' => $task->id,
                'title' => $task->title,
                'status' => $task->status,
                'priority' => $task->priority,
                'due_date' => optional($task->due_date)->toDateString(),
                'assignee' => $this->contentUser($task->assignee),
            ])->values(),
            'abilities' => [
                'update' => $user?->can('update', $post) ?? false,
                'delete' => $user?->can('delete', $post) ?? false,
                'schedule' => $user?->can('schedule', $post) ?? false,
                'publish' => $user?->can('publish', $post) ?? false,
                'review' => $user?->can('review', $post) ?? false,
                'submit_review' => $user?->can('submitReview', $post) ?? false,
                'assign' => $user?->can('assign', $post) ?? false,
            ],
        ];
    }

    protected function contentBrandPayload(Brand $brand): array
    {
        $payload = [
            'id' => $brand->id,
            'customer_id' => $brand->customer_id,
            'name' => $brand->name,
            'slug' => $brand->slug,
            'website' => $brand->website,
            'drive_link' => $brand->drive_link,
            'industry' => $brand->industry,
            'description' => $brand->description,
            'color' => $brand->color,
            'primary_color' => $brand->primary_color,
            'is_active' => (bool) $brand->is_active,
            'logo_url' => $brand->logo_path ? asset('storage/' . ltrim($brand->logo_path, '/')) : null,
            'client' => $brand->client ? [
                'id' => $brand->client->id,
                'name' => $brand->client->name,
                'company' => $brand->client->company,
            ] : null,
            'social_accounts_count' => $brand->social_accounts_count ?? ($brand->relationLoaded('socialAccounts') ? $brand->socialAccounts->count() : null),
            'content_posts_count' => $brand->content_posts_count ?? null,
            'created_at' => optional($brand->created_at)->toIso8601String(),
        ];

        if ($brand->relationLoaded('socialAccounts')) {
            $payload['social_accounts'] = $brand->socialAccounts
                ->map(fn (SocialAccount $account) => $this->contentSocialAccountPayload($account))
                ->values();
        }

        return $payload;
    }

    protected function contentFormMeta($brands, $employees, $reviewers, $clients, $projects = null): array
    {
        $userSummary = fn ($user) => [
            'id' => $user->id,
            'name' => $user->name,
            'designation' => $user->designation,
        ];

        return [
            'brands' => $brands->map(fn (Brand $brand) => $this->contentBrandPayload($brand))->values(),
            'projects' => collect($projects ?? [])->map(fn ($project) => [
                'id' => $project->id,
                'name' => $project->title,
                'department' => $project->department,
                'customer_id' => $project->customer_id,
            ])->values(),
            'clients' => $clients->map(fn ($client) => [
                'id' => $client->id,
                'name' => $client->name,
                'company' => $client->company,
            ])->values(),
            'employees' => $employees->map($userSummary)->values(),
            'reviewers' => $reviewers->map($userSummary)->values(),
            'platforms' => SocialAccount::PLATFORMS,
            'post_types' => ContentPost::POST_TYPES,
            'statuses' => ContentPost::STATUSES,
        ];
    }

    protected function contentSocialAccountPayload(SocialAccount $account): array
    {
        return [
            'id' => $account->id,
            'brand_id' => $account->brand_id,
            'platform' => $account->platform,
            'platform_label' => $account->platformLabel(),
            'platform_icon' => $account->platformIcon(),
            'account_name' => $account->account_name,
            'username' => $account->username,
            'platform_account_id' => $account->platform_account_id,
            'profile_url' => $account->profile_url,
            'avatar_url' => $account->avatar_url,
            'connection_status' => $account->connection_status,
            'notes' => $account->notes,
            'is_active' => (bool) $account->is_active,
        ];
    }
}