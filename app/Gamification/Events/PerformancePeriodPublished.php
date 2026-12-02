<?php

namespace App\Gamification\Events;

use App\Gamification\Rankings\Models\PerformancePeriod;

class PerformancePeriodPublished
{
    public function __construct(public readonly PerformancePeriod $period)
    {
    }
}
