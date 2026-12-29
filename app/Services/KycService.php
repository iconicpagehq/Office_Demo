<?php

namespace App\Services;

use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;
use App\Models\EmployeeKycLog;
use App\Models\KycDocumentConfig;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The rules behind the employee KYC module.
 *
 * Statuses, completion scoring and the step-to-column mapping live here so the
 * employee screen, the HR console and the tests all agree on what "65% complete"
 * or "ready to verify" means. Controllers stay about HTTP.
 */
class KycService
{
    /**
     * Which JSON column each step writes into.
     *
     * @var array<string, list<string>>
     */
    private const STEP_COLUMNS = [
        'personal' => ['personal_information'],
        'address' => ['permanent_address', 'current_address'],
        'identity' => ['identity_information'],
        'bank' => ['bank_information'],
        'emergency' => ['emergency_contact'],
    ];

    /**
     * Memoised so a list of 20 records does not cost 20 config lookups.
     *
     * @var array<string, array{label: string, group: string, mandatory: bool}>|null
     */
    private ?array $catalogueCache = null;

    /**
     * The record for a user, created along with its document slots on first read.
     */
    public function recordFor(User $user): EmployeeKyc
    {
        $kyc = EmployeeKyc::firstOrCreate(['user_id' => $user->id], ['status' => 'not_started']);

        $this->syncDocuments($kyc);

        // A record created on this very request carries no completion yet: the
        // zero lives in the column default, not in the in-memory model.
        $this->refreshCompletion($kyc);

        return $kyc;
    }

    /**
     * The document checklist: config defaults with the HR overrides applied.
     *
     * @return array<string, array{label: string, group: string, mandatory: bool}>
     */
    public function catalogue(): array
    {
        if ($this->catalogueCache !== null) {
            return $this->catalogueCache;
        }

        $overrides = KycDocumentConfig::query()->get()->keyBy('document_key');

        $catalogue = [];

        foreach (config('employee_kyc.documents', []) as $key => $definition) {
            $override = $overrides->get($key);

            if ($override && ! $override->is_active) {
                continue;
            }

            $catalogue[$key] = [
                'label' => $definition['label'],
                'group' => $definition['group'],
                'mandatory' => $override && $override->is_mandatory !== null
                    ? $override->is_mandatory
                    : (bool) $definition['mandatory'],
            ];
        }

        return $this->catalogueCache = $catalogue;
    }

    /**
     * Forget the memo, so a change HR just saved is visible on the next read.
     */
    public function forgetCatalogue(): void
    {
        $this->catalogueCache = null;
    }

    /**
     * Whether one document type belongs on this employee's checklist.
     *
     * `applies_to` is the narrowest gate in the module: an intern cannot produce
     * an experience letter, so asking for one is not a missing document but a
     * question that does not apply. Applicability beats mandatoriness — HR can
     * mark a type mandatory for the company and it still stays off an intern's
     * list rather than making their submission impossible.
     */
    public function documentApplies(string $documentKey, EmployeeKyc $kyc): bool
    {
        $applies = config("employee_kyc.documents.$documentKey.applies_to");

        return ! is_array($applies) || in_array($kyc->employmentType(), $applies, true);
    }

    /**
     * The active checklist shrunk to what this employee can actually file.
     *
     * @return list<string> document keys
     */
    public function applicableKeys(EmployeeKyc $kyc): array
    {
        return array_values(array_filter(
            array_keys($this->catalogue()),
            fn (string $key) => $this->documentApplies($key, $kyc)
        ));
    }

    /**
     * Labels for the slots this employee is never asked for.
     *
     * The checklist simply gets shorter, which looks like an omission unless
     * something says why — both screens print this list.
     *
     * @return list<string>
     */
    public function skippedDocumentLabels(EmployeeKyc $kyc): array
    {
        return collect($this->catalogue())
            ->except($this->applicableKeys($kyc))
            ->pluck('label')
            ->values()
            ->all();
    }

