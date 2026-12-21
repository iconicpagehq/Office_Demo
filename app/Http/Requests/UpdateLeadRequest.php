<?php

namespace App\Http\Requests;

use App\Models\Lead;
use Illuminate\Foundation\Http\FormRequest;

class UpdateLeadRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->has('email') && is_string($this->input('email'))) {
            $merge['email'] = strtolower(trim($this->input('email')));
        }
        if ($this->has('phone') && is_string($this->input('phone'))) {
            $trimmedPhone = trim($this->input('phone'));
            $merge['phone'] = $trimmedPhone !== '' ? $trimmedPhone : null;
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $routeLead = $this->route('lead');
        $ignoreLeadId = $routeLead instanceof Lead ? $routeLead->id : (is_numeric($routeLead) ? (int) $routeLead : null);

        return array_merge(Lead::contactValidationRules(true, $ignoreLeadId), [
            'company' => 'nullable|string|max:255',
            'source' => 'nullable|string|max:255',
            'lead_sheet_id' => 'nullable|exists:lead_sheets,id',
            'status' => 'nullable|in:new,contacted,follow_up,interested,qualified,converted,won,lost',
            'assigned_to' => 'nullable|exists:users,id',
            'extra_fields' => 'nullable|array',
            'extra_fields.*' => 'nullable|string|max:1000',
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return Lead::contactValidationMessages();
    }
}
