<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Why a campaign changed state, in the campaign's own words.
 */
class WaCampaignLog extends Model
{
    protected $fillable = [
        'wa_campaign_id',
        'action',
        'detail',
        'user_id',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WaCampaign::class, 'wa_campaign_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function record(WaCampaign $campaign, string $action, ?string $detail = null, ?int $userId = null): void
    {
        static::query()->create([
            'wa_campaign_id' => $campaign->id,
            'action' => Str::limit($action, 30, ''),
            'detail' => $detail === null ? null : Str::limit($detail, 300, ''),
            'user_id' => $userId,
        ]);
    }
}
