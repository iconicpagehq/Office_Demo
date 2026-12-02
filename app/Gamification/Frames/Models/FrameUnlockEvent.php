<?php

namespace App\Gamification\Frames\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FrameUnlockEvent extends Model
{
    use HasFactory;

    public const STATUS_UNLOCKED = 'unlocked';
    public const STATUS_ALREADY_UNLOCKED = 'already_unlocked';
    public const STATUS_NOT_ELIGIBLE = 'not_eligible';
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'avatar_frame_id',
        'trigger_type',
        'trigger_reference',
        'evaluation_key',
        'rules_version',
        'status',
        'progress_snapshot',
        'error_message',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'rules_version' => 'integer',
            'progress_snapshot' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function frame(): BelongsTo
    {
        return $this->belongsTo(AvatarFrame::class, 'avatar_frame_id');
    }
}
