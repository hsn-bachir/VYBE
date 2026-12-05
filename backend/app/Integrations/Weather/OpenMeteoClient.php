<?php

namespace App\Integrations\Weather;

use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class OpenMeteoClient
{
    public function cities(string $query): array
    {
        $key = 'weather:city-search:v1:'.hash('sha256', mb_strtolower($query));

        $cities = Cache::remember($key, 86400, function () use ($query): array {
            $body = $this->get('https://geocoding-api.open-meteo.com/v1/search',
                ['name' => $query, 'count' => 5, 'language' => 'en', 'format' => 'json']);
            if (! is_array($body['results'] ?? []) || ! array_is_list($body['results'] ?? [])) {
                throw new WeatherUnavailable;
            }

            return array_values(array_filter(array_map($this->city(...), array_slice($body['results'] ?? [], 0, 5))));
        });

        foreach ($cities as $city) {
            Cache::add('weather:city:v1:'.$city['id'], $city, 86400);
        }

        return $cities;
    }

    public function cityById(int $id): ?array
    {
        return Cache::remember('weather:city:v1:'.$id, 86400, function () use ($id): ?array {
            $body = $this->get('https://geocoding-api.open-meteo.com/v1/get', ['id' => $id], allowNotFound: true);

            if ($body === null) {
                return null;
            }
            $city = $this->city($body);
            if ($city === null) {
                throw new WeatherUnavailable;
            }

            return $city;
        });
    }

    public function current(array $city): array
    {
        $forecast = function () use ($city): array {
            $body = $this->get('https://api.open-meteo.com/v1/forecast', [
                'latitude' => $city['latitude'], 'longitude' => $city['longitude'],
                'current' => 'weather_code', 'timezone' => 'UTC', 'forecast_days' => 1,
            ]);
            $current = $body['current'] ?? null;
            $code = is_array($current) ? ($current['weather_code'] ?? null) : null;
            $time = is_array($current) ? ($current['time'] ?? null) : null;
            if (! is_int($code) || $code < 0 || $code > 99 || ! is_string($time)
                || ! ($parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $time, new \DateTimeZone('UTC')))
                || $parsed->format('Y-m-d\TH:i') !== $time) {
                throw new WeatherUnavailable;
            }

            return ['code' => $code, 'observed_at' => $parsed->format('Y-m-d\TH:i:s\Z')];
        };

        return $city['id'] === null ? $forecast() : Cache::remember('weather:current:v1:'.$city['id'], 600, $forecast);
    }

    private function city(mixed $row): ?array
    {
        if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] < 1
            || ! is_string($row['name'] ?? null) || trim($row['name']) === ''
            || ! is_string($row['country'] ?? null) || trim($row['country']) === ''
            || ! is_numeric($row['latitude'] ?? null) || ! is_numeric($row['longitude'] ?? null)
            || abs((float) $row['latitude']) > 90 || abs((float) $row['longitude']) > 180) {
            return null;
        }
        $name = mb_substr(trim($row['name']), 0, 100);
        $country = mb_substr(trim($row['country']), 0, 100);
        $region = is_string($row['admin1'] ?? null) ? mb_substr(trim($row['admin1']), 0, 100) : null;

        return ['id' => $row['id'], 'name' => $name, 'country' => $country, 'region' => $region ?: null,
            'label' => implode(', ', array_filter([$name, $region, $country])),
            'latitude' => (float) $row['latitude'], 'longitude' => (float) $row['longitude']];
    }

    private function get(string $url, array $query, bool $allowNotFound = false): ?array
    {
        try {
            $response = Http::acceptJson()->connectTimeout(4)->timeout(6)->withoutRedirecting()->get($url, $query);
        } catch (ConnectionException) {
            throw new WeatherUnavailable;
        }
        if ($allowNotFound && $response->status() === 404) {
            return null;
        }
        $body = $response->json();
        if ($response->status() !== 200 || ! is_array($body) || array_is_list($body) || ($body['error'] ?? false) === true) {
            throw new WeatherUnavailable;
        }

        return $body;
    }
}
