<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * GET /api/weather?lat=&lon= — the weather now, for the App Launcher. First what is really seen: the last report of the
 * nearest airport's weather station (aviationweather.gov) within 30 km; a forecast says "rain" on many a dry day. Only
 * where there is no station: the forecast (MET Norway). The place is named to its kecamatan (OpenStreetMap).
 * A device's place is rounded to about 1 km before it leaves this server, and nothing about the user is sent. Without a
 * place, or near it: the office (config stockwise.weather). Asked once per place per 10 minutes. When nobody answers: the last weather
 * of up to 3 hours ago (else null), asked again after a minute.
 */
class WeatherController extends Controller
{
    private const STATION_KM = 30;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['lat' => ['nullable', 'required_with:lon', 'numeric', 'between:-90,90'], 'lon' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180']]);
        $office = config('stockwise.weather');
        // near the office it is the office's place: a device only guesses where it is, often a kecamatan further
        $own = isset($data['lat'], $data['lon']) && $this->km($data['lat'], $data['lon'], $office['lat'], $office['lon']) > $office['office_km'];
        $lat = round((float) ($own ? $data['lat'] : $office['lat']), 2);
        $lon = round((float) ($own ? $data['lon'] : $office['lon']), 2);

        $key = "weather:2:{$lat}:{$lon}";
        $now = Cache::get($key);
        if ($now === null) {
            $now = rescue(fn () => $this->seen($lat, $lon), null, false) ?? rescue(fn () => $this->forecast($lat, $lon), null, false) ?? [];
            if ($now) {
                Cache::put("{$key}:last", $now, now()->addHours(3));
            }
            $answered = (bool) $now;
            $now = $now ?: Cache::get("{$key}:last", []);
            Cache::put($key, $now, $answered ? now()->addMinutes(10) : now()->addMinute());
        }

        return response()->json(['data' => $now ? $now + ['place' => $own ? $this->place($lat, $lon) : $office['place']] : null]);
    }

    /** @return array{symbol:string, temperature:int, source:string}|null what the nearest station reported in the last hour and a half */
    private function seen(float $lat, float $lon): ?array
    {
        $d = 0.3;
        $reports = $this->http()->get('https://aviationweather.gov/api/data/metar', ['bbox' => implode(',', [$lat - $d, $lon - $d, $lat + $d, $lon + $d]), 'format' => 'json', 'hours' => 2])->throw()->json() ?? [];
        $report = collect($reports)->filter(fn ($r) => isset($r['temp'], $r['obsTime']) && $r['obsTime'] >= now()->subMinutes(90)->timestamp && $this->km($lat, $lon, $r['lat'], $r['lon']) <= self::STATION_KM)
            ->sortBy([fn ($a, $b) => $this->km($lat, $lon, $a['lat'], $a['lon']) <=> $this->km($lat, $lon, $b['lat'], $b['lon']), fn ($a, $b) => $b['obsTime'] <=> $a['obsTime']])->first();
        if (! $report) {
            return null;
        }
        $at = now()->setTimestamp($report['obsTime'])->timezone('Asia/Jakarta')->format('H.i');

        return ['symbol' => $this->symbol((string) ($report['wxString'] ?? ''), (string) ($report['cover'] ?? ''), $lon), 'temperature' => (int) round($report['temp']),
            'source' => 'Pengamatan stasiun '.Str::before($report['name'] ?? $report['icaoId'], ',')." {$at} WIB"];
    }

    /** A station's words ("-TSRA", "FEW") as the symbol the launcher draws. Rain "in the vicinity" (VC) is not rain here. */
    private function symbol(string $weather, string $cover, float $lon): string
    {
        foreach (preg_split('/\s+/', $weather, -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (! str_starts_with($w, 'VC') && preg_match('/RA|DZ/', $w)) {
                $rain = (str_starts_with($w, '-') ? 'light' : (str_starts_with($w, '+') ? 'heavy' : '')).'rain';

                return str_contains($w, 'TS') ? "{$rain}andthunder" : $rain;
            }
        }
        if (preg_match('/(^|\s)(FG|FZFG)(\s|$)/', $weather)) {
            return 'fog';
        }
        $hour = fmod(now()->utc()->hour + now()->minute / 60 + $lon / 15 + 24, 24); // by the sun
        $part = $hour >= 5.5 && $hour < 18 ? 'day' : 'night';

        return match ($cover) {
            'BKN', 'OVC', 'OVX' => 'cloudy', 'SCT' => "partlycloudy_{$part}", 'FEW' => "fair_{$part}", default => str_contains($weather, 'TS') ? 'cloudy' : "clearsky_{$part}"
        };
    }

    /** @return array{symbol:string, temperature:int, source:string}|null */
    private function forecast(float $lat, float $lon): ?array
    {
        $series = $this->http()->get('https://api.met.no/weatherapi/locationforecast/2.0/compact', ['lat' => $lat, 'lon' => $lon])->throw()->json('properties.timeseries') ?? [];
        // the hour running now: the last one that has begun
        $hour = collect($series)->filter(fn ($t) => strtotime($t['time']) <= now()->timestamp)->last() ?? ($series[0] ?? null);
        $symbol = data_get($hour, 'data.next_1_hours.summary.symbol_code');
        $temperature = data_get($hour, 'data.instant.details.air_temperature');

        return $symbol && $temperature !== null ? ['symbol' => (string) $symbol, 'temperature' => (int) round($temperature), 'source' => 'Prakiraan MET Norway'] : null;
    }

    /** "Kec. Gedangan, Sidoarjo"; null when it cannot be told */
    private function place(float $lat, float $lon): ?string
    {
        $key = "weather:place:{$lat}:{$lon}";
        if (($known = Cache::get($key)) !== null) {
            return $known ?: null;
        }
        $a = rescue(fn () => $this->http()->get('https://nominatim.openstreetmap.org/reverse', ['format' => 'jsonv2', 'lat' => $lat, 'lon' => $lon, 'zoom' => 14, 'accept-language' => 'id'])->throw()->json('address'), null, false);
        $district = $a['municipality'] ?? $a['city_district'] ?? $a['town'] ?? null;
        $city = $a['city'] ?? $a['county'] ?? $a['state'] ?? null;
        $place = implode(', ', array_filter([$district ? "Kec. {$district}" : null, $city]));
        Cache::put($key, $place, $a === null ? now()->addMinutes(10) : now()->addDays(30));

        return $place ?: null;
    }

    private function km(float $lat, float $lon, float $lat2, float $lon2): float
    {
        return 111.2 * hypot($lat - $lat2, ($lon - $lon2) * cos(deg2rad($lat)));
    }

    /** a PHP without its own list of certificate authorities (the office PC) is given one; always verified */
    private function http(): PendingRequest
    {
        return Http::withUserAgent('inventory-app/1.0')->withOptions(['verify' => config('stockwise.ca_bundle') ?: true])->connectTimeout(3)->timeout(6);
    }
}
