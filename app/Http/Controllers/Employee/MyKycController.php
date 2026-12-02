<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Concerns\SerializesKyc;
use App\Http\Controllers\Controller;
use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;
use App\Models\User;
use App\Services\KycService;
use App\Services\NotificationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The employee half of KYC: fill it in, upload it, submit it, fix what came back.
 *
 * Admin accounts are sent away rather than shown an empty form — an admin is not
 * an employee in this CRM and has no submission of their own, which is the same
 * rule My Expenses and My Leaves already apply.
 */
class MyKycController extends Controller
{
    use SerializesKyc;

    public function __construct(
        protected KycService $service,
        protected NotificationDispatcher $notifications
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $this->guard('my_kyc.view');

        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => $this->payload($this->service->recordFor($user), $user),
        ]);
    }

    /**
     * The trimmed card the employee dashboard renders.
     */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isAdmin() || ! Gate::allows('my_kyc.view')) {
            return response()->json(['success' => true, 'data' => null]);
        }

        $kyc = $this->service->recordFor($user);
        $stats = $this->kycDocumentStats($kyc, $this->service->visibleDocuments($kyc));

        return response()->json([
            'success' => true,
            'data' => [
                'status' => $kyc->status,
                'status_label' => config("employee_kyc.statuses.$kyc->status.label", $kyc->status),
                'status_tone' => config("employee_kyc.statuses.$kyc->status.tone", 'neutral'),
                'completion_percentage' => $kyc->completion_percentage,
                'documents_verified' => $stats['documents_verified'],
                'documents_required' => $stats['documents_required'],
                'documents_action_required' => $stats['documents_action_required'],
                'submitted_at' => $kyc->submitted_at?->toIso8601String(),
                'updated_at' => $kyc->updated_at?->toIso8601String(),
                'action' => $kyc->isEditable() ? 'Continue KYC' : 'View KYC',
            ],
        ]);
    }

    public function updateStep(Request $request, string $step): JsonResponse
    {
        $this->guard('my_kyc.view');

        abort_unless(array_key_exists($step, $this->stepLabels()), 404);
        abort_if($step === 'documents', 405, 'Documents are uploaded one at a time.');

        $kyc = $this->service->recordFor($request->user());

        $this->assertEditable($kyc);

        $validated = $request->validate($this->service->rules($step, $request->boolean('same_as_permanent')));

        $this->service->applyStep($kyc, $step, $validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => $this->savedMessage($kyc),
            'data' => $this->payload($kyc->fresh(), $request->user()),
        ]);
    }

    /**
     * Upload, or replace, one document slot.
     */
    public function upload(Request $request, EmployeeKycDocument $document): JsonResponse
    {
        $this->guard('my_kyc.view');

        $kyc = $this->owned($request, $document);

        $this->assertEditable($kyc);

        // The card is not on their checklist, so this is only reachable by a
        // hand-made request — but the answer still has to be no.
        if (! $this->service->documentApplies($document->document_key, $kyc)) {
            throw ValidationException::withMessages([
                'document' => 'Your KYC is declared as “'.$kyc->employmentTypeLabel().'”, and '.$document->label.
                    ' is only asked from experienced hires. Update Personal Information if that is wrong.',
            ]);
        }

        $maxKb = (int) config('employee_kyc.max_file_size_kb');
        $extensions = implode(',', config('employee_kyc.allowed_extensions'));

        $validated = $request->validate([
            'file' => ['required', 'file', "mimes:$extensions", "max:$maxKb"],
        ]);

        $file = $validated['file'];

        // mimes already guesses the type, but the whitelist is stated so a renamed
        // executable cannot ride through on a lucky guess.
        if (! in_array((string) $file->getMimeType(), (array) config('employee_kyc.allowed_mimes'), true)) {
            throw ValidationException::withMessages([
                'file' => 'Only PDF, JPG, JPEG and PNG files can be uploaded.',
            ]);
        }

        $previous = $document->status;
        $replaced = $document->file_path !== null;

        // putFile() names the file from a random token and the guessed extension,
        // so the original filename never reaches the filesystem.
        $path = Storage::disk('local')->putFile($this->storageFolder($document), $file, 'private');

        if ($path === false) {
            throw ValidationException::withMessages([
                'file' => 'The file could not be stored. Please try again.',
            ]);
        }

        if ($replaced) {
            Storage::disk('local')->delete($document->file_path);
        }

        $document->forceFill([
            'file_path' => $path,
            'original_filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
            'status' => 'uploaded',
            'uploaded_at' => now(),
            'reviewed_at' => null,
            'reviewer_id' => null,
            'hr_remarks' => null,
        ])->save();

        $this->service->logDocument($kyc, $document, $replaced ? 'document_replaced' : 'document_uploaded', $previous, $request->user());

        $this->service->refreshCompletion($kyc);

        return response()->json([
            'success' => true,
            'message' => $document->label.' uploaded.',
            'data' => $this->payload($this->service->recordFor($request->user()), $request->user()),
        ]);
    }

    /**
     * Take an upload back off the record before it is submitted.
     */
    public function destroyDocument(Request $request, EmployeeKycDocument $document): JsonResponse
    {
        $this->guard('my_kyc.view');

        $kyc = $this->owned($request, $document);

        $this->assertEditable($kyc);

        if ($document->status === 'verified') {
            throw ValidationException::withMessages([
                'document' => 'A verified document cannot be removed. Ask HR to reopen it.',
            ]);
        }

        $previous = $document->status;

        $document->deleteFile();

        $document->forceFill([
            'file_path' => null,
            'original_filename' => null,
            'mime_type' => null,
            'file_size' => null,
            'status' => 'not_uploaded',
            'uploaded_at' => null,
            'reviewed_at' => null,
            'reviewer_id' => null,
            'hr_remarks' => null,
        ])->save();

        $this->service->logDocument($kyc, $document, 'document_removed', $previous, $request->user());

        $this->service->refreshCompletion($kyc);

        return response()->json([
            'success' => true,
            'message' => $document->label.' removed.',
            'data' => $this->payload($this->service->recordFor($request->user()), $request->user()),
        ]);
    }

    /**
     * Put the submission in front of HR.
     */
    public function submit(Request $request): JsonResponse
    {
        $this->guard('my_kyc.submit');

        $user = $request->user();
        $kyc = $this->service->recordFor($user);

        $this->assertEditable($kyc);

        $labels = $this->stepLabels();
        $incomplete = [];

        foreach ($this->service->stepStatuses($kyc) as $step => $complete) {
            // Step 6 is uploads, and it gets its own error key below so the
            // employee sees which documents are short rather than a section name.
            if (! $complete && $step !== 'documents') {
                $incomplete[] = $labels[$step] ?? $step;
            }
        }

        if ($incomplete !== []) {
            throw ValidationException::withMessages([
                'steps' => 'Complete these sections before submitting: '.implode(', ', $incomplete).'.',
            ]);
        }

        $missing = $this->service->missingMandatoryDocuments($kyc);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'documents' => 'These mandatory documents are still missing: '
                    .implode(', ', array_map(fn (string $key) => config("employee_kyc.documents.$key.label", $key), $missing))
                    .'.',
            ]);
        }

        // Anything already sent back once is a correction round, not a new case.
        $resubmitted = $kyc->status === 'action_required' || $kyc->reviewed_at !== null;

        $this->service->transition(
            $kyc,
            $resubmitted ? 'resubmitted' : 'submitted',
            $resubmitted ? 'resubmitted' : 'submitted',
            $user,
            $request->string('note')->trim()->value() ?: null
        );

        // The slots stop being the employee's and become HR's queue.
        foreach ($kyc->documents()->where('status', 'uploaded')->get() as $document) {
            $document->forceFill(['status' => 'under_review'])->save();
            $this->service->logDocument($kyc, $document, 'document_submitted', 'uploaded', $user);
        }

        $this->notifications->kycSubmitted($kyc, $resubmitted);

        return response()->json([
            'success' => true,
            'message' => $resubmitted
                ? 'KYC resubmitted. HR has been asked to review it again.'
                : 'KYC submitted. HR has been notified.',
            'data' => $this->payload($this->service->recordFor($user), $user),
        ]);
    }

    /**
     * Private bytes, so the file is streamed through here and never linked.
     */
    public function download(Request $request, EmployeeKycDocument $document): StreamedResponse
    {
        $this->guard('my_kyc.view');

        $this->owned($request, $document);

        abort_unless($document->existsOnDisk(), 404, 'This document is no longer stored.');

        return Storage::disk('local')->download($document->file_path, (string) $document->original_filename);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(EmployeeKyc $kyc, User $user): array
    {
        $kyc->loadMissing(['documents.reviewer', 'user']);

        $statuses = $this->service->stepStatuses($kyc);
        $documents = $this->service->visibleDocuments($kyc);

        $steps = [];

        foreach (config('employee_kyc.steps', []) as $step) {
            $steps[] = [
                'key' => $step['key'],
                'label' => $step['label'],
                'caption' => $step['caption'],
                'complete' => $statuses[$step['key']] ?? false,
            ];
        }

        return [
            'record' => $this->kycRecordPayload($kyc, $kyc->isEditable()),
            'documents' => $documents->map(fn (EmployeeKycDocument $document) => $this->kycDocumentPayload(
                $document,
                'my-kyc/documents/'.$document->id.'/download'
            ))->values(),
            'stats' => $this->kycDocumentStats($kyc, $documents),
            'skipped_documents' => $this->service->skippedDocumentLabels($kyc),
            'steps' => $steps,
            'history' => $this->kycHistoryPayload($kyc),
            'options' => [
                'genders' => config('employee_kyc.genders'),
                'marital_statuses' => config('employee_kyc.marital_statuses'),
                'relationships' => config('employee_kyc.relationships'),
                'employment_types' => $this->kycEmploymentTypeOptions(),
            ],
            'prefill' => [
                'full_name' => $user->name,
                'personal_email' => $user->email,
                'nationality' => 'Indian',
                'employment_type' => $this->declaredTypeFromDesignation($user),
            ],
            'limits' => [
                'max_file_size_kb' => (int) config('employee_kyc.max_file_size_kb'),
                'allowed_extensions' => config('employee_kyc.allowed_extensions'),
            ],
            'abilities' => [
                'submit' => Gate::allows('my_kyc.submit') && $kyc->isEditable(),
                'upload' => $kyc->isEditable(),
                'review' => Gate::allows('kyc.verify'),
            ],
        ];
    }

    /**
     * @return array<string, string> step key => label
     */
    protected function stepLabels(): array
    {
        return array_column(config('employee_kyc.steps', []), 'label', 'key');
    }

    /**
     * "Intern" is both a designation and an employment type, so whoever created
     * the account has already answered the question — the employee should not
     * have to say it twice. Anything else is left blank and asked for.
     */
    protected function declaredTypeFromDesignation(User $user): string
    {
        $designation = strtolower(trim((string) $user->designation));

        return array_key_exists($designation, (array) config('employee_kyc.employment_types', []))
            ? $designation
            : '';
    }

    protected function guard(string $permission): void
    {
        abort_if(auth()->user()?->isAdmin(), 403, 'Admin accounts do not have a personal KYC record. Use the Employee KYC console.');

        abort_unless(Gate::allows($permission), 403);
    }

    protected function owned(Request $request, EmployeeKycDocument $document): EmployeeKyc
    {
        abort_unless($document->user_id === $request->user()?->id, 403);

        $kyc = $document->kyc()->sole();

        abort_unless($kyc->user_id === $request->user()?->id, 403);

        return $kyc;
    }

    protected function assertEditable(EmployeeKyc $kyc): void
    {
        if ($kyc->isEditable()) {
            return;
        }

        $label = config("employee_kyc.statuses.$kyc->status.label", $kyc->status);

        throw ValidationException::withMessages([
            'status' => "This KYC is {$label} and can no longer be edited. HR can send it back for corrections.",
        ]);
    }

    protected function savedMessage(EmployeeKyc $kyc): string
    {
        $percentage = $kyc->completion_percentage;

        return $percentage >= 100
            ? 'Saved. Everything is in place — you can submit your KYC.'
            : "Saved. KYC is {$percentage}% complete.";
    }

    protected function storageFolder(EmployeeKycDocument $document): string
    {
        return 'kyc/'.$document->user_id.'/'.$document->document_key;
    }
}
