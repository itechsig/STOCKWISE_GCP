<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * GET /api/weather?lat=&lon= — the weather now, for the App Launcher's icon (MET Norway, free with credit).
 * The place is rounded to about 11 km before it leaves this server, and nothing about the user is sent. Without a place: the
 * office (config stockwise.weather). One question per place per half hour. When the service does not answer: the last weather of up to 3 hours ago (else null), asked again after a minute.
 */
class WeatherController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['lat' => ['nullable', 'required_with:lon', 'numeric', 'between:-90,90'], 'lon' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180']]);
        $office = config('stockwise.weather');
        $own = isset($data['lat'], $data['lon']);
        $lat = round((float) ($own ? $data['lat'] : $office['lat']), 1);
        $lon = round((float) ($own ? $data['lon'] : $office['lon']), 1);

        $key = "weather:{$lat}:{$lon}";
        $now = Cache::get($key);
        if ($now === null) {
            $now = rescue(fn () => $this->ask($lat, $lon), null, false) ?? [];
            if ($now) {
                Cache::put("{$key}:last", $now, now()->addHours(3));
            }
            $answered = (bool) $now;
            $now = $now ?: Cache::get("{$key}:last", []);
            Cache::put($key, $now, $answered ? now()->addMinutes(30) : now()->addMinute());
        }

        return response()->json(['data' => $now ? $now + ['place' => $own ? null : $office['place']] : null]);
    }

    /** @return array{symbol:string, temperature:int}|null */
    private function ask(float $lat, float $lon): ?array
    {
        // a PHP without its own list of certificate authorities (the office PC) is given one; always verified
        $series = Http::withUserAgent('inventory-app/1.0')->withOptions(['verify' => config('stockwise.ca_bundle') ?: true])->connectTimeout(3)->timeout(6)
            ->get('https://api.met.no/weatherapi/locationforecast/2.0/compact', ['lat' => $lat, 'lon' => $lon])->throw()->json('properties.timeseries') ?? [];
        // the hour running now: the last one that has begun
        $hour = collect($series)->filter(fn ($t) => strtotime($t['time']) <= now()->timestamp)->last() ?? ($series[0] ?? null);
        $symbol = data_get($hour, 'data.next_1_hours.summary.symbol_code');
        $temperature = data_get($hour, 'data.instant.details.air_temperature');

        return $symbol && $temperature !== null ? ['symbol' => (string) $symbol, 'temperature' => (int) round($temperature)] : null;
    }
}
