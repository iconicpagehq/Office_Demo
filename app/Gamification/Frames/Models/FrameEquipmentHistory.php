<?php

namespace App\Gamification\Frames\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FrameEquipmentHistory extends Model
{
    public $timestamps = false;

    protected $table = 'profile_ring_equipment_history';

    protected $fillable = [
        'user_id',
        'avatar_frame_id',
        'action',
        'source',
        'changed_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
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
