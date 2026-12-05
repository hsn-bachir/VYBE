<?php

namespace App\Http\Requests;

use App\Support\DeviceLocation;
use Illuminate\Foundation\Http\FormRequest;

class ConciergeRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:400'],
            'context' => ['sometimes', 'array', 'list', 'max:3'],
            'context.*' => ['required', 'string', 'max:400'],
            'context_movie_id' => ['sometimes', 'required', 'integer', 'between:1,2147483647'],
            'city_id' => ['sometimes', 'integer', 'between:1,2147483647', 'prohibits:device_location'],
            'device_location' => ['sometimes', 'required', 'array:latitude,longitude'],
            'device_location.latitude' => ['exclude_without:device_location', ...DeviceLocation::RULES['latitude']],
            'device_location.longitude' => ['exclude_without:device_location', ...DeviceLocation::RULES['longitude']],
        ];
    }
}
