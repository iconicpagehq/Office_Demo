<?php

namespace App\Gamification\Events;

use App\Gamification\Frames\Models\EmployeeUnlockedFrame;

class FrameUnlocked
{
    public function __construct(public readonly EmployeeUnlockedFrame $unlock)
    {
    }
}
