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

    public function test_it_gives_the_weather_now_for_a_rounded_place(): void
    {
        $this->getJson('/api/weather')->assertUnauthorized();
        Cache::flush();
        $hour = fn (int $h, string $symbol, float $t) => ['time' => now()->addHours($h)->startOfHour()->toIso8601ZuluString(),
            'data' => ['instant' => ['details' => ['air_temperature' => $t]], 'next_1_hours' => ['summary' => ['symbol_code' => $symbol]]]];
        Http::fake(['api.met.no/*' => Http::response(['properties' => ['timeseries' => [$hour(-1, 'cloudy', 25), $hour(0, 'lightrain', 26.8), $hour(1, 'clearsky_day', 30)]]])]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather?lat=-6.20876&lon=106.84559')->assertOk()->assertExactJson(['data' => ['symbol' => 'lightrain', 'temperature' => 27, 'place' => null]]);
        Http::assertSent(fn ($r) => $r['lat'] == -6.2 && $r['lon'] == 106.8);
        $this->getJson('/api/weather?lat=-6.21&lon=106.81')->assertOk(); // the same area: not asked again
        Http::assertSentCount(1);
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.place', 'Sidoarjo');
        $this->getJson('/api/weather?lat=999&lon=1')->assertStatus(422);
    }

    public function test_the_last_weather_stays_while_the_service_does_not_answer(): void
    {
        Cache::flush();
        $body = ['properties' => ['timeseries' => [['time' => now()->startOfHour()->toIso8601ZuluString(),
            'data' => ['instant' => ['details' => ['air_temperature' => 29]], 'next_1_hours' => ['summary' => ['symbol_code' => 'rain']]]]]]];
        Http::fake(['api.met.no/*' => Http::sequence()->push($body)->push('', 503)->push('', 503)]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather')->assertJsonPath('data.symbol', 'rain');
        $this->travel(31)->minutes();
        $this->getJson('/api/weather')->assertOk()->assertJsonPath('data.symbol', 'rain');
        Http::assertSentCount(2);
        $this->travel(4)->hours();
        $this->getJson('/api/weather')->assertOk()->assertExactJson(['data' => null]);
    }

    public function test_no_answer_is_no_error(): void
    {
        Cache::flush();
        Http::fake(['api.met.no/*' => Http::response('', 503)]);
        $this->actingAsRole('admin_gudang');
        $this->getJson('/api/weather')->assertOk()->assertExactJson(['data' => null]);
    }
}
