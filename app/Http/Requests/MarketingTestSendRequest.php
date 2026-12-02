<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class MarketingTestSendRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('email_marketing.send') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'marketing_template_id' => 'required|integer|exists:marketing_templates,id',
            'lead_id' => 'nullable|integer|exists:leads,id',
            'address' => 'required|email:rfc|max:255',
        ];
    }
}
