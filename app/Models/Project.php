<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'client_name',
        'customer_id',
        'client_visible',
        'client_update',
        'client_updated_at',
        'department',
        'status',
        'color',
        'start_date',
        'due_date',
        'deal_value',
        'delivered_at',
        'created_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'due_date' => 'date',
        'deal_value' => 'decimal:2',
        'delivered_at' => 'datetime',
        'client_visible' => 'boolean',
        'client_updated_at' => 'datetime',
    ];

    /**
     * Alias 'name' to 'title' for backwards/cross-compatibility.
     */
    public function getNameAttribute(): string
    {
        return (string) ($this->attributes['title'] ?? '');
    }

    /**
     * All tasks belonging to this project.
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->latest('id');
    }

    /**
     * The user who created this project.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ProjectPayment::class)->orderByDesc('payment_date')->orderByDesc('id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('sort_order')->orderBy('due_date')->orderBy('id');
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(ProjectDeliverable::class)->orderByDesc('id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(ProjectUpdate::class)->orderByDesc('id');
    }

    public function members()
    {
        return $this->belongsToMany(User::class, 'project_members')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderByDesc('invoice_date')->orderByDesc('id');
    }

    public function paymentBooked(): float
    {
        if ($this->relationLoaded('payments')) {
            return round((float) $this->payments->sum('amount'), 2);
        }

        return round((float) $this->payments()->sum('amount'), 2);
    }

    public function paymentPending(): float
    {
        $deal = round((float) ($this->deal_value ?? 0), 2);
        return round(max(0, $deal - $this->paymentBooked()), 2);
    }

    public function paymentPercent(): int
    {
        $deal = (float) ($this->deal_value ?? 0);
        if ($deal <= 0) {
            return $this->paymentBooked() > 0 ? 100 : 0;
        }

        return (int) min(100, round(($this->paymentBooked() / $deal) * 100));
    }

    public function isFullyPaid(): bool
    {
        $deal = (float) ($this->deal_value ?? 0);
        if ($deal <= 0) {
            return true;
        }

        return $this->paymentPending() <= 0.009;
    }

    /**
     * Delivery + payment lifecycle:
     * A project is "completed" only when work is delivered AND full payment is in.
     */
    public function lifecycleState(): string
    {
        if ($this->status === 'archived') {
            return 'archived';
        }

        if ($this->status === 'completed') {
            return $this->isFullyPaid() ? 'completed' : 'delivered_due';
        }

        if ($this->delivered_at !== null) {
            return $this->isFullyPaid() ? 'completed' : 'delivered_due';
        }

        if ($this->status === 'on_hold') {
            return 'on_hold';
        }

        return 'in_progress';
    }

    public function lifecycleLabel(): string
    {
        return match ($this->lifecycleState()) {
            'completed' => 'Completed',
            'delivered_due' => 'Delivered · Payment due',
            'on_hold' => 'On hold',
            'archived' => 'Archived',
            default => 'In progress',
        };
    }

    /**
     * Keep projects.status synchronized with delivered_at + payment balance.
     */
    public function syncCompletionState(): void
    {
        if ($this->status === 'archived') {
            return;
        }

        if ($this->delivered_at !== null) {
            $nextStatus = $this->isFullyPaid() ? 'completed' : 'active';
            if ($this->status !== $nextStatus) {
                $this->forceFill(['status' => $nextStatus])->save();
            }
        } elseif ($this->status === 'completed') {
            // Legacy completed records without delivered_at stay completed unless reopened
            if ($this->isFullyPaid()) {
                return;
            }
            $this->forceFill(['delivered_at' => now(), 'status' => 'active'])->save();
        }
    }

    /**
     * Calculate task completion percentage (0 - 100).
     */
    public function completionPercentage(): int
    {
        return $this->completionPercentageFromCounts(
            $this->tasks->count(),
            $this->tasks->where('status', 'completed')->count()
        );
    }

    public function completionPercentageFromCounts(int $total, int $completed): int
    {
        if ($total === 0) {
            return 0;
        }

        return (int) round(($completed / $total) * 100);
    }

    /**
     * Total task count.
     */
    public function totalTasksCount(): int
    {
        return $this->tasks->count();
    }

    /**
     * Completed task count.
     */
    public function completedTasksCount(): int
    {
        return $this->tasks->where('status', 'completed')->count();
    }

    /**
     * Pending task count.
     */
    public function pendingTasksCount(): int
    {
        return $this->tasks->where('status', 'pending')->count();
    }

    /**
     * In-progress task count.
     */
    public function inProgressTasksCount(): int
    {
        return $this->tasks->where('status', 'in_progress')->count();
    }

    /**
     * Check if project is overdue.
     */
    public function isOverdue(): bool
    {
        return $this->due_date && $this->status !== 'completed' && $this->due_date->isPast();
    }

    /**
     * Color scheme for the project card accent.
     */
    public function colorConfig(): array
    {
        return match ($this->color) {
            'violet', 'purple' => [
                'border' => 'border-purple-500/20 dark:border-purple-500/30',
                'bg_gradient' => 'from-purple-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-purple-500/10 text-purple-700 dark:text-purple-300 border-purple-200 dark:border-purple-800',
                'bar' => 'bg-gradient-to-r from-purple-500 to-indigo-500',
                'accent' => 'text-purple-600 dark:text-purple-400',
            ],
            'emerald', 'green' => [
                'border' => 'border-emerald-500/20 dark:border-emerald-500/30',
                'bg_gradient' => 'from-emerald-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
                'bar' => 'bg-gradient-to-r from-emerald-500 to-teal-500',
                'accent' => 'text-emerald-600 dark:text-emerald-400',
            ],
            'amber', 'orange' => [
                'border' => 'border-amber-500/20 dark:border-amber-500/30',
                'bg_gradient' => 'from-amber-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-800',
                'bar' => 'bg-gradient-to-r from-amber-500 to-yellow-500',
                'accent' => 'text-amber-600 dark:text-amber-400',
            ],
            'rose', 'red' => [
                'border' => 'border-rose-500/20 dark:border-rose-500/30',
                'bg_gradient' => 'from-rose-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-rose-500/10 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-800',
                'bar' => 'bg-gradient-to-r from-rose-500 to-pink-500',
                'accent' => 'text-rose-600 dark:text-rose-400',
            ],
            'sky', 'cyan' => [
                'border' => 'border-sky-500/20 dark:border-sky-500/30',
                'bg_gradient' => 'from-sky-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-800',
                'bar' => 'bg-gradient-to-r from-sky-500 to-blue-500',
                'accent' => 'text-sky-600 dark:text-sky-400',
            ],
            default => [
                'border' => 'border-indigo-500/20 dark:border-indigo-500/30',
                'bg_gradient' => 'from-indigo-500/10 via-transparent to-transparent',
                'tag_bg' => 'bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800',
                'bar' => 'bg-gradient-to-r from-indigo-500 to-violet-500',
                'accent' => 'text-indigo-600 dark:text-indigo-400',
            ],
        };
    }

    public const DUPLICATE_MESSAGE = 'This client already has a project with this name in this department. Use a different name.';

    /**
     * Whether another live project has this name for the same client and department.
     * Archived projects do not count, so an old name can be used again.
     */
    public static function nameTaken(string $title, ?int $customerId, ?string $clientName, ?string $department, ?int $ignoreId = null): bool
    {
        $normalize = fn (?string $value) => mb_strtolower(trim((string) $value));

        $query = static::query()
            ->where('status', '!=', 'archived')
            ->whereRaw('LOWER(TRIM(title)) = ?', [$normalize($title)])
            ->whereRaw("LOWER(TRIM(COALESCE(department, ''))) = ?", [$normalize($department)])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId));

        if ($customerId !== null) {
            $query->where('customer_id', $customerId);
        } else {
            $query->whereNull('customer_id')
                ->whereRaw("LOWER(TRIM(COALESCE(client_name, ''))) = ?", [$normalize($clientName)]);
        }

        return $query->exists();
    }

    /**
     * Scope projects visible to a given user based on role, department, client ownership, and project onboarding.
     * - Admins see all projects.
     * - Sales Managers see all projects belonging to their Sales team (clients, converted leads, creators, or team members).
     * - Sales Employees see only projects converted from them / belonging to their own clients or created/assigned to them.
     * - Non-sales Managers see projects in their department plus any project they are onboarded on.
     * - Non-sales Employees see only projects they are onboarded on (team member, creator, or task/sub-task participant).
     */
    public function scopeForUser($query, User $user)
    {
        if ($user->isAdmin()) {
            return $query;
        }

        $isManager = $user->isManager();
        $isSales = $user->isSales();

        if ($isSales) {
            $ownerIds = $isManager
                ? array_map('intval', \App\Rbac\DataScope::teamIds($user))
                : [(int) $user->id];
            $adminIds = self::adminUserIds();

            return $query->where(function ($q) use ($ownerIds, $adminIds, $user) {
                $q->whereIn('created_by', $ownerIds)
                  ->orWhere(function ($customerScope) use ($ownerIds, $adminIds) {
                      if ($adminIds !== []) {
                          $customerScope->where(function ($notAdmin) use ($adminIds) {
                              $notAdmin->whereNull('created_by')
                                  ->orWhereNotIn('created_by', $adminIds);
                          });
                      }

                      $customerScope->whereHas('customer', function ($cq) use ($ownerIds) {
                          $cq->whereIn('customers.assigned_to', $ownerIds)
                             ->orWhereIn('customers.created_by', $ownerIds)
                             ->orWhereHas('convertedLeads', function ($lq) use ($ownerIds) {
                                 $lq->whereIn('leads.assigned_to', $ownerIds)
                                    ->orWhere(function ($lq2) use ($ownerIds) {
                                        $lq2->whereNull('leads.assigned_to')
                                            ->whereIn('leads.created_by', $ownerIds);
                                    });
                             });
                      });
                  })
                  ->orWhere(function ($memberScope) use ($ownerIds, $adminIds, $user) {
                      if ($adminIds !== []) {
                          $memberScope->where(function ($notAdmin) use ($adminIds) {
                              $notAdmin->whereNull('created_by')
                                  ->orWhereNotIn('created_by', $adminIds);
                          });
                      }
                      $memberScope->whereHas('members', fn ($mq) => $mq->whereIn('users.id', $ownerIds));
                  })
                  ->orWhereHas('members', fn ($mq) => $mq->where('users.id', $user->id))
                  ->orWhere(function ($taskScope) use ($ownerIds, $adminIds, $user) {
                      if ($adminIds !== []) {
                          $taskScope->where(function ($notAdmin) use ($adminIds) {
                              $notAdmin->whereNull('created_by')
                                  ->orWhereNotIn('created_by', $adminIds);
                          });
                      }
                      $taskScope->whereHas('tasks', function ($tq) use ($ownerIds, $user) {
                          $tq->whereIn('assigned_to', $ownerIds)
                             ->orWhereIn('assigned_by', $ownerIds)
                             ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
                      });
                  })
                  ->orWhereHas('tasks', function ($tq) use ($user) {
                      $tq->where('assigned_to', $user->id)
                         ->orWhere('assigned_by', $user->id)
                         ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
                  });
            });
        }

        return $query->where(function ($q) use ($user, $isManager) {
            $q->whereHas('members', fn ($mq) => $mq->where('users.id', $user->id))
              ->orWhereHas('tasks', function ($tq) use ($user) {
                  $tq->where('assigned_to', $user->id)
                     ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
              });
            if ($isManager && $user->department) {
                $q->orWhereRaw('LOWER(department) = ?', [strtolower((string) $user->department)]);
            }
        });
    }

    /**
     * Check if a user can access / view this project.
     */
    public function canBeAccessedBy(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isSales()) {
            $ownerIds = $user->isManager()
                ? array_map('intval', \App\Rbac\DataScope::teamIds($user))
                : [(int) $user->id];

            if ($this->created_by && in_array((int) $this->created_by, $ownerIds, true)) {
                return true;
            }

            if ($this->customer_id && ! $this->isCreatedByAdmin()) {
                $matchesCustomer = Customer::query()
                    ->where('id', $this->customer_id)
                    ->where(function ($cq) use ($ownerIds) {
                        $cq->whereIn('assigned_to', $ownerIds)
                           ->orWhereIn('created_by', $ownerIds)
                           ->orWhereHas('convertedLeads', function ($lq) use ($ownerIds) {
                               $lq->whereIn('assigned_to', $ownerIds)
                                  ->orWhere(function ($lq2) use ($ownerIds) {
                                      $lq2->whereNull('assigned_to')
                                          ->whereIn('created_by', $ownerIds);
                                  });
                           });
                    })
                    ->exists();
                if ($matchesCustomer) {
                    return true;
                }
            }

            if ($this->members()->whereIn('users.id', $ownerIds)->exists()) {
                return true;
            }

            return $this->tasks()->where(function ($q) use ($ownerIds, $user) {
                $q->whereIn('assigned_to', $ownerIds)
                  ->orWhereIn('assigned_by', $ownerIds)
                  ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
            })->exists();
        }

        if ($user->isManager() && $this->department && $user->department && strtolower((string) $this->department) === strtolower((string) $user->department)) {
            return true;
        }

        if ($this->members()->where('users.id', $user->id)->exists()) {
            return true;
        }

        return $this->tasks()->where(function ($q) use ($user) {
            $q->where('assigned_to', $user->id)
              ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
        })->exists();
    }

    /**
     * Check if a user can manage (edit or delete) this project.
     */
    public function canBeManagedBy(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($this->created_by && (int) $this->created_by === (int) $user->id) {
            return true;
        }

        if ($user->isManager() && $this->department && $user->department && strtolower((string) $this->department) === strtolower((string) $user->department)) {
            return true;
        }

        if ($user->isSales() && $user->isManager() && $this->customer_id && ! $this->isCreatedByAdmin()) {
            $teamIds = array_map('intval', \App\Rbac\DataScope::teamIds($user));
            if ($this->created_by && in_array((int) $this->created_by, $teamIds, true)) {
                return true;
            }

            $matchesTeamCustomer = Customer::query()
                ->where('id', $this->customer_id)
                ->where(function ($cq) use ($teamIds) {
                    $cq->whereIn('assigned_to', $teamIds)
                       ->orWhereIn('created_by', $teamIds)
                       ->orWhereHas('convertedLeads', fn ($lq) => $lq->whereIn('assigned_to', $teamIds)->orWhereIn('created_by', $teamIds));
                })
                ->exists();
            if ($matchesTeamCustomer) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private static function adminUserIds(): array
    {
        return array_map('intval', User::role(\App\Rbac\Rbac::ADMIN_ROLE)->pluck('id')->all());
    }

    private function isCreatedByAdmin(): bool
    {
        return $this->created_by !== null && in_array((int) $this->created_by, self::adminUserIds(), true);
    }

    /**
     * Status badge styling.
     */
    public function statusBadgeClasses(): string
    {
        return match ($this->status) {
            'completed' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800/50',
            'on_hold' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300 border border-amber-200 dark:border-amber-800/50',
            'archived' => 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300 border border-gray-200 dark:border-gray-600',
            default => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800/50',
        };
    }
}
