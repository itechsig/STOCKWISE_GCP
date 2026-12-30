<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeExcel;
use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master Data · Data Pekerja: the people of the company (roster) — name, position, divisi, phone,
 * and the STOCKWISE account they log in with, if any. Kept by the Accurate purge (settings data).
 */
class EmployeeController extends Controller
{
    /** GET /api/employees?search=&department_id=&is_active= */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->query($request)->limit(2000)->get()->map(fn (Employee $e) => $this->row($e))]);
    }

    private function query(Request $request): Builder
    {
        $q = Employee::query()->with('department:id,name', 'user:id,name,username')->orderBy('name')->orderBy('id');
        foreach (LooseSearch::words($request->string('search')->value()) as $w) {
            $q->where(fn ($x) => $x->where('name', 'like', "%{$w}%")->orWhere('position', 'like', "%{$w}%")
                ->when(SchemaCache::hasColumn('employees', 'education'), fn ($y) => $y->orWhere('education', 'like', "%{$w}%"))
                ->orWhere('phone_wa', 'like', "%{$w}%")->orWhere('phone_office', 'like', "%{$w}%")
                ->orWhereHas('department', fn ($d) => $d->where('name', 'like', "%{$w}%")));
        }
        $request->whenFilled('department_id', fn ($v) => $q->where('department_id', $v));
        $request->whenFilled('is_active', fn ($v) => $q->where('is_active', filter_var($v, FILTER_VALIDATE_BOOL)));

        return $q;
    }

    /** GET /api/employees/departments — the divisi to pick from. */
    public function departments(): JsonResponse
    {
        return response()->json(['data' => Department::query()->orderBy('name')->orderBy('id')->get(['id', 'name'])]);
    }

    /** POST /api/employees/departments {name} — a new divisi; one with the same name (any case) is given back instead. */
    public function storeDepartment(Request $request): JsonResponse
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) $request->validate(['name' => ['required', 'string', 'max:100']])['name']));
        abort_if($name === '', 422, 'Nama divisi wajib diisi.');
        $existing = Department::whereRaw('UPPER(name) = ?', [mb_strtoupper($name)])->first(['id', 'name']);
        if ($existing) {
            return response()->json(['data' => $existing]);
        }
        $made = Department::create(['name' => $name, 'is_active' => true]);

        return response()->json(['data' => $made->only(['id', 'name'])], 201);
    }

    /** GET /api/employees/users — STOCKWISE accounts to link a worker to (the one they log in with). */
    public function users(): JsonResponse
    {
        return response()->json(['data' => User::query()->orderBy('name')->get(['id', 'name', 'username'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->unique($data['name'], $data['department_id'] ?? null);
        $e = Employee::create($data + ['is_active' => true, 'needs_review' => false, 'source' => 'stockwise']);

        return response()->json(['data' => $this->row($e->load('department:id,name', 'user:id,name,username'))], 201);
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $data = $this->validated($request, true);
        if (array_key_exists('name', $data) || array_key_exists('department_id', $data)) {
            $this->unique($data['name'] ?? $employee->name, array_key_exists('department_id', $data) ? $data['department_id'] : $employee->department_id, $employee->id);
        }
        $employee->update($data + ['needs_review' => false]);

        return response()->json(['data' => $this->row($employee->refresh()->load('department:id,name', 'user:id,name,username'))]);
    }

    private function validated(Request $request, bool $update = false): array
    {
        $s = $update ? 'sometimes' : 'required';

        $data = $request->validate([
            'name' => [$s, 'string', 'max:150'],
            'position' => ['sometimes', 'nullable', 'string', 'max:100'],
            'education' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone_wa' => ['sometimes', 'nullable', 'string', 'max:40'],
            'phone_office' => ['sometimes', 'nullable', 'string', 'max:40'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id', Rule::unique('employees', 'user_id')->ignore($request->route('employee')?->id)],
            'is_active' => ['sometimes', 'boolean'],
        ], ['user_id.unique' => 'Akun ini sudah dipakai pekerja lain.']);

        return SchemaCache::hasColumn('employees', 'education') ? $data : Arr::except($data, 'education');
    }

    /** One person once per divisi (same rule as the table). */
    private function unique(string $name, ?int $departmentId, ?int $exceptId = null): void
    {
        $taken = Employee::where('name_normalized', Employee::normalize($name))->where('department_id', $departmentId)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Pekerja dengan nama ini sudah ada di divisi tersebut.']);
        }
    }

    private function row(Employee $e): array
    {
        return [
            'id' => $e->id, 'name' => $e->name, 'position' => $e->position, 'education' => $e->education, 'phone_wa' => $e->phone_wa, 'phone_office' => $e->phone_office,
            'department_id' => $e->department_id, 'department' => $e->department?->name,
            'user_id' => $e->user_id, 'user' => $e->user ? ['id' => $e->user->id, 'name' => $e->user->name, 'username' => $e->user->username] : null,
            'is_active' => $e->is_active, 'needs_review' => $e->needs_review, 'source' => $e->source,
        ];
    }

    /** GET /api/employees/export — the list as Excel, with the same filters; it can be changed and imported again. */
    public function export(Request $request, EmployeeExcel $excel): StreamedResponse
    {
        return $excel->download($this->query($request)->get(), 'data-karyawan-'.now()->timezone('Asia/Jakarta')->format('Y-m-d').'.xlsx');
    }

    /** GET /api/employees/template — the same columns, empty. */
    public function template(EmployeeExcel $excel): StreamedResponse
    {
        return $excel->download([], 'template-data-karyawan.xlsx');
    }

    /** POST /api/employees/import {file, preview?} — preview: what it would do, nothing saved. */
    public function import(Request $request, EmployeeExcel $excel): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'], 'preview' => ['sometimes', 'boolean']]);
        $path = $request->file('file')->getRealPath();

        return response()->json(['data' => $request->boolean('preview') ? $excel->plan($path) : $excel->apply($path)]);
    }
}
