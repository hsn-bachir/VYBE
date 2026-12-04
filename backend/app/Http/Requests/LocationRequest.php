<?php

namespace App\Http\Requests;

use App\Integrations\Weather\OpenMeteoClient;
use App\Support\DeviceLocation;
use Illuminate\Foundation\Http\FormRequest;

class LocationRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->isMethod('POST') ? $this->getInputSource()->all() : $this->query();
    }

    public function rules(): array
    {
        return $this->isMethod('POST')
            ? DeviceLocation::RULES + ['city_id' => ['prohibited']]
            : ['city_id' => ['required', 'integer', 'min:1', 'max:2147483647']];
    }

    public function resolveLocation(OpenMeteoClient $weather): ?array
    {
        return $this->isMethod('POST')
            ? DeviceLocation::fromValidated($this->validated())
            : $weather->cityById((int) $this->validated('city_id'));
    }
}
