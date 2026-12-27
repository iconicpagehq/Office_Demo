<?php

namespace App\Services;

use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class ClientPortalQueryService
{
    public function __construct(private readonly ClientPortalAccessService $access)
    {
    }

    public function eligibleCustomers(User $user): Collection
    {
        return $this->access->eligibleCustomers($user)->get(['customers.id', 'customers.name']);
    }

    public function resolveCustomerId(User $user, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
            abort(404);
        }

        $customerId = (int) $value;
        $eligible = $this->access->eligibleCustomers($user)->where('customers.id', $customerId)->exists();

        abort_unless($eligible, 404);

        return $customerId;
    }

    public function projects(User $user, ?int $customerId = null): Builder
    {
        return Project::query()
            ->select([
                'projects.id',
                'projects.title',
                'projects.customer_id',
                'projects.status',
                'projects.color',
                'projects.due_date',
                'projects.client_update',
                'projects.client_updated_at',
                'projects.created_at',
            ])
            ->whereIn('projects.customer_id', $this->access->eligibleCustomerIds($user))
            ->when($customerId !== null, fn (Builder $query) => $query->where('projects.customer_id', $customerId))
            ->where('projects.client_visible', true)
            ->where('projects.status', '!=', 'archived')
            ->with('customer:id,name')
            ->withCount([
                'tasks as total_tasks_count',
                'tasks as completed_tasks_count' => fn (Builder $query) => $query->where('status', 'completed'),
            ]);
    }

    public function findProject(User $user, int $projectId): Project
    {
        return $this->projects($user)->findOrFail($projectId);
    }

    public function socialPosts(User $user, ?int $customerId = null, array $filters = []): Builder
    {
        $query = $this->visibleSocialPostsQuery($user, $customerId)
            ->select([
                'content_posts.id',
                'content_posts.client_id',
                'content_posts.brand_id',
                'content_posts.title',
                'content_posts.post_type',
                'content_posts.caption',
                'content_posts.drive_link',
                'content_posts.hashtags',
                'content_posts.scheduled_at',
                'content_posts.timezone',
                'content_posts.status',
                'content_posts.published_at',
                'content_posts.published_url',
                'content_posts.created_at',
            ])
            ->with([
                'customer:id,name',
                'brand:id,name,color',
                'media:id,content_post_id,file_name,file_path,file_size,mime_type,media_type,sort_order,caption',
                'platformSchedules:id,content_post_id,platform,scheduled_at,status,published_at,published_url',
            ]);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $searchQuery) use ($search) {
                $searchQuery
                    ->where('content_posts.title', 'like', "%{$search}%")
                    ->orWhere('content_posts.caption', 'like', "%{$search}%")
                    ->orWhere('content_posts.hashtags', 'like', "%{$search}%")
                    ->orWhereHas('brand', fn (Builder $brandQuery) => $brandQuery->where('name', 'like', "%{$search}%"));
            });
        }

        $platform = trim((string) ($filters['platform'] ?? ''));
        if ($platform !== '') {
            $query->whereHas(
                'platformSchedules',
                fn (Builder $scheduleQuery) => $scheduleQuery->where('platform', $platform)
            );
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('content_posts.status', $status);
        }

        $dateFrom = $filters['date_from'] ?? null;
        if ($dateFrom !== null && $dateFrom !== '') {
            $query->whereRaw('DATE(COALESCE(content_posts.published_at, content_posts.scheduled_at)) >= ?', [$dateFrom]);
        }

        $dateTo = $filters['date_to'] ?? null;
        if ($dateTo !== null && $dateTo !== '') {
            $query->whereRaw('DATE(COALESCE(content_posts.published_at, content_posts.scheduled_at)) <= ?', [$dateTo]);
        }

        $dateColumn = 'COALESCE(content_posts.published_at, content_posts.scheduled_at)';
        $sort = trim((string) ($filters['sort'] ?? 'newest'));

        $query->orderByRaw("{$dateColumn} IS NULL");

        if ($sort === 'oldest') {
            return $query
                ->orderByRaw("{$dateColumn} ASC")
                ->orderBy('content_posts.id');
        }

        return $query
            ->orderByRaw("{$dateColumn} DESC")
            ->orderByDesc('content_posts.id');
    }

    public function findSocialPost(User $user, int $postId): ContentPost
    {
        return $this->socialPosts($user)->findOrFail($postId);
    }

    public function invoices(User $user, ?int $customerId = null, array $filters = []): Builder
    {
        $query = Invoice::query()
            ->select([
                'invoices.id',
                'invoices.invoice_number',
                'invoices.customer_id',
                'invoices.invoice_date',
                'invoices.due_date',
                'invoices.subtotal',
                'invoices.tax_amount',
                'invoices.discount_amount',
                'invoices.total_amount',
                'invoices.status',
                'invoices.is_recurring',
                'invoices.created_at',
            ])
            ->whereIn('invoices.customer_id', $this->access->eligibleCustomerIds($user))
            ->when($customerId !== null, fn (Builder $query) => $query->where('invoices.customer_id', $customerId))
            ->where('invoices.status', '!=', 'draft')
            ->with('customer:id,name')
            ->withSum('payments as paid_amount', 'amount');

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where('invoices.invoice_number', 'like', "%{$search}%");
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('invoices.status', $status);
        }

        $dateFrom = $filters['date_from'] ?? null;
        if ($dateFrom !== null && $dateFrom !== '') {
            $query->whereDate('invoices.invoice_date', '>=', $dateFrom);
        }

        $dateTo = $filters['date_to'] ?? null;
        if ($dateTo !== null && $dateTo !== '') {
            $query->whereDate('invoices.invoice_date', '<=', $dateTo);
        }

        $sort = trim((string) ($filters['sort'] ?? 'newest'));

        return $sort === 'oldest'
            ? $query->orderBy('invoices.invoice_date')->orderBy('invoices.id')
            : $query->orderByDesc('invoices.invoice_date')->orderByDesc('invoices.id');
    }

    public function findInvoice(User $user, int $invoiceId): Invoice
    {
        return $this->invoices($user)->findOrFail($invoiceId);
    }

    public function findMedia(User $user, int $mediaId): ContentMedia
    {
        return ContentMedia::query()
            ->whereHas('post', fn (Builder $query) => $this->visibleSocialPostsQuery($user, null, $query))
            ->findOrFail($mediaId);
    }

    private function visibleSocialPostsQuery(User $user, ?int $customerId = null, ?Builder $query = null): Builder
    {
        return ($query ?? ContentPost::query())
            ->whereIn('content_posts.client_id', $this->access->eligibleCustomerIds($user))
            ->when($customerId !== null, fn (Builder $query) => $query->where('content_posts.client_id', $customerId))
            ->where('content_posts.client_visible', true)
            // Unapproved posts show only once they are part of a sent month plan,
            // so internal review stays internal.
            ->where(fn (Builder $query) => $query
                ->whereIn('content_posts.status', ['scheduled', 'published'])
                ->orWhere(fn (Builder $inPlan) => $inPlan
                    ->whereNotNull('content_posts.monthly_plan_id')
                    ->whereIn('content_posts.status', ContentMonthlyPlanService::REVIEW_STATUSES)));
    }
}
