<?php

/*
|--------------------------------------------------------------------------
| Employee KYC (onboarding) catalogue
|--------------------------------------------------------------------------
|
| Same shape as config/client_onboarding.php: the vocabulary of statuses, the
| document checklist and the per-step required fields all live here so the
| server validation, the completion score and the React stepper read one list.
|
| HR/Admin can flip a document's mandatory/active flags at runtime; those
| overrides are stored in kyc_document_configs and merged over `documents`.
|
*/

return [

    // Hard cap on a single uploaded document, in kilobytes.
    'max_file_size_kb' => 5120,

    // Validated as both an extension and a guessed-MIME whitelist.
    'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png'],

    'allowed_mimes' => ['application/pdf', 'image/jpeg', 'image/png'],

    'statuses' => [
        'not_started'     => ['label' => 'Not Started', 'tone' => 'neutral'],
        'draft'           => ['label' => 'Draft', 'tone' => 'neutral'],
        'in_progress'     => ['label' => 'In Progress', 'tone' => 'blue'],
        'submitted'       => ['label' => 'Submitted', 'tone' => 'purple'],
        'under_review'    => ['label' => 'Under Review', 'tone' => 'amber'],
        'action_required' => ['label' => 'Action Required', 'tone' => 'orange'],
        'resubmitted'     => ['label' => 'Resubmitted', 'tone' => 'blue'],
        'verified'        => ['label' => 'Verified', 'tone' => 'green'],
        'rejected'        => ['label' => 'Rejected', 'tone' => 'red'],
    ],

    'document_statuses' => [
        'not_uploaded'          => ['label' => 'Not Uploaded', 'tone' => 'neutral'],
        'uploaded'              => ['label' => 'Uploaded', 'tone' => 'blue'],
        'under_review'          => ['label' => 'Under Review', 'tone' => 'amber'],
        'verified'              => ['label' => 'Verified', 'tone' => 'green'],
        'rejected'              => ['label' => 'Rejected', 'tone' => 'red'],
        'replacement_required'  => ['label' => 'Replacement Required', 'tone' => 'orange'],
    ],

    /*
     | A record is locked once it is with HR: the employee may only edit while it
     | is still theirs. `rejected` is terminal and needs an HR reopen, so it is
     | deliberately absent.
     */
    'editable_statuses' => ['not_started', 'draft', 'in_progress', 'action_required'],

    'steps' => [
        ['key' => 'personal', 'label' => 'Personal Information', 'caption' => 'Who you are'],
        ['key' => 'address', 'label' => 'Address', 'caption' => 'Where you live'],
        ['key' => 'identity', 'label' => 'Identity', 'caption' => 'Aadhaar and PAN'],
        ['key' => 'bank', 'label' => 'Bank Details', 'caption' => 'For payroll'],
        ['key' => 'emergency', 'label' => 'Emergency Contact', 'caption' => 'Who we call'],
        ['key' => 'documents', 'label' => 'Documents', 'caption' => 'Uploads'],
    ],

    /*
     | Dotted paths, because a step writes into one JSON column. Checked by
     | KycService::isStepComplete() and the submit-time validation.
     */
    'required_fields' => [
        'personal' => [
            'full_name', 'father_name', 'date_of_birth', 'gender',
            'nationality', 'personal_email', 'mobile', 'employment_type',
        ],
        'address' => [
            'permanent_address.address_line_1', 'permanent_address.city',
            'permanent_address.state', 'permanent_address.country',
            'permanent_address.pin_code',
        ],
        'identity' => ['aadhaar_number', 'pan_number'],
        'bank' => [
            'account_holder_name', 'bank_name', 'account_number',
            'ifsc_code', 'branch_name',
        ],
        'emergency' => ['name', 'relationship', 'phone'],
    ],

    'genders' => ['Male', 'Female', 'Other'],

    'marital_statuses' => ['Single', 'Married', 'Divorced', 'Widowed'],

    /*
     | Declared in step 1 and prefilled from the user's designation. It decides
     | which document slots exist: see `applies_to` on the checklist below.
     | `experienced` is the fallback for a record that has not declared one yet,
     | so an unfinished step 1 hides nothing.
     */
    'employment_types' => [
        'intern' => 'Intern',
        'fresher' => 'Fresher',
        'experienced' => 'Experienced Hire',
    ],

    'relationships' => ['Spouse', 'Parent', 'Sibling', 'Relative', 'Friend', 'Other'],

    /*
     | group drives which step renders the card: identity documents belong to
     | step 3, bank proof to step 4, everything else to step 6.
     |
     | `applies_to` narrows a slot to the employment types that can produce it.
     | An intern or a fresher has no previous employer, so the four slots below
     | never reach their checklist and never count against their progress. A
     | slot that is not applicable cannot be uploaded to, and an upload that is
     | already on file stays on file — it just stops being asked for.
     */
    'documents' => [
        'aadhaar_card' => ['label' => 'Aadhaar Card', 'group' => 'identity', 'mandatory' => true],
        'pan_card' => ['label' => 'PAN Card', 'group' => 'identity', 'mandatory' => true],
        'bank_proof' => ['label' => 'Cancelled Cheque / Bank Proof', 'group' => 'bank', 'mandatory' => true],
        'resume' => ['label' => 'Resume / CV', 'group' => 'employment', 'mandatory' => true],
        'education_certificates' => ['label' => 'Educational Certificates', 'group' => 'employment', 'mandatory' => true],
        'experience_letter' => ['label' => 'Previous Employment Experience Letter', 'group' => 'employment', 'mandatory' => false, 'applies_to' => ['experienced']],
        'relieving_letter' => ['label' => 'Relieving Letter', 'group' => 'employment', 'mandatory' => false, 'applies_to' => ['experienced']],
        'salary_slip' => ['label' => 'Salary Slip', 'group' => 'employment', 'mandatory' => false, 'applies_to' => ['experienced']],
        'offer_letter_ack' => ['label' => 'Offer Letter Acknowledgement', 'group' => 'employment', 'mandatory' => true],
        'photograph' => ['label' => 'Employee Photograph', 'group' => 'employment', 'mandatory' => true],
        'other' => ['label' => 'Other HR-required Document', 'group' => 'employment', 'mandatory' => false, 'applies_to' => ['experienced']],
    ],
];
