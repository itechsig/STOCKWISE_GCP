<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Employee;
use App\Support\SchemaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The employee list as Excel, out and in. The company's own list is read as it is: title lines above the header are fine
 * and the columns are found by their name. An import is looked at first (plan) and saved whole or not at all (apply).
 * An empty cell never erases what is known here.
 */
class EmployeeExcel
{
    private const MAX_ROWS = 5000;

    /** field => [its header in our files, the longest text, other names of it (letters and digits only)] */
    private const COLUMNS = [
        'name' => ['NAMA', 150, ['NAMA KARYAWAN', 'NAMA PEKERJA', 'NAMA LENGKAP', 'NAME']],
        'department' => ['DIVISI', 100, ['DEPARTEMEN', 'DIVISION', 'DEPARTMENT']],
        'position' => ['JABATAN', 100, ['POSISI', 'POSITION']],
        'education' => ['PENDIDIKAN TERAKHIR', 100, ['PENDIDIKAN', 'EDUCATION']],
        'phone_wa' => ['NO TELPON', 40, ['NO TELEPON', 'NO TELP', 'NO TLP', 'NO HP', 'NO WA', 'NOMOR TELEPON', 'NOMOR HP', 'NOMOR WA', 'WA NO', 'PHONE']],
        'phone_office' => ['NO TLP KANTOR', 40, ['NO TELPON KANTOR', 'NO TELEPON KANTOR', 'NO TELP KANTOR', 'OFFICE PHONE']],
        'status' => ['STATUS', 20, []],
    ];

