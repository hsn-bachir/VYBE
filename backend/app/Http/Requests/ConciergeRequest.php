<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConciergeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:400'],
            'context' => ['sometimes', 'array', 'list', 'max:3'],
            'context.*' => ['required', 'string', 'max:400'],
            'city_id' => ['sometimes', 'integer', 'between:1,2147483647'],
        ];
    }
}
