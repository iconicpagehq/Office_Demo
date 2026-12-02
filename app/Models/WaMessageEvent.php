<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Raw webhook payloads, for troubleshooting and manual replay. Written before
 * any handler runs, so a handler bug can be diagnosed from the original data.
 */
class WaMessageEvent extends Model
{
    protected $fillable = [
        'event',
        'payload',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}
