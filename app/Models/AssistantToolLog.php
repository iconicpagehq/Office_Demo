<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantToolLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['message_id', 'user_id', 'tool', 'arguments', 'row_count', 'duration_ms', 'error'];

    protected $casts = ['arguments' => 'array'];
}