    /**
     * Give the record one row per active document type, and keep the mandatory
     * flags honest when HR changes them.
     *
     * Existing uploads are never deleted by this: turning a type optional only
     * changes whether it blocks submission.
     */
    public function syncDocuments(EmployeeKyc $kyc): void
    {
        $catalogue = $this->catalogue();

        $existing = $kyc->documents()->get()->keyBy('document_key');

        foreach ($catalogue as $key => $definition) {
            $document = $existing->get($key);

            if (! $document) {
                EmployeeKycDocument::create([
                    'employee_kyc_id' => $kyc->id,
                    'user_id' => $kyc->user_id,
                    'document_key' => $key,
                    'label' => $definition['label'],
                    'is_mandatory' => $definition['mandatory'],
                    'status' => 'not_uploaded',
                ]);

                continue;
            }

            if ($document->label !== $definition['label'] || $document->is_mandatory !== $definition['mandatory']) {
                $document->forceFill([
                    'label' => $definition['label'],
                    'is_mandatory' => $definition['mandatory'],
                ])->save();
            }
        }
    }

    /**
     * Validation rules for one information step.
     *
     * `$sameAsPermanent` decides whether the current address has to be filled in
     * at all, so it is a rule input rather than a post-validation tweak.
     *
     * @return array<string, mixed>
     */
    public function rules(string $step, bool $sameAsPermanent = false): array
    {
        $genders = config('employee_kyc.genders');
        $marital = config('employee_kyc.marital_statuses');
        $relations = config('employee_kyc.relationships');
        $employmentTypes = config('employee_kyc.employment_types');
        $maxKb = (int) config('employee_kyc.max_file_size_kb');

        switch ($step) {
            case 'personal':
                return [
                    'full_name' => ['required', 'string', 'max:150'],
                    'father_name' => ['required', 'string', 'max:150'],
                    'mother_name' => ['nullable', 'string', 'max:150'],
                    'date_of_birth' => ['required', 'date', 'before:today', 'after:1950-01-01'],
                    'gender' => ['required', 'in:'.implode(',', $genders)],
                    'marital_status' => ['nullable', 'in:'.implode(',', $marital)],
                    'nationality' => ['required', 'string', 'max:80'],
                    'personal_email' => ['required', 'email:rfc', 'max:190'],
                    'mobile' => ['required', 'regex:/^(\+?91[-\s]?)?[6-9]\d{9}$/'],
                    'alternate_mobile' => ['nullable', 'regex:/^(\+?91[-\s]?)?[0-9]\d{9,14}$/'],
                    'employment_type' => ['required', 'in:'.implode(',', array_keys($employmentTypes))],
                ];

            case 'address':
                $address = [
                    'address_line_1' => ['required', 'string', 'max:180'],
                    'address_line_2' => ['nullable', 'string', 'max:180'],
                    'city' => ['required', 'string', 'max:100'],
                    'state' => ['required', 'string', 'max:100'],
                    'country' => ['required', 'string', 'max:100'],
                    'pin_code' => ['required', 'regex:/^[1-9]\d{5}$/'],
                ];

                $rules = ['same_as_permanent' => ['sometimes', 'boolean']];

                foreach ($address as $field => $fieldRules) {
                    $rules["permanent_address.$field"] = $fieldRules;
                }

                foreach ($address as $field => $fieldRules) {
                    // Ticking "same as permanent" removes the section from the
                    // form, so its fields must not be demanded; unticked, a blank
                    // current address is not an answer.
                    if ($sameAsPermanent) {
                        $fieldRules = array_map(
                            fn (string $rule) => str_starts_with($rule, 'required') ? 'nullable' : $rule,
                            $fieldRules
                        );
                    }

                    $rules["current_address.$field"] = $fieldRules;
                }

                return $rules;

            case 'identity':
                return [
                    'aadhaar_number' => ['required', 'regex:/^[2-9]\d{11}$/'],
                    'pan_number' => ['required', 'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/'],
                ];

            case 'bank':
                return [
                    'account_holder_name' => ['required', 'string', 'max:150'],
                    'bank_name' => ['required', 'string', 'max:150'],
                    'account_number' => ['required', 'regex:/^\d{9,18}$/'],
                    'confirm_account_number' => ['required', 'same:account_number'],
                    'ifsc_code' => ['required', 'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'],
                    'branch_name' => ['required', 'string', 'max:150'],
                ];

            case 'emergency':
                return [
                    'name' => ['required', 'string', 'max:150'],
                    'relationship' => ['required', 'in:'.implode(',', $relations)],
                    'phone' => ['required', 'regex:/^(\+?91[-\s]?)?[6-9]\d{9}$/'],
                    'alternate_phone' => ['nullable', 'regex:/^(\+?91[-\s]?)?[6-9]\d{9}$/'],
                    'address' => ['nullable', 'string', 'max:400'],
                    'guardian_name' => ['nullable', 'string', 'max:150'],
                    'guardian_relationship' => ['nullable', 'in:'.implode(',', $relations)],
                    'guardian_phone' => ['nullable', 'regex:/^(\+?91[-\s]?)?[6-9]\d{9}$/'],
                    'guardian_address' => ['nullable', 'string', 'max:400'],
                ];

            default:
                // Step 6 is uploads, not fields — it has nothing to validate here.
                return [];
        }
    }

