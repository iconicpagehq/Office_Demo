<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A single KYC document slot for one employee.
 *
 * One row per document type rather than one row per upload, so a replacement
 * keeps the slot's history in employee_kyc_logs and the employee never has to
 * re-upload the other five files when only one was rejected.
 *
 * `file_path` is relative to the private disk and is deliberately never
 * serialized — clients address the file by this row's id.
 */
class EmployeeKycDocument extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_kyc_id',
        'user_id',
        'document_key',
        'label',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
        'is_mandatory',
        'status',
        'uploaded_at',
        'reviewed_at',
        'reviewer_id',
        'hr_remarks',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['file_path', 'employee_kyc_id', 'user_id'];

    protected function casts(): array
    {
        return [
            'is_mandatory' => 'boolean',
            'file_size' => 'integer',
            'uploaded_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function kyc(): BelongsTo
    {
        return $this->belongsTo(EmployeeKyc::class, 'employee_kyc_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    /**
     * The private disk is the `local` disk (storage/app/private).
     */
    public function existsOnDisk(): bool
    {
        return $this->file_path !== null && Storage::disk('local')->exists($this->file_path);
    }

    /**
     * Whether the employee still has to act on this slot.
     */
    public function needsAttention(): bool
    {
        return $this->is_mandatory
            && in_array($this->status, ['not_uploaded', 'rejected', 'replacement_required'], true);
    }

    public function deleteFile(): void
    {
        if ($this->file_path !== null) {
            Storage::disk('local')->delete($this->file_path);
        }
    }
}
