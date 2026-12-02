<?php

namespace App\Gamification\Events;

use App\Models\Task;

class TaskVerified
{
    public function __construct(public readonly Task $task)
    {
    }
}
