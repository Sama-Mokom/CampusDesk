<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PickupOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'staff';
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'request_id'       => ['required', 'integer', 'exists:requests,id'],
            'reason'           => ['required', 'string', 'min:10', 'max:500'],
            'received_by_note' => ['nullable', 'string', 'max:150'],
        ];
    }
}
