<?php

namespace App\Integrations\Places;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GeoapifyClient
{
    public const RADIUS_METERS = 12000;

    public function cinemas(array $city): array
    {
        $nearby = function () use ($city): array {
            $latitude = $city['latitude'];
            $longitude = $city['longitude'];
            try {
                $response = Http::acceptJson()->withHeaders(['X-Api-Key' => $this->key()])
                    ->connectTimeout(2)->timeout(7)->withoutRedirecting()
                    ->get('https://api.geoapify.com/v2/places', [
                        'categories' => 'entertainment.cinema',
                        'filter' => 'circle:'.$longitude.','.$latitude.','.self::RADIUS_METERS,
                        'bias' => 'proximity:'.$longitude.','.$latitude,
                        'limit' => 20,
                    ]);
            } catch (ConnectionException) {
                throw new PlacesUnavailable;
            }
            $this->checkStatus($response->status());
            $features = $response->json('features');
            if (! is_array($features) || ! array_is_list($features)) {
                throw new PlacesUnavailable;
            }

            $results = [];
            $seen = [];
            foreach (array_slice($features, 0, 20) as $feature) {
                $cinema = $this->normalize($feature, $latitude, $longitude);
                if ($cinema === null) {
                    continue;
                }
                $identity = mb_strtolower($cinema['name']).':'.round($cinema['latitude'], 4).':'.round($cinema['longitude'], 4);
                if (($cinema['id'] && isset($seen['id:'.$cinema['id']])) || isset($seen['venue:'.$identity])) {
                    continue;
                }
                if ($cinema['id']) {
                    $seen['id:'.$cinema['id']] = true;
                }
                $seen['venue:'.$identity] = true;
                $results[] = $cinema;
                if (count($results) === 10) {
                    break;
                }
            }

            usort($results, fn (array $a, array $b) => $a['distance_m'] <=> $b['distance_m']);

            return $results;
        };

        return $city['id'] === null ? $nearby() : Cache::remember('cinemas:places:v1:'.$city['id'], 3600, $nearby);
    }

    public function staticMap(?int $cityId, array $cinemas): string
    {
        $markerData = array_map(fn (array $cinema) => [$cinema['latitude'], $cinema['longitude']], $cinemas);
        $cacheKey = 'cinemas:map:v1:'.$cityId.':'.hash('sha256', json_encode($markerData));

        return Cache::remember($cacheKey, 21600, function () use ($cinemas): string {
            $markers = array_map(fn (array $cinema) => [
                'lat' => $cinema['latitude'], 'lon' => $cinema['longitude'],
                'color' => '#8B5CF6', 'size' => 'medium',
            ], $cinemas);
            try {
                $response = Http::accept('image/png')->connectTimeout(2)->timeout(8)->withoutRedirecting()
                    ->post('https://maps.geoapify.com/v1/staticmap?apiKey='.rawurlencode($this->key()), [
                        'style' => 'dark-matter', 'width' => 800, 'height' => 480,
                        'format' => 'png', 'markers' => $markers,
                    ]);
            } catch (ConnectionException) {
                throw new PlacesUnavailable;
            }
            $this->checkStatus($response->status());
            $image = $response->body();
            if (! str_starts_with(strtolower($response->header('Content-Type', '')), 'image/png')
                || strlen($image) > 2_000_000 || ! str_starts_with($image, "\x89PNG\r\n\x1a\n")) {
                throw new PlacesUnavailable;
            }

            return $image;
        });
    }

    private function key(): string
    {
        $key = config('geoapify.key');
        if (! is_string($key) || trim($key) === '') {
            throw new PlacesUnavailable;
        }

        return $key;
    }

    private function checkStatus(int $status): void
    {
        if ($status === 429) {
            throw new PlacesUnavailable(true);
        }
        if ($status !== 200) {
            throw new PlacesUnavailable;
        }
    }

    private function normalize(mixed $feature, float $centerLat, float $centerLon): ?array
    {
        if (! is_array($feature)) {
            return null;
        }
        $properties = $feature['properties'] ?? null;
        $coordinates = $feature['geometry']['coordinates'] ?? null;
        if (! is_array($properties) || ! is_array($coordinates) || count($coordinates) < 2
            || ! is_string($properties['name'] ?? null) || trim($properties['name']) === ''
            || ! is_numeric($coordinates[0]) || ! is_numeric($coordinates[1])) {
            return null;
        }
        $lon = (float) $coordinates[0];
        $lat = (float) $coordinates[1];
        if (! is_finite($lat) || ! is_finite($lon) || abs($lat) > 90 || abs($lon) > 180) {
            return null;
        }
        $angle = sin(deg2rad($lat - $centerLat) / 2) ** 2
            + cos(deg2rad($centerLat)) * cos(deg2rad($lat)) * sin(deg2rad($lon - $centerLon) / 2) ** 2;
        $distance = (int) round(12742000 * asin(min(1, sqrt($angle))));
        if ($distance > self::RADIUS_METERS) {
            return null;
        }
        $address = $properties['formatted'] ?? null;

        return [
            'id' => is_string($properties['place_id'] ?? null) ? mb_substr($properties['place_id'], 0, 120) : null,
            'name' => mb_substr(trim($properties['name']), 0, 120),
            'address' => is_string($address) && trim($address) !== '' ? mb_substr(trim($address), 0, 220) : null,
            'latitude' => $lat, 'longitude' => $lon, 'distance_m' => $distance,
        ];
    }
}