    /**
     * Write a validated step into its column(s) and wake the record up.
     *
     * @param  array<string, mixed>  $data  validated, unprocessed
     */
    public function applyStep(EmployeeKyc $kyc, string $step, array $data, User $actor): void
    {
        $previous = $kyc->status;

        if ($step === 'address') {
            $permanent = $this->addressPayload($data['permanent_address'] ?? []);
            $kyc->permanent_address = $permanent;
            $kyc->current_address = ($data['same_as_permanent'] ?? false)
                ? $permanent
                : $this->addressPayload($data['current_address'] ?? []);
        } elseif ($step === 'personal') {
            $kyc->personal_information = $this->personalPayload($data);
        } elseif ($step === 'identity') {
            $kyc->identity_information = $this->identityPayload($data);
        } elseif ($step === 'bank') {
            $kyc->bank_information = $this->bankPayload($data);
        } elseif ($step === 'emergency') {
            $kyc->emergency_contact = $this->emergencyPayload($data);
        } else {
            return;
        }

        if (in_array($kyc->status, ['not_started', 'draft'], true)) {
            $kyc->status = 'in_progress';
        }

        $kyc->save();

        $this->log(
            $kyc,
            $kyc->status === $previous ? 'step_saved' : 'started',
            $previous,
            $kyc->status,
            null,
            $actor,
            $this->stepLabel($step)
        );

        $this->refreshCompletion($kyc);
    }

