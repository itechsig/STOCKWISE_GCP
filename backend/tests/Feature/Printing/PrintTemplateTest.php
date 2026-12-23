<?php

namespace Tests\Feature\Printing;

use App\Models\Item;
use App\Models\Role;
use App\Models\Site;
use App\Models\StockTransfer;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Printing\PrintCatalog;
use App\Support\Printing\PrintLayout;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Desain Cetakan: designs made by the Super Admin, given to roles, used to print a document. */
class PrintTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private function user(string $role): User
    {
        $u = User::factory()->create(['is_active' => true]);
        $u->roles()->attach(Role::where('slug', $role)->value('id'));

        return $u;
    }

    private function transfer(int $lines = 3): StockTransfer
    {
        $this->artisan('stockwise:seed-uom');
        $site = Site::factory()->create();
        $a = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GA', 'name' => 'Gudang A']);
        $b = Warehouse::factory()->create(['site_id' => $site->id, 'code' => 'GB', 'name' => 'Gudang B']);
        $t = StockTransfer::create(['number' => 'TRF/XII/26/001', 'transfer_date' => '2026-12-18', 'from_warehouse_id' => $a->id, 'to_warehouse_id' => $b->id, 'status' => 'POSTED']);
        for ($i = 1; $i <= $lines; $i++) {
            $item = Item::factory()->create(['code' => "T.{$i}", 'description' => "BARANG <{$i}>", 'is_active' => true, 'unit_id' => Unit::firstWhere('code', 'PCS')->id]);
            $t->lines()->create(['item_id' => $item->id, 'qty' => $i * 1.5]);
        }

        return $t;
    }

    public function test_only_the_super_admin_manages_designs(): void
    {
        Sanctum::actingAs($this->user('direktur'));
        $this->getJson('/api/print-templates')->assertForbidden();
        $this->postJson('/api/print-templates', ['name' => 'X', 'doc_type' => 'PO', 'start' => 'standard'])->assertForbidden();

        Sanctum::actingAs($this->user('super_admin'));
        $id = $this->postJson('/api/print-templates', ['name' => 'PO A4', 'doc_type' => 'PO', 'start' => 'standard'])->assertCreated()
            ->assertJsonPath('data.is_default', true)->json('data.id');
        $second = $this->postJson('/api/print-templates', ['name' => 'PO A5', 'doc_type' => 'PO', 'start' => 'blank', 'size' => 'A5', 'orientation' => 'landscape'])
            ->assertCreated()->assertJsonPath('data.is_default', false)->assertJsonPath('data.paper', 'A5 landscape')->json('data.id');
        // one default per type
        $this->putJson("/api/print-templates/{$second}", ['is_default' => true])->assertOk()->assertJsonPath('data.is_default', true);
        $this->getJson("/api/print-templates/{$id}")->assertJsonPath('data.is_default', false);
        $this->getJson('/api/print-templates/catalog')->assertOk()->assertJsonCount(count(PrintCatalog::types()), 'data.types');
    }

    public function test_a_layout_is_checked_when_saved(): void
    {
        Sanctum::actingAs($this->user('super_admin'));
        $id = $this->postJson('/api/print-templates', ['name' => 'T', 'doc_type' => 'TRANSFER', 'start' => 'blank'])->json('data.id');
        $table = ['type' => 'table', 'x' => 10, 'y' => 40, 'w' => 190, 'h' => 50, 'rowHeight' => 6, 'headerHeight' => 7, 'columns' => [['field' => 'item_code', 'header' => 'Kode', 'w' => 20], ['field' => 'nope', 'header' => 'X', 'w' => 5]]];
        $layout = ['page' => ['size' => 'CUSTOM', 'width' => 200, 'height' => 140], 'elements' => [
            ['type' => 'text', 'x' => 10, 'y' => 10, 'w' => 80, 'h' => 6, 'text' => 'No {{number}}', 'size' => 999, 'color' => 'red; background:url(x)'],
            ['type' => 'script', 'x' => 1, 'y' => 1],
            $table,
        ]];
        $saved = $this->putJson("/api/print-templates/{$id}", ['layout' => $layout])->assertOk()->json('data.layout');
        $this->assertSame(['CUSTOM', 200.0, 140.0], [$saved['page']['size'], (float) $saved['page']['width'], (float) $saved['page']['height']]);
        $this->assertCount(2, $saved['elements']);                       // the unknown element dropped
        $this->assertSame(72.0, (float) $saved['elements'][0]['size']);   // size kept in range
        $this->assertSame('#111111', $saved['elements'][0]['color']);     // no CSS from a colour
        $this->assertSame(['item_code'], array_column($saved['elements'][1]['columns'], 'field')); // unknown column dropped

        $two = $layout;
        $two['elements'][] = $table;
        $this->putJson("/api/print-templates/{$id}", ['layout' => $two])->assertUnprocessable();
        $svg = $layout;
        $svg['elements'][] = ['type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'src' => 'data:image/svg+xml;base64,PHN2Zz4='];
        $this->putJson("/api/print-templates/{$id}", ['layout' => $svg])->assertUnprocessable();
    }

    public function test_a_document_prints_with_a_design_on_as_many_pages_as_its_rows_need(): void
    {
        $t = $this->transfer(5);
        $admin = $this->user('super_admin');
        Sanctum::actingAs($admin);
        $id = $this->postJson('/api/print-templates', ['name' => 'Transfer', 'doc_type' => 'TRANSFER', 'start' => 'blank'])->json('data.id');
        $layout = PrintLayout::blank();
        $layout['elements'] = [
            ['type' => 'text', 'x' => 10, 'y' => 10, 'w' => 100, 'h' => 6, 'text' => '{{number}} dari {{from_warehouse}} ke {{to_warehouse}} {{date}}'],
            ['type' => 'table', 'x' => 10, 'y' => 30, 'w' => 190, 'h' => 19, 'rowHeight' => 6, 'headerHeight' => 7, // 2 rows a page
                'columns' => [['field' => 'item_code', 'header' => 'Kode', 'w' => 20], ['field' => 'description', 'header' => 'Nama', 'w' => 60], ['field' => 'qty', 'header' => 'Kts', 'w' => 10, 'align' => 'right']]],
            ['type' => 'text', 'x' => 10, 'y' => 200, 'w' => 60, 'h' => 6, 'text' => 'TTD', 'show' => 'last'],
            ['type' => 'text', 'x' => 150, 'y' => 280, 'w' => 50, 'h' => 6, 'text' => 'Hal {{page}}/{{pages}}'],
        ];
        $this->putJson("/api/print-templates/{$id}", ['layout' => $layout])->assertOk();

        $html = $this->get("/api/print/TRANSFER/{$t->id}?template={$id}")->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'class="page"'));
        $this->assertStringContainsString('TRF/XII/26/001 dari Gudang A ke Gudang B 18/12/2026', $html);
        $this->assertStringContainsString('Hal 3/3', $html);
        $this->assertSame(1, substr_count($html, '>TTD<'));
        $this->assertStringContainsString('BARANG &lt;1&gt;', $html); // escaped
        $this->assertStringContainsString('>7,5<', $html);            // 5 × 1.5, Indonesian number

        // no design chosen: the default; none made: the standard one
        $this->get("/api/print/TRANSFER/{$t->id}")->assertOk();
        $this->getJson("/api/print/TRANSFER/{$t->id}/templates")->assertJsonPath('data.0.id', $id);
    }

    public function test_rows_made_by_the_designer_in_the_item_table_and_a_free_table(): void
    {
        $t = $this->transfer(3);
        Sanctum::actingAs($this->user('super_admin'));
        $id = $this->postJson('/api/print-templates', ['name' => 'Rows', 'doc_type' => 'TRANSFER', 'start' => 'blank'])->json('data.id');
        $layout = $this->getJson("/api/print-templates/{$id}")->json('data.layout');
        $cell = fn ($text, $span = 1, $align = 'left') => ['text' => $text, 'span' => $span, 'align' => $align];
        $layout['elements'] = [
            ['type' => 'table', 'x' => 10, 'y' => 30, 'w' => 190, 'h' => 31, 'rowHeight' => 6, 'headerHeight' => 7, // 4 rows a page
                'columns' => [['field' => 'item_code', 'header' => 'Kode', 'w' => 20], ['field' => 'description', 'header' => 'Nama', 'w' => 60], ['field' => 'qty', 'header' => 'Kts', 'w' => 10]],
                'extraRows' => [
                    ['bold' => true, 'cells' => [$cell('Jumlah baris', 2, 'right'), $cell('ignored'), $cell('{{line_count}}')]],
                    ['visibleIf' => 'line_count > 99', 'cells' => [$cell('HIDDEN')]],
                    ['cells' => [$cell('Catatan: {{number}}', 3)]],
                ]],
            ['type' => 'grid', 'x' => 10, 'y' => 200, 'w' => 120, 'h' => 20, 'cols' => [30, 90],
                'rows' => [['h' => 6, 'cells' => [$cell('Dari'), $cell('{{from_warehouse}}')]], ['h' => 6, 'visibleIf' => 'false', 'cells' => [$cell('NO')]],
                    ['h' => 6, 'fill' => '#eeeeee', 'cells' => [$cell('Nomor {{number}}', 5)]]]],
        ];
        $saved = $this->putJson("/api/print-templates/{$id}", ['layout' => $layout])->assertOk()->json('data.layout.elements');
        $this->assertSame(2, $saved[0]['extraRows'][0]['cells'][0]['span']);
        $this->assertSame(2, $saved[1]['rows'][2]['cells'][0]['span']); // kept inside the columns

        $html = $this->get("/api/print/TRANSFER/{$t->id}?template={$id}")->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="page"')); // 3 items + 2 rows > 4: the rows go on a second page
        $this->assertStringContainsString('colspan="2"', $html);
        $this->assertMatchesRegularExpression('/>Jumlah baris<\/td><td[^>]*>3</', $html);
        $this->assertStringNotContainsString('ignored', $html);
        $this->assertStringNotContainsString('HIDDEN', $html);
        $this->assertStringContainsString('Catatan: TRF/XII/26/001', $html);
        $this->assertStringContainsString('>Gudang A<', $html);
        $this->assertStringNotContainsString('>NO<', $html);

        $layout['elements'][1]['rows'][0]['cells'][1]['text'] = '{{ (( }}';
        $this->putJson("/api/print-templates/{$id}", ['layout' => $layout])->assertUnprocessable()->assertJsonPath('errors.layout.0', fn ($m) => str_contains($m, 'Tabel bebas #2 baris 1 kolom 2'));
    }

    public function test_roles_decide_who_prints_with_a_design(): void
    {
        $t = $this->transfer(1);
        Sanctum::actingAs($this->user('super_admin'));
        $id = $this->postJson('/api/print-templates', ['name' => 'Direksi', 'doc_type' => 'TRANSFER', 'start' => 'standard', 'roles' => ['direktur']])->json('data.id');

        $gudang = $this->user('admin_gudang');
        Sanctum::actingAs($gudang);
        $this->getJson("/api/print/TRANSFER/{$t->id}/templates")->assertOk()->assertJsonPath('data.0.id', 0); // only the standard one
        $this->get("/api/print/TRANSFER/{$t->id}?template={$id}")->assertForbidden();
        $this->get("/api/print/TRANSFER/{$t->id}")->assertOk();

        Sanctum::actingAs($this->user('direktur'));
        $this->getJson("/api/print/TRANSFER/{$t->id}/templates")->assertJsonPath('data.0.id', $id);

        // who cannot see the document cannot print it
        Sanctum::actingAs($this->user('karyawan'));
        $this->get("/api/print/TRANSFER/{$t->id}")->assertForbidden();
    }

    public function test_formulas_fields_of_related_records_and_formats(): void
    {
        $E = fn (string $x, array $s = []) => \App\Support\Printing\PrintExpression::evaluate($x, $s);
        $s = ['total' => 1250000, 'date' => '2026-12-18', 'status' => 'APPROVED', 'vendor' => ['name' => 'PT Maju', 'code' => 'V01'],
            'lines' => [['qty' => 2, 'price' => 10, 'item' => ['code' => 'A']], ['qty' => 3, 'price' => 5, 'item' => ['code' => 'B']]]];
        $this->assertSame('Satu juta dua ratus lima puluh ribu rupiah', $E('total | terbilang', $s));
        $this->assertSame('18 Desember 2026', $E('date | date("d F Y")', $s));
        $this->assertEquals(5, $E('sum(lines.qty)', $s));
        $this->assertSame('A/B', $E('join(lines.item.code, "/")', $s));
        $this->assertSame('SAH', $E('status == "approved" ? "SAH" : "DRAFT"', $s));
        $this->assertSame('PT Maju (V01)', $E('concat(vendor.name, " (", vendor.code, ")")', $s));
        $this->assertSame('XII', $E('roman(month(date))', $s));
        $this->assertTrue($E('sum(lines.qty) * 2 > 9 and not empty(vendor)', $s));
        $this->assertSame('-', $E('notes | default("-")', $s));
        $this->expectException(\App\Support\Printing\ExpressionError::class);
        \App\Support\Printing\PrintExpression::check('sum(lines.qty');
    }

    public function test_a_design_reads_related_records_columns_and_formulas_in_the_table(): void
    {
        $t = $this->transfer(3);
        Sanctum::actingAs($this->user('super_admin'));
        $id = $this->postJson('/api/print-templates', ['name' => 'T', 'doc_type' => 'TRANSFER', 'start' => 'blank'])->json('data.id');
        $layout = PrintLayout::blank();
        $layout['elements'] = [
            ['type' => 'text', 'x' => 10, 'y' => 10, 'w' => 150, 'h' => 6, 'text' => '{{from_wh.code}} → {{upper(to_wh.name)}} · {{count(lines)}} baris'],
            ['type' => 'text', 'x' => 10, 'y' => 20, 'w' => 150, 'h' => 6, 'text' => 'HIDDEN', 'visibleIf' => 'status == "REVERSED"'],
            ['type' => 'barcode', 'x' => 150, 'y' => 10, 'w' => 30, 'h' => 30, 'kind' => 'qr', 'value' => '{{number}}'],
            ['type' => 'barcode', 'x' => 100, 'y' => 40, 'w' => 60, 'h' => 12, 'kind' => 'code128', 'value' => '{{number}}', 'showText' => true],
            ['type' => 'table', 'x' => 10, 'y' => 60, 'w' => 190, 'h' => 100, 'rowHeight' => 6, 'headerHeight' => 7, 'sortBy' => 'qty', 'sortDir' => 'desc', 'rowFilter' => 'qty > 2',
                'columns' => [
                    ['field' => 'no', 'header' => 'No', 'w' => 8],
                    ['field' => 'item.code', 'header' => 'Kode', 'w' => 20, 'footer' => 'Total'],
                    ['expr' => '{{item.name}} / {{item.unit}}', 'header' => 'Barang', 'w' => 60],
                    ['field' => 'qty', 'header' => 'Kts', 'w' => 10, 'footer' => '{{sum(lines.qty)}}'],
                ]],
        ];
        $this->putJson("/api/print-templates/{$id}", ['layout' => $layout])->assertOk();
        $html = $this->get("/api/print/TRANSFER/{$t->id}?template={$id}")->assertOk()->getContent();

        $this->assertStringContainsString('GA → GUDANG B · 3 baris', $html);
        $this->assertStringNotContainsString('HIDDEN', $html);
        $this->assertSame(2, substr_count($html, '<svg'));
        $this->assertStringContainsString('>TRF/XII/26/001<', $html);       // the code 128 text
        $this->assertStringContainsString('BARANG &lt;3&gt; / PCS', $html);  // a formula column with the item's master record
        $this->assertStringNotContainsString('BARANG &lt;1&gt;', $html);     // 1.5 filtered out
        $this->assertLessThan(strpos($html, 'BARANG &lt;2&gt;'), strpos($html, 'BARANG &lt;3&gt;')); // 4.5 before 3
        $this->assertStringContainsString('>9<', $html);                    // the total row: 1.5 + 3 + 4.5

        // a formula that does not parse is refused with where it is
        $bad = $layout;
        $bad['elements'][0]['text'] = '{{sum(lines.qty}}';
        $this->putJson("/api/print-templates/{$id}", ['layout' => $bad])->assertUnprocessable()->assertJsonFragment(['Teks #1: Kurang ")" di akhir']);
    }

    public function test_money_is_gone_for_who_sees_no_prices_even_through_a_formula(): void
    {
        $this->assertSame('1.250.000,00', \App\Support\Printing\TemplateRenderer::format(1250000, 'money'));
        $this->assertSame('1.250.000,50', \App\Support\Printing\TemplateRenderer::format(1250000.5, 'money'));
        $gudang = $this->user('admin_gudang');
        $scope = \App\Http\Controllers\Api\PrintTemplateController::scope($gudang, 'RI', ['header' => ['number' => 'RI/1', 'total' => 500000], 'lines' => [['no' => 1, 'price' => 1000, 'amount' => 5000, 'qty' => 5]]]);
        $this->assertNull($scope['total']);
        $this->assertEquals(0, \App\Support\Printing\PrintExpression::evaluate('sum(lines.amount) + sum(lines.price)', $scope));
        $this->assertEquals(5, \App\Support\Printing\PrintExpression::evaluate('sum(lines.qty)', $scope));
        foreach (array_keys(PrintCatalog::types()) as $type) {
            $this->assertNotEmpty(PrintLayout::standard($type)['elements']);
        }
    }
}
