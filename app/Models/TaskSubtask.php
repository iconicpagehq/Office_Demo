<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaskSubtask extends Model
{
    use HasFactory;

    protected $fillable = [
        'task_id',
        'title',
        'assigned_to',
        'is_completed',
        'sort_order',
    ];

    protected $casts = [
        'assigned_to' => 'integer',
        'is_completed' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected $attributes = [
        'is_completed' => false,
        'sort_order' => 0,
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}