<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One employee's KYC submission.
 *
 * `identity_information` and `bank_information` hold the numbers that must never
 * appear in a list, a log line or a JSON payload by accident, so they are
 * encrypted at rest and excluded from `$hidden` serialization. Read them through
 * the mask helpers unless the viewer holds kyc.verify.
 */
class EmployeeKyc extends Model
{
    protected $table = 'employee_kyc';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'status',
        'personal_information',
        'permanent_address',
        'current_address',
        'identity_information',
        'bank_information',
        'emergency_contact',
        'completion_percentage',
        'submitted_at',
        'reviewed_at',
        'verified_at',
        'reviewer_id',
        'hr_remarks',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['identity_information', 'bank_information'];

    protected function casts(): array
    {
        return [
            'personal_information' => 'array',
            'permanent_address' => 'array',
            'current_address' => 'array',
            'identity_information' => 'encrypted:array',
            'bank_information' => 'encrypted:array',
            'emergency_contact' => 'array',
            'completion_percentage' => 'integer',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeKycDocument::class, 'employee_kyc_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(EmployeeKycLog::class, 'employee_kyc_id');
    }

    /**
     * Whether the employee may still change this submission.
     */
    public function isEditable(): bool
    {
        return in_array($this->status, config('employee_kyc.editable_statuses', []), true);
    }

    public function isSubmitted(): bool
    {
        return in_array($this->status, ['submitted', 'under_review', 'resubmitted', 'verified'], true);
    }

    /**
     * What the employee declared in step 1, as a `config('employee_kyc.employment_types')` key.
     *
     * An undeclared record is treated as experienced, which is the checklist that
     * hides nothing: the alternative would be to silently drop documents a
     * submission was already measured against.
     */
    public function employmentType(): string
    {
        $declared = (string) ($this->personal_information['employment_type'] ?? '');

        return array_key_exists($declared, config('employee_kyc.employment_types', []))
            ? $declared
            : 'experienced';
    }

    public function employmentTypeLabel(): string
    {
        return config('employee_kyc.employment_types.'.$this->employmentType(), 'Experienced Hire');
    }

    /**
     * Aadhaar keeps its grouping: "XXXX XXXX 4821".
     */
    public function maskedAadhaar(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) ($this->identity_information['aadhaar_number'] ?? ''));

        return $digits === '' ? null : 'XXXX XXXX '.substr($digits, -4);
    }

    /**
     * PAN keeps its shape: "ABCDE****F".
     */
    public function maskedPan(): ?string
    {
        $pan = strtoupper(trim((string) ($this->identity_information['pan_number'] ?? '')));

        if ($pan === '') {
            return null;
        }

        return substr($pan, 0, 5).str_repeat('*', max(0, strlen($pan) - 6)).substr($pan, -1);
    }

    /**
     * Account number keeps only its last four: "XXXXXXXXXX4521".
     */
    public function maskedAccount(): ?string
    {
        $account = preg_replace('/\D/', '', (string) ($this->bank_information['account_number'] ?? ''));

        if ($account === '') {
            return null;
        }

        return str_repeat('X', max(0, strlen($account) - 4)).substr($account, -4);
    }
}
