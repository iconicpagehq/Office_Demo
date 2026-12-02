<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only KYC audit trail: who moved what, from which status to which.
 *
 * Rows are never updated, which is why UPDATED_AT is null. Remarks are the HR
 * text the employee sees, so they are stored as written.
 */
class EmployeeKycLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_kyc_id',
        'employee_kyc_document_id',
        'actor_id',
        'action',
        'previous_status',
        'new_status',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function kyc(): BelongsTo
    {
        return $this->belongsTo(EmployeeKyc::class, 'employee_kyc_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(EmployeeKycDocument::class, 'employee_kyc_document_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
