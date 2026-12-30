<?php

namespace App\Models;

use App\Events\LeadCreated;
use App\Events\LeadStatusChanged;
use App\Rbac\Concerns\Auditable;
use App\Rbac\HasDataScope;
use App\Services\ProjectInvoiceService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Lead extends Model
{
    /** @use HasFactory<\Database\Factories\LeadFactory> */
    use Auditable, HasFactory, HasDataScope;

    /** Audit module label. */
    protected $auditModule = 'leads';
    use SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'company',
        'source',
        'lead_sheet_id',
        'status',
        'assigned_to',
        'extra_fields',
        'created_by',
        'converted_to_customer_id',
    ];

    protected $casts = [
        'extra_fields' => 'array',
    ];

    /**
     * One hook for "a lead exists now", covering the web form, the API, the
     * mobile app and the Meta CSV import. A trigger wired per-screen is a trigger
     * the next import path forgets.
     */
    protected static function booted(): void
    {
        static::created(function (self $lead): void {
            DB::afterCommit(fn () => event(new LeadCreated($lead, auth()->id())));
        });
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(LeadSheet::class, 'lead_sheet_id');
    }

    /**
     * Extra fields with Meta-style slug values converted to readable text.
     *
     * @return array<string, string>
     */
    public function getFormattedExtraFieldsAttribute(): array
    {
        $fields = $this->extra_fields ?? [];
        if (! is_array($fields) || $fields === []) {
            return [];
        }

        $formatted = [];
        foreach ($fields as $label => $value) {
            $formatted[$label] = self::humanizeExtraValue($value);
        }

        return $formatted;
    }

    /**
     * Convert Meta lead export slug values into readable text.
     */
    public static function humanizeExtraValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        // Fix accidental spaces in thousand separators: "25, 000" → "25,000"
        $value = preg_replace('/(\d),\s+(\d)/', '$1,$2', $value) ?? $value;

        $boolMap = [
            'true' => 'Yes',
            'false' => 'No',
            'yes' => 'Yes',
            'no' => 'No',
            '1' => 'Yes',
            '0' => 'No',
        ];

        $lower = strtolower($value);
        if (isset($boolMap[$lower])) {
            return $boolMap[$lower];
        }

        // Keep emails, URLs, and @handles as-is
        if (
            filter_var($value, FILTER_VALIDATE_EMAIL)
            || preg_match('#^(https?://|www\.)#i', $value)
            || str_starts_with($value, '@')
        ) {
            return $value;
        }

        // Already readable (no underscores / slug dashes)
        if (! str_contains($value, '_') && ! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)+$/i', $value)) {
            return $value;
        }

        $value = str_replace('_', ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;
        $value = preg_replace('/\(\s+/', '(', $value) ?? $value;
        $value = preg_replace('/\s+\)/', ')', $value) ?? $value;
        // Space after comma only when followed by a letter (not thousand separators like 25,000)
        $value = preg_replace('/,\s*(?=[A-Za-z])/', ', ', $value) ?? $value;
        $value = preg_replace('/\s*-\s*/', ' - ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;
        $value = trim($value);

        // Title-case words, keep numbers/punctuation intact
        $parts = preg_split('/(\s+|-|\(|\))/', $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];
        $result = '';
        foreach ($parts as $part) {
            if ($part === '' || preg_match('/^(\s+|-|\(|\))$/', $part)) {
                $result .= $part;
                continue;
            }

            if (preg_match('/^\d/', $part)) {
                $result .= $part;
                continue;
            }

            // Preserve & and similar short tokens
            if (in_array($part, ['&', '/', '|'], true)) {
                $result .= $part;
                continue;
            }

            $words = explode(' ', $part);
            $cased = [];
            foreach ($words as $word) {
                if ($word === '') {
                    continue;
                }
                if (preg_match('/^\d/', $word) || in_array($word, ['&', '/', '|'], true)) {
                    $cased[] = $word;
                    continue;
                }
                $cased[] = ucwords(strtolower($word));
            }
            $result .= implode(' ', $cased);
        }

        // Normalize " - " after split (dashes were captured alone)
        $result = preg_replace('/\s*-\s*/', ' - ', $result) ?? $result;
        $result = preg_replace('/\s+/', ' ', $result) ?? $result;

        return trim($result);
    }

    /**
     * Get the user that created this lead
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the employee assigned to this lead
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Get status transition history
     */
    public function statusLogs()
    {
        return $this->hasMany(LeadStatusLog::class)->latest();
    }

    /**
     * Change lead status with audit logging
     */
    public function recordStatusChange(string $newStatus, ?int $userId = null, ?string $notes = null): void
    {
        $oldStatus = $this->status;
        if ($oldStatus === $newStatus) {
            return;
        }

        $userId = $userId ?? auth()->id() ?? $this->assigned_to ?? $this->created_by;

        $this->update(['status' => $newStatus]);

        LeadStatusLog::create([
            'lead_id' => $this->id,
            'changed_by' => $userId,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'notes' => $notes,
        ]);

        LeadActivity::create([
            'lead_id' => $this->id,
            'user_id' => $userId,
            'activity_type' => 'status_changed',
            'description' => 'Status changed: ' . ucfirst(str_replace('_', ' ', $oldStatus)) . ' → ' . ucfirst(str_replace('_', ' ', $newStatus)) . ($notes ? " ({$notes})" : ''),
            'old_value' => $oldStatus,
            'new_value' => $newStatus,
        ]);

        $lead = $this;
        DB::afterCommit(fn () => event(new LeadStatusChanged($lead, $oldStatus, $newStatus, $userId)));
    }

    /**
     * Get all activities for this lead
     */
    public function activities()
    {
        return $this->hasMany(LeadActivity::class)->latest();
    }

    /**
     * Get all notes for this lead
     */
    public function notes()
    {
        return $this->hasMany(LeadNote::class)->latest();
    }

    /**
     * Get public notes (visible to all)
     */
    public function publicNotes()
    {
        return $this->hasMany(LeadNote::class)->where('is_internal', false)->latest();
    }

    /**
     * Get internal notes (admin only)
     */
    public function internalNotes()
    {
        return $this->hasMany(LeadNote::class)->where('is_internal', true)->latest();
    }

    /**
     * Scope to filter leads by status
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope to filter leads by source
     */
    public function scopeBySource($query, $source)
    {
        return $query->where('source', $source);
    }

    /**
     * Get all follow-ups for this lead
     */
    public function followups()
    {
        return $this->hasMany(LeadFollowup::class)->orderBy('followup_date');
    }

    /**
     * Get pending follow-ups
     */
    public function pendingFollowups()
    {
        return $this->hasMany(LeadFollowup::class)->where('status', 'pending')->orderBy('followup_date');
    }

    /**
     * Get the customer this lead was converted to
     */
    public function convertedCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'converted_to_customer_id');
    }

    /**
     * Every campaign mail addressed to this lead, newest first.
     *
     * This is what the Emails tab on the lead page reads and what the cooldown
     * guard and the "not emailed in N days" segment rule count.
     */
    public function marketingRecipients(): HasMany
    {
        return $this->hasMany(MarketingCampaignRecipient::class)->latest('id');
    }

    /**
     * Check if lead is converted
     */
    public function isConverted(): bool
    {
        return !is_null($this->converted_to_customer_id);
    }

    /**
     * Convert this lead into a Customer (or link an existing Customer with matching email)
     * inside a transaction and move the lead to $targetStatus ('won' or 'converted').
     *
     * @return array{customer: Customer, created: bool}
     */
    public function convertOrLinkCustomer(?int $actorId = null, string $targetStatus = 'converted'): array
    {
        $actorId = $actorId ?? auth()->id() ?? $this->assigned_to ?? $this->created_by;

        return DB::transaction(function () use ($actorId, $targetStatus) {
            if ($this->converted_to_customer_id) {
                $existingById = Customer::find($this->converted_to_customer_id);
                if ($existingById) {
                    if ($this->status !== $targetStatus) {
                        $this->recordStatusChange($targetStatus, $actorId, "Linked to customer: {$existingById->name}");
                    }

                    return ['customer' => $existingById, 'created' => false];
                }
            }

            $email = trim((string) ($this->email ?? ''));
            $existingByEmail = $email !== ''
                ? Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [strtolower($email)])->first()
                : null;

            $created = false;
            if ($existingByEmail) {
                $customer = $existingByEmail;
            } else {
                $customer = Customer::create([
                    'name' => $this->name,
                    'email' => $this->email,
                    'phone' => $this->phone,
                    'company' => $this->company,
                    'status' => 'active',
                    'created_by' => $actorId,
                    'assigned_to' => $this->assigned_to,
                ]);
                app(\App\Services\ClientPortalProvisioningService::class)->ensureUser($customer);
                $created = true;
            }

            $this->update(['converted_to_customer_id' => $customer->id]);

            $note = $created
                ? "Converted to customer: {$customer->name}"
                : "Linked to existing customer: {$customer->name}";

            if ($this->status !== $targetStatus) {
                $this->recordStatusChange($targetStatus, $actorId, $note);
            }

            LeadActivity::create([
                'lead_id' => $this->id,
                'user_id' => $actorId,
                'activity_type' => 'converted',
                'description' => $created
                    ? "Lead converted to customer: {$customer->name}"
                    : "Lead linked to existing customer: {$customer->name}",
                'old_value' => null,
                'new_value' => "Customer #{$customer->id}",
            ]);

            return ['customer' => $customer, 'created' => $created];
        });
    }

    /**
     * Full "Push to client" workflow when marking a Lead as Won or Converting:
     * creates/links a Customer, creates a Project with Deal Value + Team Onboarding,
     * optionally books an upfront payment, and updates the Lead status.
     *
     * @param  array<string, mixed>  $input
     * @return array{customer: Customer, customer_created: bool, project: Project}
     */
    public function pushToClientAndProject(int $actorId, array $input, string $targetStatus = 'won'): array
    {
        return DB::transaction(function () use ($actorId, $input, $targetStatus) {
            $clientMode = ($input['client_mode'] ?? 'new') === 'existing' ? 'existing' : 'new';
            $customerCreated = false;

            if ($clientMode === 'existing' && ! empty($input['existing_customer_id'])) {
                $customer = Customer::findOrFail((int) $input['existing_customer_id']);
            } else {
                $clientName = trim((string) ($input['client_name'] ?? '')) ?: $this->name;
                $contactPerson = trim((string) ($input['contact_person'] ?? ''));
                $mobile = trim((string) ($input['mobile'] ?? '')) ?: ($this->phone ?: null);
                $email = trim((string) ($input['email'] ?? '')) ?: (string) ($this->email ?? '');

                $existing = $email !== ''
                    ? Customer::query()->whereRaw('LOWER(TRIM(email)) = ?', [strtolower($email)])->first()
                    : null;

                if (! $existing && $mobile !== null && $mobile !== '') {
                    $digits = preg_replace('/\D+/', '', $mobile);
                    $tail = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
                    if (strlen($tail) >= 7) {
                        $existing = Customer::query()
                            ->whereNotNull('phone')
                            ->where('phone', '!=', '')
                            ->whereRaw("RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '.', ''), 10) = ?", [$tail])
                            ->first();
                    }
                }

                if ($existing) {
                    $customer = $existing;
                } else {
                    $customer = Customer::create([
                        'name' => $contactPerson !== '' ? $contactPerson : $clientName,
                        'company' => $clientName,
                        'email' => $email,
                        'phone' => $mobile,
                        'status' => 'active',
                        'created_by' => $actorId,
                        'assigned_to' => $this->assigned_to ?? $actorId,
                    ]);
                    app(\App\Services\ClientPortalProvisioningService::class)->ensureUser($customer);
                    $customerCreated = true;

                    if ($contactPerson !== '') {
                        CustomerContact::create([
                            'customer_id' => $customer->id,
                            'name' => $contactPerson,
                            'phone' => $mobile,
                            'email' => $email !== '' ? $email : null,
                            'is_primary' => true,
                        ]);
                    }
                }
            }

            $leadUserId = ! empty($input['project_lead_id']) ? (int) $input['project_lead_id'] : null;
            $teamMemberIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($input['team_member_ids'] ?? []))
            )));

            $department = null;
            if ($leadUserId) {
                $department = User::where('id', $leadUserId)->value('department');
            }
            if (! $department && ! empty($teamMemberIds)) {
                $department = User::whereIn('id', $teamMemberIds)->whereNotNull('department')->value('department');
            }

            $dealValue = round(max(0, (float) ($input['deal_value'] ?? 0)), 2);
            $bookedNow = round(max(0, (float) ($input['payment_booked_now'] ?? 0)), 2);
            $startDate = ! empty($input['start_date']) ? $input['start_date'] : now()->toDateString();

            $project = Project::create([
                'title' => trim((string) ($input['project_name'] ?? '')) ?: ($customer->company ?: $customer->name),
                'description' => trim((string) ($input['project_description'] ?? '')) ?: null,
                'customer_id' => $customer->id,
                'client_name' => $customer->company ?: $customer->name,
                'client_visible' => true,
                'department' => $department,
                'start_date' => $startDate,
                'due_date' => ! empty($input['delivery_date']) ? $input['delivery_date'] : null,
                'deal_value' => $dealValue,
                'status' => 'active',
                'color' => 'indigo',
                'created_by' => $actorId,
            ]);

            $memberSync = [];
            foreach ($teamMemberIds as $uid) {
                $memberSync[$uid] = ['role' => 'member'];
            }
            if ($leadUserId) {
                $memberSync[$leadUserId] = ['role' => 'lead'];
            }
            if ($memberSync !== []) {
                $project->members()->sync($memberSync);
            }

            if ($bookedNow > 0) {
                ProjectPayment::create([
                    'project_id' => $project->id,
                    'customer_id' => $customer->id,
                    'amount' => $bookedNow,
                    'payment_date' => $startDate,
                    'payment_type' => 'upfront',
                    'label' => 'Booked on deal win',
                    'payment_method' => 'bank_transfer',
                    'recorded_by' => $actorId,
                ]);
                $project->syncCompletionState();
            }

            $serviceIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($input['service_ids'] ?? []))
            )));
            $otherServiceName = trim((string) ($input['other_service_name'] ?? '')) ?: null;
            $otherServiceAmount = round(max(0, (float) ($input['other_service_amount'] ?? 0)), 2);

            $invoice = ProjectInvoiceService::ensureForProject(
                $project,
                $actorId,
                $bookedNow,
                $startDate,
                $serviceIds,
                $otherServiceName,
                $otherServiceAmount
            );

            $this->update(['converted_to_customer_id' => $customer->id]);

            $clientLabel = $customer->company ?: $customer->name;
            $note = "Pushed to client: {$clientLabel} · Project: {$project->title}";
            if ($this->status !== $targetStatus) {
                $this->recordStatusChange($targetStatus, $actorId, $note);
            }

            LeadActivity::create([
                'lead_id' => $this->id,
                'user_id' => $actorId,
                'activity_type' => 'converted',
                'description' => $note,
                'old_value' => null,
                'new_value' => "Customer #{$customer->id} / Project #{$project->id}",
            ]);

            CustomerActivity::create([
                'customer_id' => $customer->id,
                'user_id' => $actorId,
                'action' => 'deal_pushed',
                'title' => 'Deal won & project created',
                'description' => "{$project->title} (Deal ₹" . number_format($dealValue) . ($bookedNow > 0 ? ' · Booked ₹' . number_format($bookedNow) : '') . ')',
            ]);

            return [
                'customer' => $customer,
                'customer_created' => $customerCreated,
                'project' => $project,
                'invoice' => $invoice,
            ];
        });
    }

    /**
     * Auto-update status based on activities
     */
    public function autoUpdateStatus(?int $userId = null): void
    {
        // Don't auto-update if already converted, won, or lost
        if (in_array($this->status, ['converted', 'won', 'lost'], true)) {
            return;
        }

        $userId = $userId ?? auth()->id() ?? $this->created_by;

        $completedFollowups = $this->followups()->where('status', 'completed')->count();
        $notesCount = $this->notes()->where('is_internal', false)->count();
        $activitiesCount = $this->activities()->count();

        // Auto-progress from "new" to "contacted"
        if ($this->status === 'new') {
            if ($completedFollowups > 0 || $notesCount > 0 || $activitiesCount > 1) {
                $oldStatus = $this->status;
                $this->update(['status' => 'contacted']);
                \App\Models\LeadActivity::create([
                    'lead_id' => $this->id,
                    'user_id' => $userId,
                    'activity_type' => 'status_changed',
                    'description' => 'Status automatically updated: New → Contacted (first interaction)',
                    'old_value' => $oldStatus,
                    'new_value' => 'contacted',
                ]);
            }
        }
        // Auto-progress from "contacted" to "qualified"
        elseif ($this->status === 'contacted') {
            if ($completedFollowups >= 2 || ($notesCount >= 2 && $completedFollowups >= 1)) {
                $oldStatus = $this->status;
                $this->update(['status' => 'qualified']);
                \App\Models\LeadActivity::create([
                    'lead_id' => $this->id,
                    'user_id' => $userId,
                    'activity_type' => 'status_changed',
                    'description' => 'Status automatically updated: Contacted → Qualified (sufficient engagement)',
                    'old_value' => $oldStatus,
                    'new_value' => 'qualified',
                ]);
            }
        }
    }

    /**
     * Strict email check requiring user@domain.tld (2+ alpha TLD, rejects test@invalid or @gmail.x).
     */
    public static function isValidEmail(?string $email): bool
    {
        if ($email === null) {
            return false;
        }
        $trimmed = trim($email);
        if ($trimmed === '' || mb_strlen($trimmed) > 255) {
            return false;
        }

        return filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false
            && preg_match('/^[^\s@]+@(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/', $trimmed) === 1;
    }

    /**
     * Shared email and phone validation rules for creating/updating Leads.
     *
     * @return array<string, mixed>
     */
    public static function contactValidationRules(bool $isUpdate = false, ?int $ignoreLeadId = null): array
    {
        $prefix = $isUpdate ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$prefix, 'string', 'max:255'],
            'email' => [
                ...$prefix,
                'string',
                'max:255',
                'email:rfc,filter',
                'regex:/^[^\s@]+@(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,}$/',
                function (string $attribute, mixed $value, \Closure $fail) use ($ignoreLeadId): void {
                    $normalized = strtolower(trim((string) $value));
                    if ($normalized === '') {
                        return;
                    }
                    $existing = static::query()
                        ->whereRaw('LOWER(TRIM(email)) = ?', [$normalized])
                        ->when($ignoreLeadId !== null, fn ($q) => $q->where('id', '!=', $ignoreLeadId))
                        ->first(['id', 'name']);
                    if ($existing) {
                        $fail("A lead with this email already exists ({$existing->name}).");
                    }
                },
            ],
            'phone' => [
                'nullable',
                'string',
                'max:30',
                function (string $attribute, mixed $value, \Closure $fail) use ($ignoreLeadId): void {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }
                    $str = trim((string) $value);
                    if (preg_match('/[A-Za-z]/', $str)) {
                        $fail('Phone number cannot contain letters.');

                        return;
                    }
                    if (! preg_match('/^[+\d\s().-]+$/', $str)) {
                        $fail('Phone number may only contain digits, +, spaces, hyphens, or parentheses.');

                        return;
                    }
                    $digits = preg_replace('/\D+/', '', $str) ?? '';
                    if (strlen($digits) < 7 || strlen($digits) > 15) {
                        $fail('Please enter a valid phone number containing 7 to 15 digits.');

                        return;
                    }

                    $phoneKey = strlen($digits) > 10 ? substr($digits, -10) : $digits;
                    $existing = static::query()
                        ->whereNotNull('phone')
                        ->where('phone', '!=', '')
                        ->whereRaw(
                            "RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', ''), 10) = ?",
                            [$phoneKey]
                        )
                        ->when($ignoreLeadId !== null, fn ($q) => $q->where('id', '!=', $ignoreLeadId))
                        ->first(['id', 'name']);
                    if ($existing) {
                        $fail("A lead with this phone number already exists ({$existing->name}).");
                    }
                },
            ],
        ];
    }

    /**
     * Friendly error messages paired with contactValidationRules().
     *
     * @return array<string, string>
     */
    public static function contactValidationMessages(): array
    {
        return [
            'email.email' => 'Please enter a valid email address (e.g. name@company.com).',
            'email.regex' => 'Please enter a valid email address with a valid domain extension (e.g. name@company.com).',
        ];
    }
}
