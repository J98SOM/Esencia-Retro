<?php

namespace App\Http\Requests\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Tipo y longitud antes del formato (bail): la validación RFC solo se
            // ejecuta sobre texto de longitud razonable.
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['bail', 'required', 'string'],
        ];
    }
}
