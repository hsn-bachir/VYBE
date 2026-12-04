<?php

namespace App\Support;

class DeviceLocation
{
    public const RULES = [
        'latitude' => ['required', 'numeric', 'between:-90,90'],
        'longitude' => ['required', 'numeric', 'between:-180,180'],
    ];

    public static function fromValidated(array $coordinates): array
    {
        return [
            'id' => null,
            'name' => 'your location',
            'label' => 'Approximate device location',
            'latitude' => round((float) $coordinates['latitude'], 3),
            'longitude' => round((float) $coordinates['longitude'], 3),
        ];
    }
}
