<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Employees from and to Excel: looked at first, saved whole or not at all, nobody mixed up with somebody else. */
class EmployeeExcelTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    protected $seeder = RbacSeeder::class;

    private const HEAD = ['NO', 'NAMA', 'DIVISI', 'PENDIDIKAN TERAKHIR', 'NO TELPON'];

    /** a list as the company keeps it: a title, an empty first column, the header on row 5 */
    private function file(array $rows, array $head = self::HEAD): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([[null, 'DAFTAR KARYAWAN'], [null, 'PT CONTOH'], [], [], [null, ...$head], [], ...array_map(fn ($r) => [null, ...$r], $rows)], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'emp').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'karyawan.xlsx', null, null, true);
    }

    private function send(array $rows, bool $preview = false, array $head = self::HEAD)
    {
        return $this->post('/api/employees/import', ['file' => $this->file($rows, $head)] + ($preview ? ['preview' => '1'] : []), ['Accept' => 'application/json']);
    }

    public function test_the_company_list_is_looked_at_then_saved_as_it_is(): void
    {
        $admin = $this->actingAsRole('super_admin');
        $gudang = Department::create(['name' => 'GUDANG']);
        Department::create(['name' => 'Driver']);
        // known by a first name, with an account and a phone; and a bare entry of the same name
        $rosa = Employee::create(['name' => 'Rosa', 'department_id' => $gudang->id, 'phone_wa' => '+62 812-0000-0001', 'position' => 'Staf', 'user_id' => $admin->id]);
        Employee::create(['name' => 'Rosa']);
        $bare = Employee::create(['name' => 'Tono', 'needs_review' => true]);
        $rows = [
            [1, 'ROSA INDAH', 'ADM. GUDANG', 'S1 MANAJEMEN', '0812-0000-0001'],
            [2, 'TONO', 'DRIVER', 'SMA', '0812-0000-0002'],
            [3, 'TONO WIJAYA', 'DRIVER', 'SMK', 81200000003], // typed as a number: Excel dropped the zero
            [4, 'JORDI', 'ADM. GUDANG', 'S1', '0812-0000-0004'],
            [5, 'JORGI', 'HELPER', 'SMA', '0812-0000-0004'], // two people, one number: two people
            [6, 'ESTI', 'ADM. GUDANG', 'S1', null],
        ];

        $p = $this->send($rows, true)->assertOk()->json('data');
        $this->assertSame(['UPDATE', 'UPDATE', 'NEW', 'NEW', 'NEW', 'NEW'], array_column($p['rows'], 'action'));
        $this->assertSame([$rosa->id, $bare->id], [$p['rows'][0]['id'], $p['rows'][1]['id']]);
        $this->assertSame(['ADM. GUDANG', 'HELPER'], $p['new_departments']);
        $this->assertSame(['0812-0000-0004 is the number of JORDI and JORGI.'], $p['warnings']);
        $this->assertSame([3, 2], [Employee::count(), Department::count()]); // only looked at

        $this->send($rows)->assertOk()->assertJsonPath('data', ['created' => 4, 'updated' => 2, 'same' => 0]);
        $this->assertSame([7, 4], [Employee::count(), Department::count()]);
        $got = Employee::with('department')->where('source', 'import:excel')->orWhereIn('id', [$rosa->id, $bare->id])->orderBy('name')->get()
            ->map(fn ($e) => [$e->name, $e->department->name, $e->education, $e->phone_wa])->all();
        $this->assertSame([
            ['ESTI', 'ADM. GUDANG', 'S1', null], ['JORDI', 'ADM. GUDANG', 'S1', '0812-0000-0004'], ['JORGI', 'HELPER', 'SMA', '0812-0000-0004'],
            ['ROSA INDAH', 'ADM. GUDANG', 'S1 MANAJEMEN', '0812-0000-0001'], ['TONO', 'Driver', 'SMA', '0812-0000-0002'], ['TONO WIJAYA', 'Driver', 'SMK', '081200000003'],
        ], $got);
        $this->assertSame(['Staf', $admin->id], [$rosa->refresh()->position, $rosa->user_id]); // what the file does not say stays

        $this->send($rows)->assertOk()->assertJsonPath('data', ['created' => 0, 'updated' => 0, 'same' => 6]); // twice is once
        $this->getJson('/api/employees?search=manajemen')->assertJsonCount(1, 'data')->assertJsonPath('data.0.education', 'S1 MANAJEMEN');
    }

    public function test_a_wrong_row_saves_nothing_and_an_empty_cell_erases_nothing(): void
    {
        $this->actingAsRole('super_admin');
        $a = Employee::create(['name' => 'Ana', 'phone_wa' => '0811', 'education' => 'S1']);
        Employee::create(['name' => 'Dwi', 'department_id' => Department::create(['name' => 'A'])->id]);
        Employee::create(['name' => 'Dwi', 'department_id' => Department::create(['name' => 'B'])->id]);

        $p = $this->send([[1, 'BUDI', 'X', 'SMA', '08'], [2, 'budi', 'x', 'SMA', '09'], [3, null, 'X', null, null], [4, 'DWI', 'C', null, null]], true)->assertOk()->json('data');
        $this->assertSame(['NEW', 'ERROR', 'ERROR', 'ERROR'], array_column($p['rows'], 'action'));
        $this->send([[1, 'BUDI', 'X', 'SMA', '08'], [2, 'budi', 'x', 'SMA', '09']])->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertSame([3, 2], [Employee::count(), Department::count()]);

        $this->send([[1, 'Ana', null, null, '-']])->assertOk()->assertJsonPath('data.same', 1);
        $this->assertSame(['0811', 'S1'], [$a->refresh()->phone_wa, $a->education]);
        $this->send([['x', 'y']], false, ['A', 'B'])->assertStatus(422)->assertJsonValidationErrors('file'); // no NAMA column
        $this->post('/api/employees/import', ['file' => UploadedFile::fake()->createWithContent('a.xlsx', 'not excel')], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_the_export_can_be_changed_and_imported_again(): void
    {
        $this->actingAsRole('super_admin');
        $d = Department::create(['name' => 'DRIVER']);
        $e = Employee::create(['name' => '=1+1', 'department_id' => $d->id, 'phone_wa' => '0812', 'education' => 'SMA', 'position' => 'Sopir']);
        Employee::create(['name' => 'Lain']);
        $path = tempnam(sys_get_temp_dir(), 'emp').'.xlsx';
        file_put_contents($path, $this->get("/api/employees/export?department_id={$d->id}")->assertOk()->streamedContent());
        $book = IOFactory::load($path);
        $s = $book->getActiveSheet();
        $this->assertSame(['NO', 'NAMA', 'DIVISI', 'JABATAN', 'PENDIDIKAN TERAKHIR', 'NO TELPON', 'NO TLP KANTOR', 'STATUS', 'AKUN'], $s->rangeToArray('A1:I1')[0]);
        $this->assertSame(['=1+1', 'DRIVER', 'Sopir', 'SMA', '0812', null, 'AKTIF'], $s->rangeToArray('B2:H2', null, false)[0]);
        $this->assertSame(2, $s->getHighestDataRow()); // the filter counts
        $s->setCellValue('H2', 'tidak aktif');
        (new Xlsx($book))->save($path);
        $up = fn () => new UploadedFile($path, 'k.xlsx', null, null, true);
        $this->post('/api/employees/import', ['file' => $up()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertFalse($e->refresh()->is_active);
        $this->get('/api/employees/template')->assertOk();

        $this->actingAsRole('karyawan');
        $this->getJson('/api/employees/export')->assertForbidden();
        $this->post('/api/employees/import', ['file' => $up()], ['Accept' => 'application/json'])->assertForbidden();
    }
}
