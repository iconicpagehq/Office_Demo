<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasCampaignAudience;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "How many leads is this, and what will they get?" — the wizard's step 3.
 *
 * Same audience grammar as the send, same service method as the leads-screen
 * modal, so the number a manager reads before pressing Schedule is the number
 * the send resolves when it starts.
 */
class MarketingCampaignPreviewRequest extends FormRequest
{
    use HasCampaignAudience;

    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.view') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return array_merge($this->campaignAudienceRules(), [
            'marketing_template_id' => 'required|integer|exists:marketing_templates,id',
            'ignore_cooldown' => 'nullable|boolean',
            'open_tracking' => 'nullable|boolean',
            'click_tracking' => 'nullable|boolean',
        ]);
    }

    public function templateId(): int
    {
        return (int) $this->input('marketing_template_id');
    }

    public function openTracking(): bool
    {
        return $this->boolean('open_tracking') && (bool) config('marketing.open_tracking', false);
    }

    public function clickTracking(): bool
    {
        return $this->boolean('click_tracking') && (bool) config('marketing.click_tracking', false);
    }
}
