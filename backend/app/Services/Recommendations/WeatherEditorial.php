<?php

namespace App\Services\Recommendations;

class WeatherEditorial
{
    public function forCode(int $code): array
    {
        return match (true) {
            $code <= 1 => ['condition' => 'Clear skies', 'genres' => [12, 35], 'reason' => 'Adventure and comedy for a clear day.'],
            $code <= 3 => ['condition' => 'Cloudy skies', 'genres' => [18, 14], 'reason' => 'Drama and fantasy for a cloudy day.'],
            in_array($code, [45, 48], true) => ['condition' => 'Fog', 'genres' => [9648, 53], 'reason' => 'Mystery and thrillers for a foggy day.'],
            in_array($code, [71, 73, 75, 77, 85, 86], true) => ['condition' => 'Snow', 'genres' => [10751, 14], 'reason' => 'Family and fantasy films for a snowy day.'],
            $code >= 95 => ['condition' => 'Thunderstorms', 'genres' => [28, 53], 'reason' => 'Action and thrillers for stormy skies.'],
            in_array($code, [51, 53, 55, 56, 57, 61, 63, 65, 66, 67, 80, 81, 82], true) => ['condition' => 'Rain', 'genres' => [18, 10749], 'reason' => 'Drama and romance for a rainy day.'],
            default => ['condition' => 'Changing skies', 'genres' => [12, 18], 'reason' => 'Adventure and drama for changing skies.'],
        };
    }
}
