<?php

namespace App\Gamification\Points\Models;

use Illuminate\Database\Eloquent\Model;

class XpRule extends Model
{
    protected $fillable = [
        'slug',
        'name',
        'description',
        'event_type',
        'points',
        'daily_cap',
        'rules_version',
        'is_active',
        'starts_at',
        'expires_at',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'daily_cap' => 'integer',
            'rules_version' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    public function isCurrentlyActive(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        $now = now();
        if ($this->starts_at && $this->starts_at->isAfter($now)) {
            return false;
        }
        if ($this->expires_at && $this->expires_at->isBefore($now)) {
            return false;
        }

        return true;
    }
}
