<?php

namespace App\Http\Requests\Weather;

use Illuminate\Foundation\Http\FormRequest;

class CitySearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('query'))) {
            $this->merge(['query' => trim($this->input('query'))]);
        }
    }

    public function rules(): array
    {
        return ['query' => ['required', 'string', 'min:2', 'max:80', 'regex:/^[\pL\pN . ,\x27-]+$/uD']];
    }
}
