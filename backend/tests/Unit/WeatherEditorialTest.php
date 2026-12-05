<?php

namespace Tests\Unit;

use App\Services\Recommendations\WeatherEditorial;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WeatherEditorialTest extends TestCase
{
    public static function conditions(): array
    {
        return [[0, 'Clear skies', [12, 35]], [3, 'Cloudy skies', [18, 14]],
            [45, 'Fog', [9648, 53]], [61, 'Rain', [18, 10749]], [75, 'Snow', [10751, 14]],
            [95, 'Thunderstorms', [28, 53]], [99, 'Thunderstorms', [28, 53]],
            [42, 'Changing skies', [12, 18]]];
    }

    #[DataProvider('conditions')]
    public function test_editorial_pairing_is_explicit(int $code, string $condition, array $genres): void
    {
        $result = (new WeatherEditorial)->forCode($code);
        $this->assertSame($condition, $result['condition']);
        $this->assertSame($genres, $result['genres']);
        $this->assertNotEmpty($result['reason']);
    }
}
