<?php

namespace Tests\Feature\Printing;

use App\Models\DisassemblyOrder;
use App\Models\ImportantRequest;
use App\Models\Item;
use App\Models\ItemRequest;
use App\Models\MrpBom;
use App\Models\MrpProduction;
use App\Models\PpbDraft;
use App\Models\PriceListDraft;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Support\Printing\PrintCatalog;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Every document prints with the standard design, also those that had no print before 2027-01-02. */
class PrintEveryDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    /** @return array<string, array{0:int, 1:list<string>}> type => [id, what must be on the paper] */
    private function documents(User $u): array
    {
        $item = Item::factory()->create(['code' => 'PRT.001', 'description' => 'BAUT CETAK']);
        $line = ['item_id' => $item->id, 'kode_barang' => 'PRT.001', 'deskripsi_barang' => 'BAUT CETAK', 'qty' => 7, 'satuan' => 'PCS'];
        $req = ItemRequest::create(['number' => 'REQ/I/27/801', 'status' => 'MENUNGGU', 'request_date' => '2027-01-02', 'requester_id' => $u->id, 'requester_name' => 'BUDI CETAK']);
        $req->lines()->create($line);
        $draft = PpbDraft::create(['number' => 'RST/I/27/801', 'status' => 'DRAFT', 'source' => 'RESTOCK', 'created_by' => $u->id]);
        $draft->lines()->create($line);
        $pi = PriceListDraft::create(['number' => 'PI/I/27/801', 'status' => 'DONE', 'created_by' => $u->id]);
        foreach ([['PT MURAH', 1500, true], ['PT MAHAL', 2500, false]] as [$name, $price, $chosen]) {
            $v = Vendor::factory()->create(['name' => $name]);
            DB::table('price_list_draft_vendors')->insert(['price_list_draft_id' => $pi->id, 'vendor_id' => $v->id]);
            DB::table('price_list_draft_cells')->insert(['price_list_draft_id' => $pi->id, 'item_id' => $item->id, 'vendor_id' => $v->id, 'price' => $price, 'chosen' => $chosen]);
        }
        DB::table('price_list_draft_items')->insert(['price_list_draft_id' => $pi->id, 'item_id' => $item->id]);
        $product = Item::factory()->create(['code' => 'PRT.100', 'description' => 'PANEL CETAK']);
        $bom = MrpBom::create(['code' => 'BOM-PRT', 'item_id' => $product->id, 'revision' => 1, 'name' => 'PANEL', 'status' => 'ACTIVE', 'base_unit' => 'PCS', 'created_by' => $u->id]);
        $bom->lines()->create(['item_id' => $item->id, 'qty' => 4, 'base_unit' => 'PCS']);
        $head = ['mrp_bom_id' => $bom->id, 'bom_code' => 'BOM-PRT', 'bom_revision' => 1, 'item_id' => $product->id, 'product_code' => 'PRT.100', 'product_name' => 'PANEL CETAK', 'base_unit' => 'PCS',
            'planned_qty' => 2, 'status' => 'CONFIRMED', 'created_by' => $u->id, 'responsible_id' => $u->id];
        $part = ['item_id' => $item->id, 'product_code' => 'PRT.001', 'description' => 'BAUT CETAK', 'base_unit' => 'PCS', 'qty_per_unit' => 4];
        $mo = MrpProduction::create(['number' => 'MO/I/27/801'] + $head);
        $mo->components()->create($part + ['required_qty' => 8]);
        $dsa = DisassemblyOrder::create(['number' => 'DSA/I/27/801', 'source_warehouse_id' => Warehouse::factory()->create(['name' => 'GUDANG CETAK'])->id] + $head);
        $dsa->components()->create($part + ['planned_qty' => 8]);
        $ir = ImportantRequest::create(['number' => 'IMP/I/27/801', 'title' => 'CEK PANEL', 'description' => 'Periksa semua panel', 'status' => 'DITUGASKAN', 'created_by' => $u->id]);
        $ir->assignees()->create(['user_id' => $u->id, 'status' => 'DITUGASKAN']);

        return [
            'REQ' => [$req->id, ['PERMINTAAN BARANG', 'REQ/I/27/801', 'BUDI CETAK', 'BAUT CETAK', '>7<']],
            'PRDRAFT' => [$draft->id, ['RST/I/27/801', 'BAUT CETAK']],
            'PI' => [$pi->id, ['PI/I/27/801', 'PT MURAH', 'PT MAHAL', '1.500,00', 'Ya']],
            'MO' => [$mo->id, ['PERINTAH PRODUKSI', 'PANEL CETAK', 'BOM-PRT rev 1', '>8<']],
            'BOM' => [$bom->id, ['BILL OF MATERIALS', 'PANEL CETAK', 'BAUT CETAK', '>4<']],
            'DSA' => [$dsa->id, ['PERINTAH PEMBONGKARAN', 'GUDANG CETAK', 'BAUT CETAK']],
            'IR' => [$ir->id, ['CEK PANEL', 'Periksa semua panel', e($u->name)]],
        ];
    }

    public function test_the_documents_without_a_print_have_one_now(): void
    {
        $u = $this->actingAsRole('super_admin');
        foreach ($this->documents($u) as $type => [$id, $texts]) {
            $html = preg_replace('/>\s+|\s+</', '$0', $this->get("/api/print/{$type}/{$id}")->assertOk()->getContent());
            foreach ($texts as $t) {
                $this->assertStringContainsString($t, $html, "{$type}: {$t}");
            }
            $this->assertNotEmpty(PrintCatalog::samples($type), $type);
            $this->getJson("/api/print/{$type}/{$id}/templates")->assertOk()->assertJsonPath('data.0.name', 'Standar');
            $this->getJson("/api/print/{$type}/999999")->assertNotFound();
        }
    }

    public function test_a_print_shows_nothing_its_page_would_not(): void
    {
        $docs = $this->documents($this->actingAsRole('super_admin'));
        // an employee: not the Item Request or Important Request of somebody else, nor the purchase and production documents
        $this->actingAsRole('karyawan');
        foreach ($docs as $type => [$id]) {
            $this->getJson("/api/print/{$type}/{$id}")->assertForbidden();
            $this->getJson("/api/print/{$type}/{$id}/pdf")->assertForbidden();
        }
        // the warehouse never reads purchase prices, and may not open the Purchase Information at all
        $this->actingAsRole('admin_gudang');
        $this->getJson("/api/print/PI/{$docs['PI'][0]}")->assertForbidden();
        $this->getJson("/api/print/REQ/{$docs['REQ'][0]}")->assertOk();
    }
}
