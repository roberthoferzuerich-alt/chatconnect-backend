<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WeatherService
{
    public const LOCATIONS = [
        'rapperswil' => [
            'name' => 'Rapperswil-Jona',
            'lat' => 47.2266,
            'lon' => 8.8184,
        ],
        'uzwil' => [
            'name' => 'Uzwil',
            'lat' => 47.4368,
            'lon' => 9.1387,
        ],
    ];

    /**
     * Prüft, ob eine Nachricht Live-Wetterdaten für Rapperswil/Uzwil benötigt.
     */
    public static function shouldIncludeWeather(string $message): bool
    {
        $lower = mb_strtolower($message, 'UTF-8');
        $keywords = [
            'wetter', 'regen', 'sonne', 'schnee', 'kalt', 'warm', 'heiss', 'heiß',
            'draussen', 'draußen', 'indoor', 'outdoor', 'ausflug', 'freizeit',
            'unternehmen', 'wochenende', 'rapperswil', 'uzwil', 'obersee', 'zürichsee',
            'fürstenland', 'st. gallen', 'st gallen', 'packliste',
        ];

        foreach ($keywords as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Liefert einen kompakten deutschen Wetterbericht für den Prompt-Kontext.
     */
    public static function getSummaryForMessage(string $message): string
    {
        if (!self::shouldIncludeWeather($message)) {
            return '';
        }

        $lower = mb_strtolower($message, 'UTF-8');
        $hasRapperswil = str_contains($lower, 'rapperswil') || str_contains($lower, 'obersee') || str_contains($lower, 'zürichsee');
        $hasUzwil = str_contains($lower, 'uzwil') || str_contains($lower, 'fürstenland');

        $targets = [];
        if ($hasRapperswil) {
            $targets[] = 'rapperswil';
        }
        if ($hasUzwil) {
            $targets[] = 'uzwil';
        }
        if (empty($targets)) {
            $targets = ['rapperswil', 'uzwil'];
        }

        $blocks = [];
        foreach ($targets as $key) {
            $loc = self::LOCATIONS[$key];
            $forecast = self::fetchForecast($key, $loc['lat'], $loc['lon']);
            if ($forecast !== null) {
                $blocks[] = self::formatLocationForecast($loc['name'], $forecast);
            }
        }

        if (empty($blocks)) {
            return '';
        }

        return "\n\n- AKTUELLE LIVE-WETTERDATEN (Quelle: Open-Meteo, Zeitzone Europe/Zurich):\n"
            . implode("\n", $blocks)
            . "\nNutze diese Live-Wetterdaten aktiv, wenn du Freizeit-, Ausflugs- oder Packlisten-Vorschläge machst (Indoor vs. Outdoor passend empfehlen).";
    }

    /**
     * Ruft Open-Meteo ab und cached das Ergebnis für 30 Minuten.
     */
    protected static function fetchForecast(string $cacheKey, float $lat, float $lon): ?array
    {
        return Cache::remember("copilot_weather_{$cacheKey}", now()->addMinutes(30), function () use ($lat, $lon) {
            try {
                $resp = Http::withoutVerifying()
                    ->timeout(6)
                    ->get('https://api.open-meteo.com/v1/forecast', [
                        'latitude' => $lat,
                        'longitude' => $lon,
                        'current' => 'temperature_2m,precipitation,weather_code,wind_speed_10m',
                        'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
                        'timezone' => 'Europe/Zurich',
                        'forecast_days' => 4,
                    ]);

                if ($resp->successful()) {
                    return $resp->json();
                }
            } catch (\Throwable $e) {
                Log::warning('Open-Meteo Abruf fehlgeschlagen: ' . $e->getMessage());
            }

            return null;
        });
    }

    protected static function formatLocationForecast(string $name, array $data): string
    {
        $currentTemp = $data['current']['temperature_2m'] ?? null;
        $currentCode = (int) ($data['current']['weather_code'] ?? -1);
        $currentPrecip = $data['current']['precipitation'] ?? 0;

        $lines = [];
        $currentDesc = self::describeWeatherCode($currentCode);
        if ($currentTemp !== null) {
            $lines[] = "  * {$name} aktuell: {$currentTemp} °C, {$currentDesc}, Niederschlag {$currentPrecip} mm";
        } else {
            $lines[] = "  * {$name}:";
        }

        $dates = $data['daily']['time'] ?? [];
        $codes = $data['daily']['weather_code'] ?? [];
        $tMax = $data['daily']['temperature_2m_max'] ?? [];
        $tMin = $data['daily']['temperature_2m_min'] ?? [];
        $pProb = $data['daily']['precipitation_probability_max'] ?? [];

        $count = min(count($dates), 4);
        for ($i = 0; $i < $count; $i++) {
            $label = match ($i) {
                0 => 'Heute',
                1 => 'Morgen',
                default => $dates[$i],
            };
            $desc = self::describeWeatherCode((int) ($codes[$i] ?? -1));
            $min = $tMin[$i] ?? '?';
            $max = $tMax[$i] ?? '?';
            $prob = $pProb[$i] ?? '?';
            $lines[] = "    - {$label}: {$min}–{$max} °C, {$desc}, Regenwahrscheinlichkeit {$prob}%";
        }

        return implode("\n", $lines);
    }

    public static function describeWeatherCode(int $code): string
    {
        return match (true) {
            $code === 0 => 'klar / sonnig',
            $code === 1 => 'überwiegend klar',
            $code === 2 => 'teilweise bewölkt',
            $code === 3 => 'bedeckt',
            $code === 45 || $code === 48 => 'Nebel',
            $code >= 51 && $code <= 57 => 'Nieselregen',
            $code >= 61 && $code <= 67 => 'Regen',
            $code >= 71 && $code <= 77 => 'Schneefall',
            $code >= 80 && $code <= 82 => 'Regenschauer',
            $code >= 85 && $code <= 86 => 'Schneeschauer',
            $code >= 95 => 'Gewitter',
            default => 'wechselhaft',
        };
    }
}
