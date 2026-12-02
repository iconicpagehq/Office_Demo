<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/**
 * A shared label on threads — "hot", "waiting on quote", "do not call".
 *
 * A vocabulary rather than free text because the inbox filters on it: if anyone
 * can type any string, "pricing" and "Price" become two filters and the queue
 * stops being navigable.
 */
class WaChatTag extends Model
{
    /** Colours the inbox can render without a stylesheet change per tag. */
    public const COLORS = ['neutral', 'blue', 'green', 'amber', 'orange', 'red', 'purple', 'cyan'];

    protected $fillable = [
        'name',
        'color',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(WaConversation::class, 'wa_conversation_tag', 'tag_id', 'conversation_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * The slug the API and the composer both accept, so /tag and the chip in the
     * customer panel cannot drift into two different spellings of one label.
     */
    public static function normaliseName(string $name): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', $name) ?? $name), 60, '');
    }

    public static function colourFor(?string $colour): string
    {
        return in_array($colour, self::COLORS, true) ? $colour : 'neutral';
    }
}