    /** @param  iterable<Employee>  $employees */
    public function download(iterable $employees, string $filename): StreamedResponse
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Karyawan');
        $head = ['NO', ...array_column(self::COLUMNS, 0), 'AKUN'];
        foreach ($head as $c => $h) {
            $sheet->setCellValue([$c + 1, 1], $h);
        }
        $last = Coordinate::stringFromColumnIndex(count($head));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('F1F5F9');
        $sheet->freezePane('C2');
        $r = 2;
        foreach ($employees as $e) {
            $sheet->setCellValue([1, $r], $r - 1);
            // always text: a phone number keeps its zero, and a name is never a formula
            foreach ([$e->name, $e->department?->name, $e->position, $e->education, $e->phone_wa, $e->phone_office, $e->is_active ? 'AKTIF' : 'TIDAK AKTIF', $e->user?->username] as $c => $v) {
                if ($v !== null && $v !== '') {
                    $sheet->setCellValueExplicit([$c + 2, $r], (string) $v, DataType::TYPE_STRING);
                }
            }
            $r++;
        }
        // cells typed later (the template) are text too
        $sheet->getStyle('B:I')->getNumberFormat()->setFormatCode('@');
        foreach ([6, 34, 24, 22, 28, 20, 20, 14, 18] as $c => $w) {
            $sheet->getColumnDimensionByColumn($c + 1)->setWidth($w);
        }

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * What the file would do, row by row; nothing is saved.
     *
     * @return array{sheet:string, counts:array<string,int>, new_departments:list<string>, warnings:list<string>, rows:list<array<string,mixed>>}
     */
    public function plan(string $path): array
    {
        [$sheet, $rows] = $this->read($path);
        $all = Employee::with('department:id,name')->get();
        $byName = $all->groupBy('name_normalized');
        $byPhone = $all->filter(fn ($e) => $this->digits($e->phone_wa) !== '')->groupBy(fn ($e) => $this->digits($e->phone_wa));
        $departments = Department::orderBy('id')->get(['id', 'name'])->keyBy(fn ($d) => Employee::normalize($d->name));
        $names = array_count_values(array_column($rows, 'key'));
        $phones = collect($rows)->filter(fn ($r) => $this->digits($r['phone_wa'] ?? null) !== '')->groupBy(fn ($r) => $this->digits($r['phone_wa']));

        // who each row is; the surest matches take their person first
        $found = $used = $seen = [];
        $take = function (int $i, ?Employee $e) use (&$found, &$used) {
            if ($e && ! isset($used[$e->id])) {
                [$found[$i], $used[$e->id]] = [$e, true];
            }
        };
        foreach ($rows as $i => $r) { // the same name in the same division
            $id = isset($r['department']) ? $departments->get(Employee::normalize($r['department']))?->id : null;
            if (! isset($r['department']) || $id) {
                $take($i, $byName->get($r['key'])?->first(fn ($e) => $e->department_id === $id));
            }
        }
        foreach ($rows as $i => $r) { // the same phone number, and one name holds the other ("Rosa" / "ROSA INDAH")
            $d = $this->digits($r['phone_wa'] ?? null);
            if (isset($found[$i]) || $d === '' || $phones[$d]->count() > 1 || $byPhone->get($d)?->count() !== 1) {
                continue;
            }
            $e = $byPhone[$d]->first();
            [$a, $b] = [explode(' ', $e->name_normalized), explode(' ', $r['key'])];
            if (! array_diff($a, $b) || ! array_diff($b, $a)) {
                $take($i, $e);
            }
        }
        $unsure = [];
        foreach ($rows as $i => $r) { // the same name, once in the file: the division changed or was not known yet
            if (isset($found[$i]) || $names[$r['key']] > 1) {
                continue;
            }
            $same = ($byName->get($r['key']) ?? collect())->reject(fn ($e) => isset($used[$e->id]));
            $pick = $same->count() > 1 ? $same->whereNull('department_id') : $same;
            $pick->count() === 1 ? $take($i, $pick->first()) : $unsure[$i] = $same->count() > 1;
        }

        $out = [];
        $new = [];
        foreach ($rows as $i => $r) {
            $e = $found[$i] ?? null;
            $errors = $r['errors'];
            $twin = $r['key'].'|'.Employee::normalize($r['department'] ?? null);
            if (isset($seen[$twin])) {
                $errors[] = "The same name and division as row {$seen[$twin]}.";
            }
            $seen[$twin] ??= $r['row'];
            if ($unsure[$i] ?? false) {
                $errors[] = 'More than one employee has this name; fill in the division of the right one.';
            }
            $changes = [];
            foreach (['name', 'department', 'position', 'education', 'phone_wa', 'phone_office', 'status'] as $f) {
                if (! isset($r[$f])) {
                    continue;
                }
                $was = $e ? match ($f) {
                    'department' => $e->department?->name, 'status' => $e->is_active ? 'AKTIF' : 'TIDAK AKTIF', default => $e->{$f}
                } : null;
                $same = $f === 'department' ? Employee::normalize($was) === Employee::normalize($r[$f]) : (string) $was === $r[$f];
                if (! $same) {
                    $changes[] = ['field' => $f, 'from' => $was, 'to' => $r[$f]];
                }
            }
            if (isset($r['department']) && ! $departments->has(Employee::normalize($r['department']))) {
                $new[Employee::normalize($r['department'])] ??= $r['department'];
            }
            $out[] = ['row' => $r['row'], 'id' => $e?->id, 'name' => $r['name'] ?? '', 'action' => $errors ? 'ERROR' : (! $e ? 'NEW' : ($changes ? 'UPDATE' : 'SAME')), 'changes' => $changes, 'errors' => $errors];
        }
        $counts = array_count_values(array_column($out, 'action')) + ['NEW' => 0, 'UPDATE' => 0, 'SAME' => 0, 'ERROR' => 0];

        return ['sheet' => $sheet, 'counts' => $counts, 'new_departments' => array_values($new), 'rows' => $out,
            'warnings' => $phones->filter(fn (Collection $g) => $g->count() > 1)->map(fn ($g) => $g->first()['phone_wa'].' is the number of '.$g->pluck('name')->join(', ', ' and ').'.')->values()->all()];
    }

