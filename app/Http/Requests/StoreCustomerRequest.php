<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:customers,email',
            'phone' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
            'industry' => 'nullable|string|max:120',
            'brands' => 'nullable|string|max:1000',
            'address' => 'nullable|string',
            'status' => 'nullable|in:active,inactive',
            'monthly_mrr' => 'nullable|numeric|min:0|max:999999999',
            'designated_person' => 'nullable|string|max:255',
            'assigned_to' => 'nullable|exists:users,id',
        ];

        return $rules;
    }
}
