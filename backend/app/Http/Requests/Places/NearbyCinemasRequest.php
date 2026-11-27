<?php

namespace App\Http\Requests\Places;

use Illuminate\Foundation\Http\FormRequest;

class NearbyCinemasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['city_id' => ['required', 'integer', 'min:1', 'max:2147483647']];
    }
}
