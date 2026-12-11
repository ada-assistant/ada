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

namespace App\Tests\Tool\Weather;

use App\Tool\Weather\WeatherTool;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class WeatherToolTest extends TestCase
{
    /**
     * @param array<string, mixed> $payload
     */
    private function stubResponse(array $payload, int $statusCode = 200): ResponseInterface
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('toArray')->willReturn($payload);
        $response->method('getStatusCode')->willReturn($statusCode);

        return $response;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function geoResult(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Grenoble',
            'latitude' => 45.17869,
            'longitude' => 5.71479,
            'country' => 'France',
            'timezone' => 'Europe/Paris',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function forecastPayload(): array
    {
        return [
            'timezone' => 'Europe/Paris',
            'current_units' => [
                'temperature_2m' => '°C',
                'wind_speed_10m' => 'km/h',
                'precipitation' => 'mm',
                'relative_humidity_2m' => '%',
            ],
            'current' => [
                'time' => '2026-07-02T12:00',
                'temperature_2m' => 28.5,
                'apparent_temperature' => 29.1,
                'relative_humidity_2m' => 45,
                'wind_speed_10m' => 12.3,
                'wind_direction_10m' => 180,
                'weather_code' => 2,
                'precipitation' => 0.0,
                'is_day' => 1,
            ],
            'daily' => [
                'time' => ['2026-07-02', '2026-07-03', '2026-07-04'],
                'temperature_2m_max' => [30.1, 31.2, 29.8],
                'temperature_2m_min' => [18.2, 19.0, 17.5],
                'weather_code' => [2, 3, 61],
                'precipitation_sum' => [0.0, 0.0, 5.2],
                'wind_speed_10m_max' => [15.0, 18.0, 22.0],
            ],
        ];
    }

    /**
     * Builds a client that records every request and, for the geocoding endpoint, answers
     * according to the `name` query parameter via $geoResponses (keyed by exact candidate string,
     * missing keys answer an empty result set). Every other endpoint gets the forecast payload.
     *
     * @param list<array{method: string, url: string, options: array<string, mixed>}> $calls
     * @param array<string, ResponseInterface>                                        $geoResponses
     */
    private function recordingClient(array &$calls, array $geoResponses = []): HttpClientInterface
    {
        $forecast = $this->stubResponse($this->forecastPayload());

        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturnCallback(
            function (string $method, string $url, array $options = []) use (&$calls, $geoResponses, $forecast): ResponseInterface {
                $calls[] = ['method' => $method, 'url' => $url, 'options' => $options];

                if (!str_contains($url, 'geocoding')) {
                    return $forecast;
                }

                $name = $options['query']['name'] ?? '';

                return $geoResponses[$name] ?? $this->stubResponse(['results' => []]);
            }
        );

        return $client;
    }

    // --- Happy path ---

    public function testReturnsCurrentConditionsAndDailyForecast(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        $result = ($tool)(location: 'Grenoble');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);

        self::assertSame('open-meteo', $data['provider']);

        self::assertSame('Grenoble', $data['location']['name']);
        self::assertSame('France', $data['location']['country']);
        self::assertSame('Europe/Paris', $data['location']['timezone']);

        self::assertSame(28.5, $data['current']['temperature']);
        self::assertSame('Partly cloudy', $data['current']['condition']);
        self::assertTrue($data['current']['is_day']);
        self::assertSame('°C', $data['units']['temperature']);

        self::assertCount(3, $data['daily']);
        self::assertSame('2026-07-04', $data['daily'][2]['date']);
        self::assertSame('Slight rain', $data['daily'][2]['condition']);
        self::assertSame(5.2, $data['daily'][2]['precipitation_sum']);
    }

    public function testCallsGeocodingThenForecastEndpoints(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble', days: 3);

        self::assertCount(2, $calls);

        self::assertSame('GET', $calls[0]['method']);
        self::assertStringContainsString('geocoding-api.open-meteo.com', $calls[0]['url']);
        self::assertSame('Grenoble', $calls[0]['options']['query']['name']);
        self::assertSame(10, $calls[0]['options']['query']['count']);
        self::assertSame(10, $calls[0]['options']['timeout']);
        self::assertSame(20, $calls[0]['options']['max_duration']);

        self::assertSame('GET', $calls[1]['method']);
        self::assertSame('https://api.open-meteo.com/v1/forecast', $calls[1]['url']);
        self::assertSame(45.17869, $calls[1]['options']['query']['latitude']);
        self::assertSame(5.71479, $calls[1]['options']['query']['longitude']);
        self::assertSame(3, $calls[1]['options']['query']['forecast_days']);
        self::assertSame('Europe/Paris', $calls[1]['options']['query']['timezone']);
        self::assertSame(10, $calls[1]['options']['timeout']);
        self::assertSame(20, $calls[1]['options']['max_duration']);
    }

    public function testPassesFahrenheitUnit(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble', temperature_unit: 'fahrenheit');

        self::assertSame('fahrenheit', $calls[1]['options']['query']['temperature_unit']);
    }

    public function testDefaultsToCelsiusForUnknownUnit(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble', temperature_unit: 'kelvin');

        self::assertSame('celsius', $calls[1]['options']['query']['temperature_unit']);
    }

    public function testClampsDaysAboveMaximum(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble', days: 99);

        self::assertSame(7, $calls[1]['options']['query']['forecast_days']);
    }

    public function testClampsDaysBelowMinimum(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble', days: 0);

        self::assertSame(1, $calls[1]['options']['query']['forecast_days']);
    }

    public function testRecordsOpenMeteoSource(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [$this->geoResult()]]),
        ]));

        ($tool)(location: 'Grenoble');

        $sources = $tool->getSourceCollection()->all();
        self::assertCount(1, $sources);
        self::assertSame('Open-Meteo', $sources[0]->getName());
        self::assertStringContainsString('api.open-meteo.com/v1/forecast', $sources[0]->getReference());
    }

    // --- Postal code fallback ---

    public function testFallsBackToCleanedNameWhenRawQueryCarriesAParenthesizedPostalCode(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Montreuil' => $this->stubResponse(['results' => [$this->geoResult(['name' => 'Montreuil', 'postcodes' => ['93100']])]]),
        ]));

        $result = ($tool)(location: 'Montreuil (93100)');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame('Montreuil', $data['location']['name']);

        $geoCalls = array_values(array_filter($calls, static fn (array $c): bool => str_contains($c['url'], 'geocoding')));
        self::assertCount(2, $geoCalls);
        self::assertSame('Montreuil (93100)', $geoCalls[0]['options']['query']['name']);
        self::assertSame('Montreuil', $geoCalls[1]['options']['query']['name']);
    }

    public function testFallsBackToCleanedNameWhenRawQueryCarriesABareTrailingPostalCode(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Montreuil' => $this->stubResponse(['results' => [$this->geoResult(['name' => 'Montreuil', 'postcodes' => ['93100']])]]),
        ]));

        $result = ($tool)(location: 'Montreuil 93100');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame('Montreuil', $data['location']['name']);
    }

    public function testDisambiguatesSameNamedPlacesUsingThePostalCode(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Montreuil' => $this->stubResponse(['results' => [
                $this->geoResult(['name' => 'Montreuil-sur-Mer', 'latitude' => 50.46, 'longitude' => 1.76, 'postcodes' => ['62170']]),
                $this->geoResult(['name' => 'Montreuil', 'latitude' => 48.8638, 'longitude' => 2.4485, 'postcodes' => ['93100']]),
            ]]),
        ]));

        $result = ($tool)(location: 'Montreuil 93100');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame('Montreuil', $data['location']['name']);
        self::assertSame(48.8638, $data['location']['latitude']);
    }

    public function testMatchesAPostalCodeCarryingACedexSuffix(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Saint-Etienne' => $this->stubResponse(['results' => [
                $this->geoResult(['name' => 'Le Devoluy', 'latitude' => 44.7, 'longitude' => 5.9, 'postcodes' => ['05250']]),
                $this->geoResult(['name' => 'Saint-Etienne', 'latitude' => 45.43, 'longitude' => 4.39, 'postcodes' => ['42000', '42001 CEDEX 1']]),
            ]]),
        ]));

        $result = ($tool)(location: 'Saint-Etienne 42001');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame('Saint-Etienne', $data['location']['name']);
    }

    public function testUsesTheFirstResultWhenNoPostalCodeIsGiven(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Neuville' => $this->stubResponse(['results' => [
                $this->geoResult(['name' => 'Neuville-sur-Saone']),
                $this->geoResult(['name' => 'Neuville-de-Poitou']),
            ]]),
        ]));

        $result = ($tool)(location: 'Neuville');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame('Neuville-sur-Saone', $data['location']['name']);
    }

    public function testSkipsAResultMissingCoordinates(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['results' => [
                array_merge($this->geoResult(), ['latitude' => null, 'longitude' => null]),
                $this->geoResult(),
            ]]),
        ]));

        $result = ($tool)(location: 'Grenoble');

        /** @var array<string, mixed> $data */
        $data = json_decode($result, true);
        self::assertSame(45.17869, $data['location']['latitude']);
    }

    // --- Guards ---

    public function testThrowsWhenLocationNotFound(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No location found for "Atlantis". Retry with the plain city name only, without postal code or parentheses.');

        ($tool)(location: 'Atlantis');
    }

    public function testThrowsWhenLocationIsEmpty(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new WeatherTool($this->createStub(HttpClientInterface::class)))(location: '');
    }

    public function testThrowsWithTheReasonWhenGeocodingReturnsAnHttpError(): void
    {
        $calls = [];
        $tool = new WeatherTool($this->recordingClient($calls, [
            'Grenoble' => $this->stubResponse(['error' => true, 'reason' => 'Invalid value for parameter "name"'], 400),
        ]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Open-Meteo request failed (HTTP 400): Invalid value for parameter "name".');

        ($tool)(location: 'Grenoble');
    }

    public function testThrowsWithTheReasonWhenForecastReturnsAnHttpError(): void
    {
        $forecast = $this->stubResponse(['error' => true, 'reason' => 'Latitude must be in range of -90 to 90°.'], 400);

        $client = $this->createStub(HttpClientInterface::class);
        $client->method('request')->willReturnCallback(
            function (string $method, string $url) use ($forecast): ResponseInterface {
                if (str_contains($url, 'geocoding')) {
                    return $this->stubResponse(['results' => [$this->geoResult()]]);
                }

                return $forecast;
            }
        );

        $tool = new WeatherTool($client);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Open-Meteo request failed (HTTP 400): Latitude must be in range of -90 to 90°.');

        ($tool)(location: 'Grenoble');
    }
}