    /** Saves the file: all of it, or nothing while a row is wrong. @return array{created:int, updated:int, same:int} */
    public function apply(string $path): array
    {
        return DB::transaction(function () use ($path) {
            $plan = $this->plan($path);
            if ($plan['counts']['ERROR']) {
                $bad = collect($plan['rows'])->firstWhere('action', 'ERROR');
                throw ValidationException::withMessages(['file' => "Row {$bad['row']}: {$bad['errors'][0]} Nothing was saved."]);
            }
            foreach ($plan['new_departments'] as $name) {
                Department::create(['name' => $name, 'is_active' => true]);
            }
            $departments = Department::orderByDesc('id')->get(['id', 'name'])->mapWithKeys(fn ($d) => [Employee::normalize($d->name) => $d->id]);
            foreach ($plan['rows'] as $r) {
                $data = ['needs_review' => false];
                foreach ($r['changes'] as $c) {
                    match ($c['field']) {
                        'department' => $data['department_id'] = $departments[Employee::normalize($c['to'])],
                        'status' => $data['is_active'] = $c['to'] === 'AKTIF',
                        default => $data[$c['field']] = $c['to'],
                    };
                }
                $r['id'] ? Employee::findOrFail($r['id'])->update($data) : Employee::create($data + ['is_active' => true, 'source' => 'import:excel']);
            }

            return ['created' => $plan['counts']['NEW'], 'updated' => $plan['counts']['UPDATE'], 'same' => $plan['counts']['SAME']];
        });
    }

    /** @return array{0:string, 1:list<array<string,mixed>>} the sheet's name and its people */
    private function read(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'This Excel file cannot be read.']);
        }
        foreach ($book->getWorksheetIterator() as $sheet) {
            if ($at = $this->header($sheet)) {
                return [$sheet->getTitle(), $this->people($sheet, ...$at)];
            }
        }
        throw ValidationException::withMessages(['file' => 'No NAMA column was found. Use the template, or a list with a NAMA column.']);
    }

    /** @return array{0:int, 1:array<string,int>}|null the header's row, and the column of each field */
    private function header(Worksheet $sheet): ?array
    {
        $cols = min(40, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        for ($r = 1; $r <= min(20, $sheet->getHighestDataRow()); $r++) {
            $at = [];
            for ($c = 1; $c <= $cols; $c++) {
                $h = trim(preg_replace('/[^A-Z0-9]+/', ' ', mb_strtoupper($this->text($sheet, $c, $r))));
                foreach (self::COLUMNS as $f => [$label, , $also]) {
                    if ($h === $label || in_array($h, $also, true)) {
                        $at[$f] ??= $c;
                    }
                }
            }
            if (isset($at['name'])) {
                if (! SchemaCache::hasColumn('employees', 'education')) {
                    unset($at['education']);
                }

                return [$r, $at];
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private function people(Worksheet $sheet, int $head, array $at): array
    {
        $last = $sheet->getHighestDataRow();
        if ($last - $head > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'At most '.self::MAX_ROWS.' rows per file.']);
        }
        $rows = [];
        for ($r = $head + 1; $r <= $last; $r++) {
            $p = [];
            foreach ($at as $f => $c) {
                $v = $this->text($sheet, $c, $r, str_starts_with($f, 'phone'));
                if ($v !== '' && $v !== '-') {
                    $p[$f] = $v;
                }
            }
            if (! $p) {
                continue;
            }
            $errors = isset($p['name']) ? [] : ['The name is empty.'];
            foreach ($p as $f => $v) {
                if (mb_strlen($v) > self::COLUMNS[$f][1]) {
                    $errors[] = self::COLUMNS[$f][0].' is longer than '.self::COLUMNS[$f][1].' characters.';
                }
            }
            if (isset($p['status'])) {
                $s = match (preg_replace('/[^A-Z]/', '', mb_strtoupper($p['status']))) {
                    'AKTIF', 'ACTIVE' => 'AKTIF', 'TIDAKAKTIF', 'NONAKTIF', 'INACTIVE' => 'TIDAK AKTIF', default => null
                };
                $s ? $p['status'] = $s : $errors[] = 'STATUS is AKTIF or TIDAK AKTIF.';
            }
            $rows[] = $p + ['row' => $r, 'key' => Employee::normalize($p['name'] ?? null), 'errors' => $errors];
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'The file has no employees.']);
        }

        return $rows;
    }

    private function text(Worksheet $sheet, int $c, int $r, bool $phone = false): string
    {
        $v = $sheet->getCell([$c, $r])->getCalculatedValue();
        if ($phone && (is_int($v) || is_float($v))) {
            $v = number_format($v, 0, '', ''); // Excel took it for a number and dropped its zero
            $v = str_starts_with($v, '8') ? "0{$v}" : $v;
        }

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $v));
    }

    /** 0812…, +62 812… and 62812… are one number */
    private function digits(?string $phone): string
    {
        return preg_replace('/^62/', '0', preg_replace('/\D/', '', (string) $phone));
    }
}
