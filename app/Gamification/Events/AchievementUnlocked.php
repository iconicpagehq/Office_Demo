<?php

namespace App\Gamification\Events;

use App\Gamification\Achievements\Models\Achievement;
use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Models\User;

class AchievementUnlocked
{
    public function __construct(
        public readonly User $user,
        public readonly Achievement $achievement,
        public readonly EmployeeAchievement $unlock,
    ) {
    }
}
