<?php

namespace Tests\Feature;

use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WeatherTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    /** What the station sees goes before what is forecast: a dry day is not drawn as rain. */
    public function test_the_nearest_station_is_believed_and_the_kecamatan_is_named(): void
    {
        Cache::flush();
        $this->travelTo('2026-12-30 02:20:00'); // 09:20 WIB
        $seen = fn (string $at, float $lat, float $lon, ?string $wx, ?string $cover, int $t) => ['icaoId' => 'X', 'name' => 'Surabaya/Juanda Intl, JI, ID', 'obsTime' => strtotime("{$at} UTC"), 'lat' => $lat, 'lon' => $lon, 'wxString' => $wx, 'cover' => $cover, 'temp' => $t];
        $reports = [$seen('2026-12-30 01:30', -7.38, 112.79, '-RA', 'BKN', 25), $seen('2026-12-30 02:00', -7.38, 112.79, null, 'FEW', 28), $seen('2026-12-30 02:10', -7.1, 112.5, '+TSRA', 'OVC', 24)];
        Http::fake(['aviationweather.gov/*' => function () use (&$reports) {
            return Http::response($reports);
        }, 'nominatim.openstreetmap.org/*' => Http::response(['address' => ['village' => 'Gedangan', 'municipality' => 'Gedangan', 'county' => 'Sidoarjo', 'state' => 'Jawa Timur']]), 'api.met.no/*' => Http::response('', 500)]);
        $this->actingAsRole('admin_gudang');
        $url = '/api/weather?lat=-7.391234&lon=112.734321';
        config(['stockwise.weather.office_km' => 1]);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => ['symbol' => 'fair_day', 'temperature' => 28, 'source' => 'Pengamatan stasiun Surabaya/Juanda Intl 09.00 WIB', 'place' => 'Kec. Gedangan, Sidoarjo']]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'nominatim') && $r['lat'] == -7.39 && $r['lon'] == 112.73); // about 1 km, never the exact spot
        $this->getJson($url)->assertOk();
        Http::assertSentCount(2);

        // near the office: the office's own place, not a guess of the device
        config(['stockwise.weather.office_km' => 25]);
        $this->getJson($url)->assertJsonPath('data.place', 'Rangkah Kidul, Sidoarjo');

        foreach (['-RA' => 'lightrain', '+SHRA' => 'heavyrain', 'TSRA' => 'rainandthunder', 'VCSH' => 'cloudy', 'TS' => 'cloudy', 'HZ' => 'cloudy', 'FG' => 'fog'] as $wx => $symbol) {
            Cache::flush();
            $reports = [$seen('2026-12-30 02:00', -7.38, 112.79, $wx, 'BKN', 27)];
            $this->assertSame($symbol, $this->getJson($url)->json('data.symbol'), $wx);
        }
    }

    public function test_it_gives_the_weather_now_for_a_rounded_place(): void
    {
        $this->getJson('/api/weather')->assertUnauthorized();
        Cache::flush();
        $hour = fn (int $h, string $symbol, float $t) => ['time' => now()->addHours($h)->startOfHour()->toIso8601ZuluString(),
            'data' => ['instant' => ['details' => ['air_temperature' => $t]], 'next_1_hours' => ['summary' => ['symbol_code' => $symbol]]]];
        Http::fake(['aviationweather.gov/*' => Http::response('', 204), 'nominatim.openstreetmap.org/*' => Http::response('', 500), 'api.met.no/*' => Http::response(['properties' => ['timeseries' => [$hour(-1, 'cloudy', 25), $hour(0, 'lightrain', 26.8), $hour(1, 'clearsky_day', 30)]]])]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather?lat=-6.20876&lon=106.84559')->assertOk()->assertExactJson(['data' => ['symbol' => 'lightrain', 'temperature' => 27, 'source' => 'Prakiraan MET Norway', 'place' => null]]);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'met.no') && $r['lat'] == -6.21 && $r['lon'] == 106.85);
        $this->getJson('/api/weather?lat=-6.21&lon=106.85')->assertOk(); // the same area: not asked again
        Http::assertSentCount(3);
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.place', 'Rangkah Kidul, Sidoarjo');
        $this->getJson('/api/weather?lat=999&lon=1')->assertStatus(422);
    }

    public function test_the_last_weather_stays_while_the_service_does_not_answer(): void
    {
        Cache::flush();
        $body = ['properties' => ['timeseries' => [['time' => now()->startOfHour()->toIso8601ZuluString(),
            'data' => ['instant' => ['details' => ['air_temperature' => 29]], 'next_1_hours' => ['summary' => ['symbol_code' => 'rain']]]]]]];
        Http::fake(['aviationweather.gov/*' => Http::response([]), 'api.met.no/*' => Http::sequence()->push($body)->push('', 503)->push('', 503)]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather')->assertJsonPath('data.symbol', 'rain');
        $this->travel(31)->minutes();
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.symbol', 'rain');
        Http::assertSentCount(4);
        $this->travel(4)->hours();
        $this->getJson('/api/weather')->assertOk()->assertExactJson(['data' => null]);
    }

    public function test_no_answer_is_no_error(): void
    {
        Cache::flush();
        Http::fake(['*' => Http::response('', 503)]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather')->assertOk()->assertExactJson(['data' => null]);
    }
}
