<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Concerns\SerializesKyc;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;
use App\Models\KycDocumentConfig;
use App\Models\User;
use App\Rbac\Rbac;
use App\Services\KycService;
use App\Services\NotificationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The HR side of KYC: work the queue, sign documents off, decide the checklist.
 *
 * Three permissions, three depths. `kyc.view` reads the queue with every
 * sensitive number masked; `kyc.verify` reveals them against the uploaded proof
 * and allows sign-off; `kyc.manage` changes which document types exist and which
 * ones are mandatory. Nobody is granted `kyc.view` alone, so a reader who has to
 * open a document also holds the permission that reveals its numbers.
 */
class KycController extends Controller
{
    use AuthorizesByPermission;
    use SerializesKyc;

    /**
     * A document decision, the slot status it produces and its audit action.
     */
    private const DOCUMENT_DECISIONS = [
        'verify' => ['status' => 'verified', 'action' => 'document_verified'],
        'reject' => ['status' => 'rejected', 'action' => 'document_rejected'],
        'request_replacement' => ['status' => 'replacement_required', 'action' => 'document_replacement_requested'],
    ];

    public function __construct(
        protected KycService $service,
        protected NotificationDispatcher $notifications
    ) {
    }

    /**
     * The queue: one row per submission, filtered and paginated server-side.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission('kyc.view');

        $status = $request->string('status')->trim()->value();
        $department = $request->string('department')->trim()->value();
        $search = $request->string('search')->trim()->value();

        $query = EmployeeKyc::with(['user', 'documents', 'reviewer'])
            ->latest('submitted_at')
            ->latest('updated_at');

        if ($status !== '' && array_key_exists($status, (array) config('employee_kyc.statuses', []))) {
            $query->where('status', $status);
        }

        if ($department !== '') {
            $query->whereHas('user', fn ($q) => $q->where('department', $department));
        }

        if ($search !== '') {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('emp_id', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $records = $query->paginate(20)->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'records' => $records->through(fn (EmployeeKyc $kyc) => $this->listRow($kyc)),
                'summary' => $this->queueSummary(),
                'statuses' => $this->statusOptions(),
                'departments' => Department::names(activeOnly: false),
                'filters' => [
                    'status' => $status,
                    'department' => $department,
                    'search' => $search,
                ],
                'abilities' => [
                    'verify' => Gate::allows('kyc.verify'),
                    'manage' => Gate::allows('kyc.manage'),
                ],
            ],
        ]);
    }

    /**
     * One submission, opened for review.
     */
    public function show(Request $request, EmployeeKyc $kyc): JsonResponse
    {
        $this->authorizePermission('kyc.view');

        return response()->json([
            'success' => true,
            'data' => $this->reviewPayload($kyc),
        ]);
    }

    /**
     * Sign one document off, send it back, or ask for a different copy.
     *
     * Per-document decisions are what keep a correction cheap: the other five
     * uploads stay verified and the employee only replaces the one that failed.
     */
    public function reviewDocument(Request $request, EmployeeKycDocument $document): JsonResponse
    {
        $this->authorizePermission('kyc.verify');

        $kyc = $document->kyc()->sole();

        $validated = $request->validate([
            'decision' => ['required', Rule::in(array_keys(self::DOCUMENT_DECISIONS))],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $decision = $validated['decision'];
        $remarks = $this->nullableText($validated['remarks'] ?? null);

        if ($decision !== 'verify' && $remarks === null) {
            throw ValidationException::withMessages([
                'remarks' => 'Tell the employee what is wrong with this document so they know what to upload.',
            ]);
        }

        // A submission HR has started acting on is under review, whoever clicked first.
        $this->beginReview($kyc, $request->user());

        $previous = $document->status;
        $status = self::DOCUMENT_DECISIONS[$decision]['status'];

        $document->forceFill([
            'status' => $status,
            'reviewed_at' => now(),
            'reviewer_id' => $request->user()?->id,
            'hr_remarks' => $remarks,
        ])->save();

        $this->service->logDocument(
            $kyc,
            $document,
            self::DOCUMENT_DECISIONS[$decision]['action'],
            $previous,
            $request->user(),
            $remarks
        );

        if ($decision !== 'verify') {
            $this->notifications->kycDocumentReturned($kyc, $document, (string) $remarks);
        }

        $this->service->refreshCompletion($kyc);

        return response()->json([
            'success' => true,
            'message' => $document->label.' marked '.$status.'.',
            'data' => $this->reviewPayload($kyc->fresh()),
        ]);
    }

    /**
     * The record-level decision: start, approve, reject, or send back for changes.
     */
    public function decision(Request $request, EmployeeKyc $kyc): JsonResponse
    {
        $this->authorizePermission('kyc.verify');

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['start_review', 'approve', 'reject', 'request_correction'])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'document_ids' => ['nullable', 'array'],
            'document_ids.*' => ['integer', 'exists:employee_kyc_documents,id'],
        ]);

