<?php

namespace App\Gamification\Events;

use App\Gamification\Recognition\Models\RecognitionAward;

class RecognitionAwarded
{
    public function __construct(public readonly RecognitionAward $award)
    {
    }
}
