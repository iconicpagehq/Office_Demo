<?php

namespace App\Gamification\Points\Models;

use Illuminate\Database\Eloquent\Model;

class XpLevel extends Model
{
    protected $fillable = [
        'slug',
        'label',
        'min_points',
        'badge_color',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'min_points' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