        $decision = $validated['decision'];
        $remarks = $this->nullableText($validated['remarks'] ?? null);
        $user = $request->user();

        if (in_array($decision, ['reject', 'request_correction'], true) && $remarks === null) {
            throw ValidationException::withMessages([
                'remarks' => 'A reason is required so the employee knows what to fix.',
            ]);
        }

        match ($decision) {
            'start_review' => $this->startReview($kyc, $user, $remarks),
            'approve' => $this->approve($kyc, $user, $remarks),
            'reject' => $this->reject($kyc, $user, $remarks),
            'request_correction' => $this->requestCorrection($kyc, $user, $remarks, (array) ($validated['document_ids'] ?? [])),
        };

        return response()->json([
            'success' => true,
            'message' => $this->decisionMessage($decision, $kyc->fresh()),
            'data' => $this->reviewPayload($kyc->fresh()),
        ]);
    }

    /**
     * Private bytes again: HR sees the file through this route, never a link.
     */
    public function download(Request $request, EmployeeKycDocument $document): StreamedResponse
    {
        $this->authorizePermission('kyc.verify');

        abort_unless($document->existsOnDisk(), 404, 'This document is no longer stored.');

        return Storage::disk('local')->download($document->file_path, (string) $document->original_filename);
    }

    /**
     * The checklist as HR can edit it: config defaults plus stored overrides.
     */
    public function documentConfig(Request $request): JsonResponse
    {
        $this->authorizePermission('kyc.manage');

        return response()->json([
            'success' => true,
            'data' => [
                'documents' => $this->documentConfigRows(),
                'employment_types' => $this->kycEmploymentTypeOptions(),
                'limits' => [
                    'max_file_size_kb' => (int) config('employee_kyc.max_file_size_kb'),
                    'allowed_extensions' => config('employee_kyc.allowed_extensions'),
                ],
            ],
        ]);
    }

    /**
     * Switch a document type mandatory/optional, or off altogether.
     *
     * Turning a type off hides the slot but keeps its rows and files: the audit
     * trail of what an employee once uploaded is worth more than the tidiness.
     */
    public function updateDocumentConfig(Request $request, string $documentKey): JsonResponse
    {
        $this->authorizePermission('kyc.manage');

        $definitions = (array) config('employee_kyc.documents', []);

        abort_unless(array_key_exists($documentKey, $definitions), 404);

        $validated = $request->validate([
            'is_mandatory' => ['nullable', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $config = KycDocumentConfig::firstOrNew(['document_key' => $documentKey]);

        $config->is_mandatory = array_key_exists('is_mandatory', $validated)
            ? ($validated['is_mandatory'] === null ? null : (bool) $validated['is_mandatory'])
            : $config->is_mandatory;

        $config->is_active = (bool) ($validated['is_active'] ?? $config->is_active ?? true);

        $config->save();

        $this->service->forgetCatalogue();

        $affected = $this->applyConfigToRecords();

        return response()->json([
            'success' => true,
            'message' => $definitions[$documentKey]['label'].' updated across '.$affected.' submission'.($affected === 1 ? '' : 's').'.',
            'data' => [
                'documents' => $this->documentConfigRows(),
                'employment_types' => $this->kycEmploymentTypeOptions(),
                'limits' => [
                    'max_file_size_kb' => (int) config('employee_kyc.max_file_size_kb'),
                    'allowed_extensions' => config('employee_kyc.allowed_extensions'),
                ],
            ],
        ]);
    }

    /* ------------------------------------------------------------------------
     | Decisions
     |------------------------------------------------------------------------
     */

    protected function startReview(EmployeeKyc $kyc, ?User $actor, ?string $remarks): void
    {
        if (! in_array($kyc->status, ['submitted', 'resubmitted'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only a submitted KYC can be moved into review.',
            ]);
        }

        $this->service->transition($kyc, 'under_review', 'under_review', $actor, $remarks);

        $this->notifications->kycStatusChanged(
            $kyc,
            'kyc_under_review',
            'HR has started reviewing your KYC submission.'
        );
    }

    protected function approve(EmployeeKyc $kyc, ?User $actor, ?string $remarks): void
    {
        $blocking = $this->blockingForApproval($kyc);

        if ($blocking !== []) {
            throw ValidationException::withMessages(['documents' => implode(' ', $blocking)]);
        }

        $this->service->transition($kyc, 'verified', 'verified', $actor, $remarks);

        $this->notifications->kycStatusChanged(
            $kyc,
            'kyc_verified',
            'Your KYC has been verified. Nothing further is required.'
        );
    }

    protected function reject(EmployeeKyc $kyc, ?User $actor, ?string $remarks): void
    {
        $this->service->transition($kyc, 'rejected', 'rejected', $actor, $remarks);

        $this->notifications->kycStatusChanged($kyc, 'kyc_rejected', 'Your KYC was rejected: '.$remarks);
    }

    /**
     * Send the submission back without throwing the whole file away.
     *
     * Slots HR named — or, if none were named, every mandatory slot that is not
     * verified — become `replacement_required`. Verified documents stay verified,
     * so the employee replaces one upload rather than re-doing six steps.
     */
    protected function requestCorrection(EmployeeKyc $kyc, ?User $actor, string $remarks, array $documentIds): void
    {
        $this->service->transition($kyc, 'action_required', 'correction_requested', $actor, $remarks);

        // Anything HR names, or — when nothing was named — every mandatory slot
        // that is not already verified. Verified documents are never re-asked
        // for, which is what keeps a correction round to one upload.
        $targets = $documentIds !== []
            ? $kyc->documents()->whereIn('id', $documentIds)->get()
            : $this->service->mandatoryDocuments($kyc)
                ->reject(fn (EmployeeKycDocument $document) => $document->status === 'verified')
                ->values();

        foreach ($targets as $document) {
            $previous = $document->status;

            $document->forceFill([
                'status' => 'replacement_required',
                'reviewed_at' => now(),
                'reviewer_id' => $actor?->id,
                'hr_remarks' => $remarks,
            ])->save();

            $this->service->logDocument($kyc, $document, 'document_correction_requested', $previous, $actor, $remarks);
        }

        $this->notifications->kycStatusChanged(
            $kyc,
            'kyc_correction_requested',
            'HR needs a change on your KYC: '.$remarks
        );
    }

    /**
     * Flip the record to `under_review` the moment HR acts on one of its documents.
     */
    protected function beginReview(EmployeeKyc $kyc, ?User $actor): void
    {
        if (! in_array($kyc->status, ['submitted', 'resubmitted'], true)) {
            return;
        }

        $this->service->transition($kyc, 'under_review', 'under_review', $actor);
    }

    /**
     * Why the approve button cannot be pressed yet, phrased for HR.
     *
     * @return list<string>
     */
    protected function blockingForApproval(EmployeeKyc $kyc): array
    {
        if ($this->service->readyToVerify($kyc)) {
            return [];
        }

        $stepLabels = array_column(config('employee_kyc.steps', []), 'label', 'key');
        $statuses = $this->service->stepStatuses($kyc);
        $messages = [];

        $incomplete = [];

        foreach ($statuses as $step => $complete) {
            if (! $complete) {
                $incomplete[] = $stepLabels[$step] ?? $step;
            }
        }

        if ($incomplete !== []) {
            $messages[] = 'These sections are still incomplete: '.implode(', ', $incomplete).'.';
        }

        $unverified = $this->service->unverifiedMandatoryDocuments($kyc);

        if ($unverified !== []) {
            $messages[] = 'Verify every mandatory document first. Still outstanding: '
                .implode(', ', array_map(fn (string $key) => config("employee_kyc.documents.$key.label", $key), $unverified))
                .'.';
        }

        return $messages;
    }

    protected function decisionMessage(string $decision, EmployeeKyc $kyc): string
    {
        return match ($decision) {
            'start_review' => 'Review started. The employee has been told.',
            'approve' => 'KYC verified for '.$kyc->user?->name.'.',
            'reject' => 'KYC rejected. The employee can see the reason.',
            default => 'Corrections requested. The employee only needs to fix what was sent back.',
        };
    }

    /* ------------------------------------------------------------------------
     | Payloads
     |------------------------------------------------------------------------
     */

    /**
     * @return array<string, mixed>
     */
    protected function listRow(EmployeeKyc $kyc): array
    {
        $documents = $this->service->visibleDocuments($kyc);
        $stats = $this->kycDocumentStats($kyc, $documents);

        $pending = $documents
            ->where('is_mandatory', true)
            ->reject(fn (EmployeeKycDocument $document) => $document->status === 'verified')
            ->pluck('label')
            ->take(3)
            ->values();

        return array_merge($this->kycRecordPayload($kyc, false), [
            'employee' => $this->employeeSummary($kyc),
            'documents_pending_labels' => $pending,
            'more_pending' => max(0, $stats['documents_pending'] - $pending->count()),
            'stats' => $stats,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function employeeSummary(EmployeeKyc $kyc): array
    {
        $user = $kyc->user;

        return [
            'id' => $user?->id,
            'name' => $user?->name,
            'emp_id' => $user?->emp_id,
            'email' => $user?->email,
            'department' => $user?->department ? ucfirst($user->department) : null,
            'designation' => $user?->designation ? ucwords($user->designation) : null,
            'avatar_url' => $user?->avatar_url,
            'joined_at' => $user?->created_at?->toDateString(),
            'is_active' => (bool) ($user?->is_active ?? false),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function documentConfigRows(): array
    {
        $overrides = KycDocumentConfig::query()->get()->keyBy('document_key');
        $uploads = EmployeeKycDocument::query()
            ->selectRaw('document_key, count(*) as aggregate')
            ->whereNotNull('file_path')
            ->groupBy('document_key')
            ->pluck('aggregate', 'document_key');

        $rows = [];

        foreach ((array) config('employee_kyc.documents', []) as $key => $definition) {
            $override = $overrides->get($key);

            $rows[] = [
                'document_key' => $key,
                'label' => $definition['label'],
                'group' => $definition['group'],
                'applies_to' => $definition['applies_to'] ?? null,
                'default_mandatory' => (bool) $definition['mandatory'],
                'is_mandatory' => $override && $override->is_mandatory !== null
                    ? $override->is_mandatory
                    : (bool) $definition['mandatory'],
                'is_active' => $override ? $override->is_active : true,
                'uploaded_count' => (int) ($uploads[$key] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    protected function reviewPayload(EmployeeKyc $kyc): array
    {
        $kyc->loadMissing(['user', 'documents.reviewer', 'reviewer']);

        $canVerify = Gate::allows('kyc.verify');
        $documents = $this->service->visibleDocuments($kyc);
        $statuses = $this->service->stepStatuses($kyc);

        $steps = [];

        foreach ((array) config('employee_kyc.steps', []) as $step) {
            $steps[] = [
                'key' => $step['key'],
                'label' => $step['label'],
                'caption' => $step['caption'],
                'complete' => $statuses[$step['key']] ?? false,
            ];
        }

        return [
            // The numbers are only useful to whoever has to compare them with the
            // uploaded proof, so a plain reader keeps getting the masked form.
            'record' => $this->kycRecordPayload($kyc, $canVerify),
            'employee' => $this->employeeSummary($kyc),
            'documents' => $documents->map(fn (EmployeeKycDocument $document) => $this->kycDocumentPayload(
                $document,
                'admin/kyc/documents/'.$document->id.'/download'
            ))->values(),
            'stats' => $this->kycDocumentStats($kyc, $documents),
            'skipped_documents' => $this->service->skippedDocumentLabels($kyc),
            'steps' => $steps,
            'history' => $this->kycHistoryPayload($kyc),
            'reviewer' => $kyc->reviewer?->name,
            'ready_to_verify' => $this->service->readyToVerify($kyc),
            'blocking_reasons' => $this->blockingForApproval($kyc),
            'abilities' => [
                'verify' => $canVerify,
                'download' => $canVerify,
                'manage' => Gate::allows('kyc.manage'),
            ],
        ];
    }

    /**
     * How far through the queue we are, counted over every record.
     *
     * @return array<string, int>
     */
    protected function queueSummary(): array
    {
        $counts = EmployeeKyc::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $summary = [];

        foreach (array_keys((array) config('employee_kyc.statuses', [])) as $status) {
            $summary[$status] = (int) ($counts[$status] ?? 0);
        }

        $summary['awaiting_review'] = (int) $counts->only(['submitted', 'resubmitted'])->sum();
        $summary['needs_employee'] = (int) $counts->only(['not_started', 'draft', 'in_progress', 'action_required'])->sum();
        $summary['not_on_file'] = $this->employeesWithoutRecord();

        return $summary;
    }

    /**
     * Active staff who have never opened KYC — onboarding that has not begun.
     */
    protected function employeesWithoutRecord(): int
    {
        return User::query()
            ->active()
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))
            ->whereDoesntHave('kyc')
            ->count();
    }

    /**
     * @return list<array<string, string>>
     */
    protected function statusOptions(): array
    {
        $options = [];

        foreach ((array) config('employee_kyc.statuses', []) as $status => $definition) {
            $options[] = ['value' => $status, 'label' => $definition['label']];
        }

        return $options;
    }

    /**
     * Push a stored override into every record: labels, mandatory flags, and the
     * slot itself when HR switched a document type back on.
     */
    protected function applyConfigToRecords(): int
    {
        $records = EmployeeKyc::query()->with('documents')->get();

        foreach ($records as $kyc) {
            $this->service->syncDocuments($kyc);
            $this->service->refreshCompletion($kyc);
        }

        return $records->count();
    }

    protected function nullableText(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
