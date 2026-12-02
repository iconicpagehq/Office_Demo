<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasMarketingAudience;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The one-click send from the leads screen.
 *
 * Which leads the actor may actually mail is decided by applyDataScope inside
 * the audience resolver, never by a validation rule — a rule that filtered ids
 * in validation would drift from the rule that filters them in the query, and
 * then the number confirmed would not be the number sent.
 */
class MarketingQuickSendRequest extends FormRequest
{
    use HasMarketingAudience;

    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.send') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return array_merge($this->audienceRules(), [
            'marketing_template_id' => 'required|integer|exists:marketing_templates,id',
            'ignore_cooldown' => 'nullable|boolean',
        ]);
    }

    public function templateId(): int
    {
        return (int) $this->input('marketing_template_id');
    }
}
