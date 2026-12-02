<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasMarketingAudience;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The preview that runs before a send: the same audience grammar, the same
 * scope, so the rendered mail and the count belong to the same set of people.
 */
class MarketingPreviewRequest extends FormRequest
{
    use HasMarketingAudience;

    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.view') ?? false;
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
