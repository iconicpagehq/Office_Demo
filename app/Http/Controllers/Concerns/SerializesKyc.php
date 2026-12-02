<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;

/**
 * Shapes KYC records and documents for a JSON response.
 *
 * Both sides of the module need the same payload with one difference: Aadhaar,
 * PAN and the account number are only ever revealed to somebody who is allowed
 * to check them against the uploaded document. Everything else gets the masked
 * form, so a forgotten `reveal` flag hides data rather than leaking it.
 */
trait SerializesKyc
{
    /**
     * @return array<string, mixed>
     */
    protected function kycRecordPayload(EmployeeKyc $kyc, bool $reveal = false): array
    {
        $kyc->loadMissing(['user', 'documents']);

        $identity = (array) $kyc->identity_information;
        $bank = (array) $kyc->bank_information;
        $declared = (string) ($kyc->personal_information['employment_type'] ?? '');

        return [
            'id' => $kyc->id,
            'employee_id' => $kyc->user?->emp_id,
            'status' => $kyc->status,
            'status_label' => config("employee_kyc.statuses.$kyc->status.label", $kyc->status),
            'status_tone' => config("employee_kyc.statuses.$kyc->status.tone", 'neutral'),
            'completion_percentage' => $kyc->completion_percentage,
            'editable' => $kyc->isEditable(),
            // Null means the employee has not declared one yet, which is different
            // from the experienced checklist an undeclared record is measured on.
            'employment_type' => $declared === '' ? null : $declared,
            'employment_type_label' => $declared === '' ? null : config("employee_kyc.employment_types.$declared", $declared),
            'submitted_at' => $kyc->submitted_at?->toIso8601String(),
            'reviewed_at' => $kyc->reviewed_at?->toIso8601String(),
            'verified_at' => $kyc->verified_at?->toIso8601String(),
            'updated_at' => $kyc->updated_at?->toIso8601String(),
            'hr_remarks' => $kyc->hr_remarks,
            'personal' => (array) $kyc->personal_information,
            'permanent_address' => (array) $kyc->permanent_address,
            'current_address' => (array) $kyc->current_address,
            'identity' => $this->kycIdentityPayload($identity, $kyc, $reveal),
            'bank' => $this->kycBankPayload($bank, $kyc, $reveal),
            'emergency' => (array) $kyc->emergency_contact,
        ];
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array<string, mixed>
     */
    private function kycIdentityPayload(array $identity, EmployeeKyc $kyc, bool $reveal): array
    {
        return [
            'aadhaar_number' => $reveal ? ($identity['aadhaar_number'] ?? null) : null,
            'aadhaar_masked' => $kyc->maskedAadhaar(),
            'pan_number' => $reveal ? ($identity['pan_number'] ?? null) : null,
            'pan_masked' => $kyc->maskedPan(),
        ];
    }

    /**
     * @param  array<string, mixed>  $bank
     * @return array<string, mixed>
     */
    private function kycBankPayload(array $bank, EmployeeKyc $kyc, bool $reveal): array
    {
        return [
            'account_holder_name' => $bank['account_holder_name'] ?? null,
            'bank_name' => $bank['bank_name'] ?? null,
            'account_number' => $reveal ? ($bank['account_number'] ?? null) : null,
            'account_number_masked' => $kyc->maskedAccount(),
            'ifsc_code' => $bank['ifsc_code'] ?? null,
            'branch_name' => $bank['branch_name'] ?? null,
        ];
    }

    /**
     * The employment types a record can be declared as, as select options.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function kycEmploymentTypeOptions(): array
    {
        $options = [];

        foreach ((array) config('employee_kyc.employment_types', []) as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * A document as the SPA needs it.
     *
     * `$downloadPath` is relative to the API root rather than a full URL: the
     * browser-side axios instance already carries the /api prefix, the token and
     * the right origin, so an absolute backend URL would only invite a CORS
     * handshake on a machine that is already authenticated.
     *
     * @return array<string, mixed>
     */
    protected function kycDocumentPayload(EmployeeKycDocument $document, string $downloadPath): array
    {
        return [
            'id' => $document->id,
            'key' => $document->document_key,
            'label' => $document->label,
            'group' => config("employee_kyc.documents.$document->document_key.group", 'employment'),
            'mandatory' => $document->is_mandatory,
            'status' => $document->status,
            'status_label' => config("employee_kyc.document_statuses.$document->status.label", $document->status),
            'status_tone' => config("employee_kyc.document_statuses.$document->status.tone", 'neutral'),
            'needs_attention' => $document->needsAttention(),
            'filename' => $document->file_path ? $document->original_filename : null,
            'mime_type' => $document->mime_type,
            'file_size' => $document->file_size,
            'uploaded_at' => $document->uploaded_at?->toIso8601String(),
            'reviewed_at' => $document->reviewed_at?->toIso8601String(),
            'reviewer' => $document->reviewer_id ? $document->reviewer?->name : null,
            'hr_remarks' => $document->hr_remarks,
            'download_path' => $document->file_path ? $downloadPath : null,
        ];
    }

    /**
     * The counters the employee card and the HR listing both report.
     *
     * `$visible` is the checklist as it stands today: `KycService::visibleDocuments()`
     * so a document type HR switched off does not still show up as outstanding.
     *
     * @param  \Illuminate\Support\Collection<int, EmployeeKycDocument>  $visible
     * @return array<string, int>
     */
    protected function kycDocumentStats(EmployeeKyc $kyc, \Illuminate\Support\Collection $visible): array
    {
        $mandatory = $visible->where('is_mandatory', true);

        return [
            'documents_required' => $mandatory->count(),
            'documents_uploaded' => $visible->filter(fn (EmployeeKycDocument $d) => $d->file_path !== null)->count(),
            'documents_verified' => $mandatory->where('status', 'verified')->count(),
            'documents_pending' => $mandatory->reject(fn (EmployeeKycDocument $d) => $d->status === 'verified')->count(),
            'documents_action_required' => $visible
                ->whereIn('status', ['rejected', 'replacement_required'])
                ->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function kycHistoryPayload(EmployeeKyc $kyc): array
    {
        return $kyc->logs()->with('actor')->latest('id')->limit(50)->get()
            ->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'previous_status' => $log->previous_status,
                'new_status' => $log->new_status,
                'remarks' => $log->remarks,
                'document_id' => $log->employee_kyc_document_id,
                'actor' => $log->actor?->name ?? 'System',
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }
}
