<?php

namespace Tests\Feature\Integration;

use App\Models\Integration\Integration;
use App\Models\Item;
use App\Models\Unit;
use App\Models\User;
use App\Services\Integration\IntegrationEvents;
use App\Services\Integration\UrlGuard;
use App\Support\SchemaCache;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        SchemaCache::forget();
        Cache::flush();
        $this->seed(RbacSeeder::class);
        config(['integration.require_https' => false, 'integration.internal_networks' => []]);
        // no name lookups in tests: *.internal is the office, the rest is the internet
        UrlGuard::$resolver = fn (string $host) => in_array($host, ['localhost', '2130706433'], true) ? ['127.0.0.1'] : (str_ends_with($host, '.internal') ? ['10.0.0.5'] : ['93.184.216.34']);
        IntegrationEvents::forget();
        $this->admin = $this->actingAsRole('super_admin');
    }

    protected function tearDown(): void
    {
        UrlGuard::$resolver = null;
        SchemaCache::forget(); // a test may have taken columns away
        (fn () => static::$guardableColumns = [])->bindTo(null, \Illuminate\Database\Eloquent\Model::class)(); // Eloquent remembers them too
        IntegrationEvents::forget();
        parent::tearDown();
    }

    protected function integration(array $scopes = [], array $more = []): Integration
    {
        $id = $this->postJson('/api/integrations', $more + ['name' => 'ERP '.uniqid(), 'base_url' => 'https://erp.example.com/api'])->assertCreated()->json('data.id');
        $this->putJson("/api/integrations/{$id}/access", ['scopes' => $scopes, 'ip_rules' => []])->assertOk();
        $this->postJson("/api/integrations/{$id}/status", ['status' => 'ACTIVE'])->assertOk();

        return Integration::findOrFail($id);
    }

    protected function key(Integration $i, array $data = []): string
    {
        return $this->postJson("/api/integrations/{$i->id}/keys", $data + ['name' => 'main'])->assertCreated()->json('plain_key');
    }

    /** a call from outside: no login, only the key */
    protected function call_(string $method, string $path, string $key, array $body = [], array $headers = [])
    {
        Auth::forgetGuards();
        $r = $this->withHeaders([])->json($method, "/api/v1{$path}", $body, ['Authorization' => "Bearer {$key}"] + $headers);
        Auth::forgetGuards();
        $this->actingAs($this->admin, 'sanctum');

        return $r;
    }

    protected function item(string $code, string $name = 'BOLT'): Item
    {
        $unit = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'PCS']);

        return Item::create(['code' => $code, 'description' => $name, 'unit_id' => $unit->id, 'is_active' => true]);
    }
}