    /**
     * Steps are keyed in config but the audit trail is read by people.
     */
    private function stepLabel(string $step): string
    {
        $entry = collect(config('employee_kyc.steps', []))->firstWhere('key', $step);

        return $entry['label'] ?? $step;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function personalPayload(array $data): array
    {
        return [
            'full_name' => $this->text($data['full_name'] ?? null),
            'father_name' => $this->text($data['father_name'] ?? null),
            'mother_name' => $this->text($data['mother_name'] ?? null),
            'date_of_birth' => $this->date($data['date_of_birth'] ?? null),
            'gender' => $this->text($data['gender'] ?? null),
            'marital_status' => $this->text($data['marital_status'] ?? null),
            'nationality' => $this->text($data['nationality'] ?? null),
            'personal_email' => strtolower(trim((string) ($data['personal_email'] ?? ''))),
            'mobile' => $this->digits($data['mobile'] ?? null),
            'alternate_mobile' => $this->digits($data['alternate_mobile'] ?? null),
            'employment_type' => strtolower(trim((string) ($data['employment_type'] ?? ''))),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function addressPayload(array $row): array
    {
        return [
            'address_line_1' => $this->text($row['address_line_1'] ?? null),
            'address_line_2' => $this->text($row['address_line_2'] ?? null),
            'city' => $this->text($row['city'] ?? null),
            'state' => $this->text($row['state'] ?? null),
            'country' => $this->text($row['country'] ?? null),
            'pin_code' => $this->digits($row['pin_code'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function identityPayload(array $data): array
    {
        return [
            'aadhaar_number' => $this->digits($data['aadhaar_number'] ?? null),
            'pan_number' => strtoupper($this->text($data['pan_number'] ?? null) ?? ''),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function bankPayload(array $data): array
    {
        return [
            'account_holder_name' => $this->text($data['account_holder_name'] ?? null),
            'bank_name' => $this->text($data['bank_name'] ?? null),
            'account_number' => $this->digits($data['account_number'] ?? null),
            'ifsc_code' => strtoupper($this->text($data['ifsc_code'] ?? null) ?? ''),
            'branch_name' => $this->text($data['branch_name'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function emergencyPayload(array $data): array
    {
        return [
            'name' => $this->text($data['name'] ?? null),
            'relationship' => $this->text($data['relationship'] ?? null),
            'phone' => $this->digits($data['phone'] ?? null),
            'alternate_phone' => $this->digits($data['alternate_phone'] ?? null),
            'address' => $this->text($data['address'] ?? null),
            'guardian_name' => $this->text($data['guardian_name'] ?? null),
            'guardian_relationship' => $this->text($data['guardian_relationship'] ?? null),
            'guardian_phone' => $this->digits($data['guardian_phone'] ?? null),
            'guardian_address' => $this->text($data['guardian_address'] ?? null),
        ];
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function digits(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) ($value ?? ''));

        return $digits === '' ? null : $digits;
    }

    private function date(mixed $value): ?string
    {
        $value = $this->text($value);

        return $value === null ? null : \Illuminate\Support\Carbon::parse($value)->toDateString();
    }

    /**
     * Whether every required value of a step is present.
     */
    public function isStepComplete(EmployeeKyc $kyc, string $step): bool
    {
        if ($step === 'documents') {
            return $this->missingMandatoryDocuments($kyc) === [];
        }

        $required = config("employee_kyc.required_fields.$step", []);

        if ($required === []) {
            return false;
        }

        $source = $this->stepSource($kyc, $step);

        foreach ($required as $path) {
            $value = data_get($source, $path);

            if ($value === null || $value === '' || (is_array($value) && $value === [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The array a step's dotted required-field paths resolve against.
     *
     * @return array<string, mixed>
     */
    private function stepSource(EmployeeKyc $kyc, string $step): array
    {
        if ($step !== 'address') {
            return (array) ($kyc->{self::STEP_COLUMNS[$step][0]} ?? []);
        }

        return [
            'permanent_address' => (array) $kyc->permanent_address,
            'current_address' => (array) $kyc->current_address,
        ];
    }

    /**
     * @return array<string, bool> step key => complete
     */
    public function stepStatuses(EmployeeKyc $kyc): array
    {
        $statuses = [];

        foreach (config('employee_kyc.steps', []) as $step) {
            $statuses[$step['key']] = $this->isStepComplete($kyc, $step['key']);
        }

        return $statuses;
    }

    /**
     * Six equally weighted sections; the documents section scores by how many
     * mandatory uploads are present rather than all-or-nothing.
     */
    public function completionPercentage(EmployeeKyc $kyc): int
    {
        $steps = config('employee_kyc.steps', []);
        $weight = 100 / max(1, count($steps));

        $score = 0.0;

        foreach ($steps as $step) {
            $key = $step['key'];

            if ($key === 'documents') {
                $mandatory = $this->mandatoryDocuments($kyc);
                $outstanding = count($this->missingMandatoryDocuments($kyc));
                $uploaded = $mandatory->count() - $outstanding;
                $score += $mandatory->isEmpty()
                    ? $weight
                    : $weight * ($uploaded / $mandatory->count());

                continue;
            }

            if ($this->isStepComplete($kyc, $key)) {
                $score += $weight;
            }
        }

        return (int) round($score);
    }

    public function refreshCompletion(EmployeeKyc $kyc): void
    {
        $percentage = $this->completionPercentage($kyc);

        if ($kyc->completion_percentage !== $percentage) {
            $kyc->forceFill(['completion_percentage' => $percentage])->save();
        }
    }

    /**
     * The slots that belong on this employee's checklist right now.
     *
     * A document type switched off by HR keeps its rows (and its files) for the
     * audit trail, but it stops counting anywhere a checklist is scored. The same
     * happens to a type that does not apply to the declared employment: an
     * intern's earlier salary slip stays on file, it is just not asked of them.
     *
     * @return \Illuminate\Support\Collection<int, EmployeeKycDocument>
     */
    public function visibleDocuments(EmployeeKyc $kyc)
    {
        $documents = $kyc->relationLoaded('documents') ? $kyc->documents : $kyc->documents()->get();

        $applicable = $this->applicableKeys($kyc);

        return $documents->whereIn('document_key', $applicable)->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, EmployeeKycDocument>
     */
    public function mandatoryDocuments(EmployeeKyc $kyc)
    {
        return $this->visibleDocuments($kyc)->where('is_mandatory', true)->values();
    }

    /**
     * Mandatory slots that still block a submission.
     *
     * A document HR sent back still has a file attached, so "has a file" is not
     * enough — the rejected copy has to be replaced before the employee can
     * submit again, otherwise the correction round achieves nothing.
     *
     * @return list<string> document keys still blocking a submission
     */
    public function missingMandatoryDocuments(EmployeeKyc $kyc): array
    {
        return $this->mandatoryDocuments($kyc)
            ->filter(fn (EmployeeKycDocument $document) => $document->file_path === null
                || in_array($document->status, ['rejected', 'replacement_required'], true))
            ->pluck('document_key')
            ->values()
            ->all();
    }

    /**
     * @return list<string> document keys HR has not signed off yet
     */
    public function unverifiedMandatoryDocuments(EmployeeKyc $kyc): array
    {
        return $this->mandatoryDocuments($kyc)
            ->reject(fn (EmployeeKycDocument $document) => $document->status === 'verified')
            ->pluck('document_key')
            ->values()
            ->all();
    }

    /**
     * HR's final approve button: every step filled and every mandatory document
     * verified is the only way a KYC becomes `verified`.
     */
    public function readyToVerify(EmployeeKyc $kyc): bool
    {
        $complete = array_reduce(
            array_keys($this->stepStatuses($kyc)),
            fn (bool $carry, string $step) => $carry && $this->isStepComplete($kyc, $step),
            true
        );

        return $complete && $this->unverifiedMandatoryDocuments($kyc) === [];
    }

    /**
     * Move a record to a new status and write the audit row in one transaction.
     */
    public function transition(EmployeeKyc $kyc, string $status, string $action, ?User $actor = null, ?string $remarks = null): void
    {
        $previous = $kyc->status;

        DB::transaction(function () use ($kyc, $status, $action, $actor, $remarks, $previous) {
            $now = now();

            $changes = ['status' => $status];

            if ($action === 'submitted' || $action === 'resubmitted') {
                $changes['submitted_at'] = $now;
            }

            if (in_array($action, ['under_review', 'correction_requested', 'verified', 'rejected'], true)) {
                $changes['reviewed_at'] = $now;
                $changes['reviewer_id'] = $actor?->id;
            }

            if ($action === 'verified') {
                $changes['verified_at'] = $now;
            }

            if ($remarks !== null) {
                $changes['hr_remarks'] = $remarks;
            }

            $kyc->forceFill($changes)->save();

            $this->log($kyc, $action, $previous, $status, null, $actor, $remarks);
        });
    }

    /**
     * One audit row for a document transition. The status columns carry the
     * document's own status because `document_id` is set.
     */
    public function logDocument(EmployeeKyc $kyc, EmployeeKycDocument $document, string $action, ?string $previousStatus, ?User $actor, ?string $remarks = null): void
    {
        $this->log($kyc, $action, $previousStatus, $document->status, $document->id, $actor, $remarks);
    }

    /**
     * Append one audit row. Nothing else writes to employee_kyc_logs.
     */
    public function log(
        EmployeeKyc $kyc,
        string $action,
        ?string $previousStatus,
        ?string $newStatus,
        ?int $documentId,
        ?User $actor,
        ?string $remarks = null
    ): void {
        EmployeeKycLog::create([
            'employee_kyc_id' => $kyc->id,
            'employee_kyc_document_id' => $documentId,
            'actor_id' => $actor?->id,
            'action' => $action,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'remarks' => $remarks,
            'created_at' => now(),
        ]);
    }
}
