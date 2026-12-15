<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\Workshop;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Master Workshop: listed, added and edited here; one in use is deactivated, never deleted. */
class WorkshopMasterTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    public function test_add_edit_search_and_filter(): void
    {
        $this->actingAsRole('super_admin');
        $made = $this->postJson('/api/workshops', ['name' => '  Workshop   SIG Cilegon ', 'is_internal' => true, 'site' => '  Cilegon   Banten '])
            ->assertCreated()->json('data');
        $this->assertSame('Workshop SIG Cilegon', $made['name']);
        $this->postJson('/api/workshops', ['name' => 'Workshop SIG Cilegon'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/workshops', ['name' => 'Bengkel Maju', 'is_internal' => false])->assertCreated();
        $this->postJson('/api/workshops', ['name' => 'Bengkel X', 'site' => str_repeat('x', 151)])->assertStatus(422)->assertJsonValidationErrors('site');

        $this->getJson('/api/workshops?search=cilegon')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site', 'Cilegon Banten')->assertJsonPath('data.0.used', 0);
        $this->getJson('/api/workshops?is_internal=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Bengkel Maju');

        $this->putJson("/api/workshops/{$made['id']}", ['name' => 'Workshop SIG Merak', 'is_active' => false])->assertOk();
        $this->getJson('/api/workshops?is_active=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Workshop SIG Merak');
    }

    public function test_one_in_use_is_kept_and_an_unused_one_can_be_deleted(): void
    {
        $this->actingAsRole('super_admin');
        $used = Workshop::create(['name' => 'Dipakai', 'is_active' => true]);
        $free = Workshop::create(['name' => 'Belum dipakai', 'is_active' => true]);
        DB::table('maintenance_order_subs')->insert($this->maintenanceSub($used->id));

        $rows = collect($this->getJson('/api/workshops')->json('data'))->keyBy('name');
        $this->assertSame([1, 0], [$rows['Dipakai']['used'], $rows['Belum dipakai']['used']]);
        $this->deleteJson("/api/workshops/{$used->id}")->assertStatus(409);
        $this->assertNotNull(Workshop::find($used->id));
        $this->deleteJson("/api/workshops/{$free->id}")->assertOk();
        $this->assertNull(Workshop::find($free->id));
    }

    public function test_only_who_manages_changes_and_who_views_reads(): void
    {
        $w = Workshop::create(['name' => 'SIG', 'is_internal' => true, 'is_active' => true]);
        $this->actingAsRole('admin_gudang'); // views workshops, does not manage them
        $this->getJson('/api/workshops')->assertOk()->assertJsonPath('data.0.name', 'SIG');
        $this->postJson('/api/workshops', ['name' => 'Baru'])->assertForbidden();
        $this->putJson("/api/workshops/{$w->id}", ['name' => 'Lain'])->assertForbidden();
        $this->deleteJson("/api/workshops/{$w->id}")->assertForbidden();

        $this->actingAsRole('karyawan');
        $this->getJson('/api/workshops')->assertForbidden();
    }

    private function maintenanceSub(int $workshopId): array
    {
        $order = DB::table('maintenance_orders')->insertGetId([
            'number' => 'SPK-1', 'report_date' => now()->toDateString(), 'site_id' => Site::factory()->create()->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['maintenance_order_id' => $order, 'sub_no' => '1', 'workshop_id' => $workshopId, 'created_at' => now(), 'updated_at' => now()];
    }
}
