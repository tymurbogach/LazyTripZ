<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Una sola pasada de validación: con arrays grandes, fallar en la
     * primera regla evita las consultas `exists` por elemento.
     */
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'current_password' => 'required|string',
            'decisions' => 'nullable|array',
            'decisions.*.trip_id' => 'required|integer|exists:trips,id|distinct',
            'decisions.*.action' => 'required|in:transfer,delete',
            'decisions.*.new_admin_user_id' => 'nullable|integer|exists:users,id',
            'decisions.*.confirm' => 'nullable|boolean',
        ];
    }
}
