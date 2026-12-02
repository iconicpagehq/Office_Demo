<?php

namespace App\Http\Requests;

use App\Models\MarketingTemplate;
use Illuminate\Foundation\Http\FormRequest;

class StoreMarketingTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.templates') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
            'subject' => 'required|string|max:255',
            'html_body' => 'required|string|max:120000',
            'followup_type' => 'nullable|in:call,email,meeting,visit,other',
            'followup_event' => 'nullable|in:'.implode(',', MarketingTemplate::EVENTS),
            'is_active' => 'nullable|boolean',
        ];
    }

    public function attributes(): array
    {
        return [
            'html_body' => 'email body',
            'followup_event' => 'trigger',
        ];
    }
}
