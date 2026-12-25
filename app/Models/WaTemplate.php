<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A saved WhatsApp message: the snippet the lead modal inserts, the /shortcut the
 * composer expands, and the body a campaign or an automation sends.
 *
 * One table for all three on purpose. The automation engine already selects a
 * `wa_template_id`, the settings screen already edits these, and a "quick reply"
 * that is a different object from a "template" would mean two libraries that
 * drift apart on the same number.
 */
class WaTemplate extends Model
{
    public const CATEGORIES = [
        'welcome' => 'Welcome',
        'sales' => 'Sales',
        'support' => 'Support',
        'follow-up' => 'Follow-up',
        'payment' => 'Payment',
        'invoice' => 'Invoice',
        'general' => 'General',
    ];

    /**
     * The only placeholders this module substitutes. Deliberately short and
     * fixed: every name here maps to a column the CRM already has, so a template
     * cannot quietly invent a field and then render an empty space.
     */
    public const VARIABLES = [
        'name' => 'Contact name',
        'company' => 'Company',
        'phone' => 'Phone number',
        'employee_name' => 'Assigned employee',
        'lead_status' => 'Lead status',
        'invoice_number' => 'Invoice number',
        'amount' => 'Invoice amount',
        'due_date' => 'Due date',
        'brand' => 'Brand name',
    ];

    protected $fillable = [
        'name',
        'category',
        'shortcut',
        'body',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Campaigns that sent this wording.
     *
     * Kept as a relation rather than a counter so deleting a template can be
     * refused: a sent broadcast whose text no longer exists stops being evidence.
     *
     * @return HasMany<WaCampaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(WaCampaign::class, 'wa_template_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public static function categoryLabel(?string $category): string
    {
        return self::CATEGORIES[$category] ?? 'General';
    }

    /**
     * Shortcut in the shape the composer matches: lowercase, no slash, no space.
     */
    public static function normaliseShortcut(?string $shortcut): ?string
    {
        $clean = Str::lower(trim(ltrim((string) $shortcut, '/')));
        $clean = preg_replace('/[^a-z0-9_-]/', '', $clean) ?? '';

        return $clean === '' ? null : Str::limit($clean, 40, '');
    }

    /**
     * Placeholders this body actually uses, for the editor's preview list.
     *
     * @return list<string>
     */
    public function usedVariables(): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', (string) $this->body, $matches);

        return array_values(array_unique(array_intersect(
            $matches[1] ?? [],
            array_keys(self::VARIABLES),
        )));
    }

    /** Does the text the composer is holding name this shortcut? */
    public function looksLike(string $typed): bool
    {
        $shortcut = self::normaliseShortcut($this->shortcut);

        return $shortcut !== null && $shortcut === self::normaliseShortcut($typed);
    }

    /**
     * What a template may draw on, read from the rows in front of us.
     *
     * A key is present only when the CRM genuinely holds the value. That is the
     * whole contract: `unresolved()` can then refuse the send instead of
     * delivering "Hi {{name}}" to a customer, and the preview can show exactly
     * which blanks the sender has to fill.
     *
     * @return array<string, string>
     */
    public static function contextFor(?Lead $lead = null, ?WaConversation $conversation = null, ?User $sender = null): array
    {
        $context = [];

        $name = trim((string) $lead?->name);

        if ($name === '' && $conversation !== null) {
            // An unlinked thread still has a name WhatsApp announced. Better than
            // nothing, and it is the contact's own, not invented.
            $name = trim((string) ($conversation->contact?->saved_name ?: $conversation->contact?->push_name));
        }

        if ($name !== '') {
            $context['name'] = $name;
        }

        $company = trim((string) $lead?->company);

        if ($company !== '') {
            $context['company'] = $company;
        }

        $phone = trim((string) ($lead?->phone ?: $conversation?->phone));

        if ($phone !== '') {
            $context['phone'] = $phone;
        }

        if ($lead?->status) {
            $context['lead_status'] = Str::ucfirst(str_replace('_', ' ', (string) $lead->status));
        }

        $employee = trim((string) ($sender?->name ?: $lead?->assignedUser?->name));

        if ($employee !== '') {
            $context['employee_name'] = $employee;
        }

        return $context;
    }

    /**
     * Fill the placeholders this context can answer, leave the rest visible.
     */
    public function render(array $context): string
    {
        return static::fillText((string) $this->body, $context);
    }

    /**
     * Replace `{{variable}}` placeholders in any message text using the given context.
     *
     * @param  array<string, string>  $context
     */
    public static function fillText(string $text, array $context): string
    {
        return preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            static fn (array $m): string => isset($context[$m[1]]) ? (string) $context[$m[1]] : $m[0],
            $text,
        ) ?? '';
    }

    /**
     * Placeholder names this body wants that the context cannot answer.
     *
     * @return list<string>
     */
    public function unresolved(array $context): array
    {
        return array_values(array_diff($this->usedVariables(), array_keys($context)));
    }
}
