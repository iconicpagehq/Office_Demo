<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssistantMessage extends Model
{
    protected $fillable = ['conversation_id', 'role', 'text', 'blocks', 'model', 'prompt_tokens', 'output_tokens'];

    protected $casts = ['blocks' => 'array'];
}
