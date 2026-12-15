<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tool\Weather;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;
use App\Tool\Support\ToolArgumentGuards;
use App\Tool\Support\ToolMetadata;
use App\Tool\Support\ToolOutput;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesInterface;
use Symfony\AI\Agent\Toolbox\Source\HasSourcesTrait;
use Symfony\AI\Agent\Toolbox\Source\Source;
use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsTool('weather_forecast', description: 'Current weather and multi-day forecast for a place: temperature, rain, wind.',
    metadata: [ToolMetadata::KEY => new ToolMetadata('tool.activity.weather_check', 'lucide:cloud-sun', PolicyDecision::ALLOW, ToolDisclosure::ALWAYS, ToolMetadata::ASSISTANT)])]
final class WeatherTool implements HasSourcesInterface
{
    use HasSourcesTrait;
    use ToolArgumentGuards;

    private const string GEOCODING_URL = 'https://geocoding-api.open-meteo.com/v1/search';
    private const string FORECAST_URL = 'https://api.open-meteo.com/v1/forecast';

    public function __construct(
        private HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @param string $location Free-text city or place name; when the user names none, the one from memory
     */
    public function __invoke(
        string $location,
        #[Schema(minimum: 1, maximum: 7)]
        int $days = 3,
        #[Schema(enum: ['celsius', 'fahrenheit'])]
        string $temperature_unit = 'celsius',
    ): string {
        $location = $this->requireString($location, 'location');
        $days = clamp($days, 1, 7);
        $unit = 'fahrenheit' === $temperature_unit ? 'fahrenheit' : 'celsius';

        $place = $this->resolveLocation($location);
        $timezone = \is_string($place['timezone'] ?? null) ? $place['timezone'] : 'auto';

        $forecastQuery = [
            'latitude' => $place['latitude'] ?? null,
            'longitude' => $place['longitude'] ?? null,
            'timezone' => $timezone,
            'temperature_unit' => $unit,
            'current' => 'temperature_2m,apparent_temperature,relative_humidity_2m,wind_speed_10m,wind_direction_10m,weather_code,precipitation,is_day',
            'daily' => 'temperature_2m_max,temperature_2m_min,weather_code,precipitation_sum,wind_speed_10m_max',
            'forecast_days' => $days,
        ];

        $data = $this->fetchJson(self::FORECAST_URL, $forecastQuery);

        $this->addSource(new Source('Open-Meteo', self::FORECAST_URL.'?'.http_build_query($forecastQuery), ''));

        return ToolOutput::encode([
            'location' => [
                'name' => $place['name'] ?? $location,
                'country' => $place['country'] ?? null,
                'latitude' => $place['latitude'] ?? null,
                'longitude' => $place['longitude'] ?? null,
                'timezone' => $data['timezone'] ?? $timezone,
            ],
            'current' => $this->buildCurrent($data),
            'units' => $this->buildUnits($data),
            'daily' => $this->buildDaily($data),
            'provider' => 'open-meteo',
        ]);
    }

    /**
     * A postal code has no meaning to Open-Meteo's geocoder, which only indexes place names — a
     * query like "Montreuil (93100)" or "Montreuil 93100" returns zero results verbatim. This
     * tries the raw text first (preserves the common case), then falls back to the text with the
     * postal code/parentheses stripped, using the postal code itself only to disambiguate between
     * same-named places once results come back.
     *
     * @return array<string, mixed>
     */
    private function resolveLocation(string $location): array
    {
        $postalCode = preg_match('/\b(\d{4,6})\b/', $location, $matches) ? $matches[1] : null;

        foreach ($this->locationCandidates($location) as $candidate) {
            $place = $this->pickResult($this->fetchJson(self::GEOCODING_URL, [
                'name' => $candidate,
                'count' => 10,
                'language' => 'en',
                'format' => 'json',
            ]), $postalCode);

            if (null !== $place) {
                return $place;
            }
        }

        throw new \RuntimeException(\sprintf('No location found for "%s". Retry with the plain city name only, without postal code or parentheses.', $location));
    }

    /**
     * @return list<string>
     */
    private function locationCandidates(string $location): array
    {
        $candidates = [$location];

        $cleaned = preg_replace('/\(.*?\)/', ' ', $location) ?? $location;
        $cleaned = preg_replace('/\b\d{4,6}\b/', ' ', $cleaned) ?? $cleaned;
        $cleaned = trim(preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned);

        if ('' !== $cleaned) {
            $candidates[] = $cleaned;

            $beforeComma = trim(explode(',', $cleaned)[0]);
            if ('' !== $beforeComma) {
                $candidates[] = $beforeComma;
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    private function pickResult(array $data, ?string $postalCode): ?array
    {
        $results = $data['results'] ?? null;
        if (!\is_array($results) || [] === $results) {
            return null;
        }

        $valid = array_values(array_filter(
            $results,
            static fn (mixed $result): bool => \is_array($result) && is_numeric($result['latitude'] ?? null) && is_numeric($result['longitude'] ?? null)
        ));
        if ([] === $valid) {
            return null;
        }

        if (null !== $postalCode) {
            foreach ($valid as $result) {
                $postcodes = \is_array($result['postcodes'] ?? null) ? $result['postcodes'] : [];
                foreach ($postcodes as $postcode) {
                    // "93100" or "42001 CEDEX 1" — the postal code is always the first token
                    if (\is_string($postcode) && explode(' ', $postcode)[0] === $postalCode) {
                        return $result;
                    }
                }
            }
        }

        return $valid[0];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function fetchJson(string $url, array $query): array
    {
        $response = $this->httpClient->request('GET', $url, [
            'query' => $query,
            'timeout' => 10,
            'max_duration' => 20,
        ]);

        try {
            $data = $response->toArray(false);
        } catch (\Throwable $e) {
            // a transport-level failure (timeout, DNS, connection refused) leaves no status to read
            try {
                $status = $response->getStatusCode();
            } catch (\Throwable) {
                throw new \RuntimeException(\sprintf('Open-Meteo request failed: %s.', rtrim($e->getMessage(), '.')), previous: $e);
            }

            throw new \RuntimeException(\sprintf('Open-Meteo returned an invalid response (HTTP %d).', $status), previous: $e);
        }

        $status = $response->getStatusCode();
        if ($status >= 400) {
            $reason = \is_string($data['reason'] ?? null) ? rtrim($data['reason'], '.') : null;

            throw new \RuntimeException(null !== $reason ? \sprintf('Open-Meteo request failed (HTTP %d): %s.', $status, $reason) : \sprintf('Open-Meteo request failed (HTTP %d).', $status));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function buildCurrent(array $data): array
    {
        $current = \is_array($data['current'] ?? null) ? $data['current'] : [];
        $code = self::asInt($current['weather_code'] ?? null);

        return [
            'time' => $current['time'] ?? null,
            'temperature' => $current['temperature_2m'] ?? null,
            'apparent_temperature' => $current['apparent_temperature'] ?? null,
            'humidity' => $current['relative_humidity_2m'] ?? null,
            'wind_speed' => $current['wind_speed_10m'] ?? null,
            'wind_direction' => $current['wind_direction_10m'] ?? null,
            'precipitation' => $current['precipitation'] ?? null,
            'weather_code' => $code,
            'condition' => self::describeWeatherCode($code),
            'is_day' => 1 === self::asInt($current['is_day'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function buildUnits(array $data): array
    {
        $units = \is_array($data['current_units'] ?? null) ? $data['current_units'] : [];

        return [
            'temperature' => $units['temperature_2m'] ?? null,
            'wind_speed' => $units['wind_speed_10m'] ?? null,
            'precipitation' => $units['precipitation'] ?? null,
            'humidity' => $units['relative_humidity_2m'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private function buildDaily(array $data): array
    {
        $daily = \is_array($data['daily'] ?? null) ? $data['daily'] : [];

        $times = \is_array($daily['time'] ?? null) ? array_values($daily['time']) : [];
        $tempMax = \is_array($daily['temperature_2m_max'] ?? null) ? array_values($daily['temperature_2m_max']) : [];
        $tempMin = \is_array($daily['temperature_2m_min'] ?? null) ? array_values($daily['temperature_2m_min']) : [];
        $codes = \is_array($daily['weather_code'] ?? null) ? array_values($daily['weather_code']) : [];
        $precip = \is_array($daily['precipitation_sum'] ?? null) ? array_values($daily['precipitation_sum']) : [];
        $wind = \is_array($daily['wind_speed_10m_max'] ?? null) ? array_values($daily['wind_speed_10m_max']) : [];

        $out = [];
        for ($i = 0, $count = \count($times); $i < $count; ++$i) {
            $code = self::asInt($codes[$i] ?? null);
            $out[] = [
                'date' => $times[$i],
                'temp_min' => $tempMin[$i] ?? null,
                'temp_max' => $tempMax[$i] ?? null,
                'weather_code' => $code,
                'condition' => self::describeWeatherCode($code),
                'precipitation_sum' => $precip[$i] ?? null,
                'wind_speed_max' => $wind[$i] ?? null,
            ];
        }

        return $out;
    }

    private static function asInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function describeWeatherCode(int $code): string
    {
        return match ($code) {
            0 => 'Clear sky',
            1 => 'Mainly clear',
            2 => 'Partly cloudy',
            3 => 'Overcast',
            45 => 'Fog',
            48 => 'Depositing rime fog',
            51 => 'Light drizzle',
            53 => 'Moderate drizzle',
            55 => 'Dense drizzle',
            56 => 'Light freezing drizzle',
            57 => 'Dense freezing drizzle',
            61 => 'Slight rain',
            63 => 'Moderate rain',
            65 => 'Heavy rain',
            66 => 'Light freezing rain',
            67 => 'Heavy freezing rain',
            71 => 'Slight snow fall',
            73 => 'Moderate snow fall',
            75 => 'Heavy snow fall',
            77 => 'Snow grains',
            80 => 'Slight rain showers',
            81 => 'Moderate rain showers',
            82 => 'Violent rain showers',
            85 => 'Slight snow showers',
            86 => 'Heavy snow showers',
            95 => 'Thunderstorm',
            96 => 'Thunderstorm with slight hail',
            99 => 'Thunderstorm with heavy hail',
            default => 'Unknown',
        };
    }
}
