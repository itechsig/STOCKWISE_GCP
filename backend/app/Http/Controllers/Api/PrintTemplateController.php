<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PrintTemplate;
use App\Models\User;
use App\Support\Printing\ChromePdf;
use App\Support\Printing\PrintCatalog;
use App\Support\Printing\PrintLayout;
use App\Support\Printing\TemplateRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Desain Cetakan, like Accurate's: the Super Admin makes print designs per document type (from the standard layout,
 * an empty page or a copy), draws them in the designer and decides which roles print with each; one design per type
 * is the default. Printing a document picks one of the designs its user may use (the standard one when there is none).
 */
class PrintTemplateController extends Controller
{
    private function ready(): void
    {
        abort_unless(PrintTemplate::ready(), 503, 'Desain cetakan belum aktif: jalankan migration 2026_12_19_100000_create_print_templates.');
    }

    private function manager(Request $request): void
    {
        $this->ready();
        abort_unless($request->user()->hasPermission('print_template.manage'), 403, 'Desain cetakan hanya diatur Super Admin.');
    }

    /** GET /print-templates */
    public function index(Request $request): JsonResponse
    {
        $this->manager($request);
        $types = PrintCatalog::types();

        return response()->json(['data' => PrintTemplate::with('updater:id,name')->orderBy('doc_type')->orderByDesc('is_default')->orderBy('name')->get()
            ->map(fn (PrintTemplate $t) => $this->row($t) + ['doc_label' => $types[$t->doc_type]['label'] ?? $t->doc_type])->values()]);
    }

    /** GET /print-templates/catalog — document types with their fields, roles, fonts and papers for the designer */
    public function catalog(Request $request): JsonResponse
    {
        $this->manager($request);

        return response()->json(['data' => [
            'types' => collect(PrintCatalog::types())->map(fn ($t, $k) => ['key' => $k, 'label' => $t['label'], 'title' => $t['title'], 'fields' => PrintCatalog::fields($k)])->values(),
            'functions' => collect(\App\Support\Printing\PrintExpression::FUNCTIONS)->map(fn ($f, $name) => ['name' => $name, 'args' => $f[0], 'description' => $f[1], 'example' => $f[2]])->values(),
            'roles' => DB::table('roles')->orderBy('id')->get(['slug', 'name']),
            'fonts' => array_keys(PrintLayout::FONTS),
            'papers' => PrintLayout::PAPERS,
        ]]);
    }

    /** GET /print-templates/samples/{type} — recent documents to preview a design with */
    public function samples(Request $request, string $type): JsonResponse
    {
        $this->manager($request);
        abort_unless(PrintCatalog::exists($type), 404);

        return response()->json(['data' => PrintCatalog::samples($type)]);
    }

    /** GET /print-templates/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $this->manager($request);

        return response()->json(['data' => $this->row(PrintTemplate::with('updater:id,name')->findOrFail($id), true)]);
    }

    /** POST /print-templates {name, doc_type, start: standard|blank|copy, copy_id?, size, orientation} */
    public function store(Request $request): JsonResponse
    {
        $this->manager($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'doc_type' => ['required', Rule::in(array_keys(PrintCatalog::types()))],
            'start' => ['required', Rule::in(['standard', 'blank', 'copy'])],
            'copy_id' => ['nullable', 'integer', 'required_if:start,copy'],
            'size' => ['nullable', Rule::in(['A3', 'A4', 'A5'])],
            'orientation' => ['nullable', Rule::in(['portrait', 'landscape'])],
            'roles' => ['nullable', 'array'], 'roles.*' => ['string', 'max:60'],
        ]);
        $size = $data['size'] ?? 'A4';
        $orientation = $data['orientation'] ?? 'portrait';
        $layout = match ($data['start']) {
            'standard' => PrintLayout::standard($data['doc_type'], $size, $orientation),
            'blank' => PrintLayout::blank($size, $orientation),
            'copy' => $this->copyOf((int) $data['copy_id'], $data['doc_type']),
        };
        $first = ! PrintTemplate::where('doc_type', $data['doc_type'])->exists();
        $t = PrintTemplate::create(['name' => trim($data['name']), 'doc_type' => $data['doc_type'], 'layout' => $layout, 'is_default' => $first, 'is_active' => true,
            'roles' => $this->roles($data['roles'] ?? []), 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->row($t->load('updater:id,name'), true)], 201);
    }

    private function copyOf(int $id, string $type): array
    {
        $src = PrintTemplate::findOrFail($id);
        if ($src->doc_type !== $type) {
            throw ValidationException::withMessages(['copy_id' => 'Desain yang disalin harus dari tipe dokumen yang sama.']);
        }

        return $src->layout;
    }

    /** PUT /print-templates/{id} {name?, layout?, is_default?, is_active?, roles?} */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->manager($request);
        $t = PrintTemplate::findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'layout' => ['sometimes', 'array'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'nullable', 'array'], 'roles.*' => ['string', 'max:60'],
        ]);
        DB::transaction(function () use ($t, $data, $request) {
            $patch = ['updated_by' => $request->user()->id];
            if (array_key_exists('name', $data)) {
                $patch['name'] = trim($data['name']) ?: $t->name;
            }
            if (array_key_exists('layout', $data)) {
                $patch['layout'] = PrintLayout::normalize($data['layout'], $this->fieldKeys($t->doc_type));
            }
            if (array_key_exists('roles', $data)) {
                $patch['roles'] = $this->roles($data['roles'] ?? []);
            }
            if (array_key_exists('is_active', $data)) {
                $patch['is_active'] = (bool) $data['is_active'];
                if (! $data['is_active']) {
                    $patch['is_default'] = false;
                }
            }
            if (! empty($data['is_default'])) {
                PrintTemplate::where('doc_type', $t->doc_type)->whereKeyNot($t->id)->update(['is_default' => false]);
                $patch['is_default'] = true;
                $patch['is_active'] = true;
            } elseif (array_key_exists('is_default', $data)) {
                $patch['is_default'] = false;
            }
            $t->update($patch);
        });

        return response()->json(['data' => $this->row($t->refresh()->load('updater:id,name'), true)]);
    }

    /** POST /print-templates/{id}/duplicate */
    public function duplicate(Request $request, int $id): JsonResponse
    {
        $this->manager($request);
        $src = PrintTemplate::findOrFail($id);
        $t = PrintTemplate::create(['name' => mb_substr($src->name.' (salinan)', 0, 120), 'doc_type' => $src->doc_type, 'layout' => $src->layout, 'is_default' => false,
            'is_active' => true, 'roles' => $src->roles, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return response()->json(['data' => $this->row($t->load('updater:id,name'), true)], 201);
    }

    /** DELETE /print-templates/{id} */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->manager($request);
        PrintTemplate::findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** POST /print-templates/preview {doc_type, layout, doc_id?} — the design as it is in the designer, not saved */
    public function preview(Request $request): Response
    {
        $this->manager($request);
        $data = $request->validate(['doc_type' => ['required', Rule::in(array_keys(PrintCatalog::types()))], 'layout' => ['required', 'array'], 'doc_id' => ['nullable', 'integer']]);
        $layout = PrintLayout::normalize($data['layout'], $this->fieldKeys($data['doc_type']));
        $doc = ! empty($data['doc_id']) ? PrintCatalog::load($data['doc_type'], (int) $data['doc_id']) : null;

        return $this->html($request->user(), $data['doc_type'], $layout, $doc ?? $this->sample($data['doc_type']), 'Preview');
    }

    // ------------------------------------------------------------------ printing a document

    /** GET /print/{type}/{id}/templates — the designs this user may print this document with */
    public function usable(Request $request, string $type, int $id): JsonResponse
    {
        $this->viewable($request->user(), $type);

        return response()->json(['data' => $this->choices($request->user(), $type)]);
    }

    /** GET /print/{type}/{id}?template= — the document printed with a design (HTML) */
    public function print(Request $request, string $type, int $id): Response
    {
        [$layout, $doc] = $this->document($request, $type, $id);

        return $this->html($request->user(), $type, $layout, $doc, (string) ($doc['header']['number'] ?? $type));
    }

    /** GET /print/{type}/{id}/pdf?template= — the same as a PDF file */
    public function pdf(Request $request, string $type, int $id): Response
    {
        [$layout, $doc] = $this->document($request, $type, $id);
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($doc['header']['number'] ?? $type)) ?: $type;
        try {
            $pdf = ChromePdf::render($this->render($request->user(), $type, $layout, $doc, $name));
        } catch (\RuntimeException $e) {
            abort(503, $e->getMessage());
        }

        return response($pdf)->header('Content-Type', 'application/pdf')->header('Content-Disposition', 'attachment; filename="'.$name.'.pdf"');
    }

    private function viewable(User $user, string $type): void
    {
        abort_unless(PrintCatalog::exists($type), 404, 'Dokumen ini tidak punya desain cetakan.');
        abort_unless(PrintCatalog::canView($user, $type), 403, 'Tidak punya akses ke dokumen ini.');
    }

    /** @return array{0: array, 1: array} the layout and the document */
    private function document(Request $request, string $type, int $id): array
    {
        $user = $request->user();
        $this->viewable($user, $type);
        abort_unless(PrintCatalog::canViewDoc($user, $type, $id), 403, 'Tidak punya akses ke dokumen ini.');
        $doc = PrintCatalog::load($type, $id);
        abort_if($doc === null, 404, 'Dokumen tidak ditemukan.');
        $want = (int) $request->integer('template');
        $layout = null;
        if ($want > 0 && PrintTemplate::ready()) {
            $t = PrintTemplate::where('doc_type', $type)->where('is_active', true)->find($want);
            abort_unless($t && $t->usableBy($user), 403, 'Desain cetakan ini tidak tersedia untuk Anda.');
            $layout = $t->layout;
        }
        if ($layout === null) {
            $first = collect($this->choices($user, $type))->first(fn ($c) => $c['id'] > 0);
            $layout = $first ? PrintTemplate::find($first['id'])->layout : PrintLayout::standard($type);
        }

        return [$layout, $doc];
    }

    /** @return list<array{id:int, name:string, is_default:bool, paper:string}> default first; the standard one (id 0) when none */
    private function choices(User $user, string $type): array
    {
        $rows = PrintTemplate::ready() ? PrintTemplate::where('doc_type', $type)->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get()
            ->filter(fn (PrintTemplate $t) => $t->usableBy($user))->map(fn (PrintTemplate $t) => ['id' => $t->id, 'name' => $t->name, 'is_default' => (bool) $t->is_default, 'paper' => $this->paper($t->layout)])->values()->all() : [];

        return $rows ?: [['id' => 0, 'name' => 'Standar', 'is_default' => true, 'paper' => 'A4 portrait']];
    }

    private function html(User $user, string $type, array $layout, array $doc, string $title): Response
    {
        return response($this->render($user, $type, $layout, $doc, $title))->header('Content-Type', 'text/html; charset=UTF-8');
    }

    private function render(User $user, string $type, array $layout, array $doc, string $title): string
    {
        return TemplateRenderer::html($layout, self::scope($user, $type, $doc), PrintCatalog::typesOf($type), $title);
    }

    /** what a design reads: the document's fields and records, its lines, the company and the print itself */
    public static function scope(User $user, string $type, array $doc): array
    {
        $t = PrintCatalog::types()[$type];
        $c = (array) config('stockwise.company', []);
        $scope = $doc['header'] + [
            'company' => ['name' => $c['name'] ?? '', 'address' => $c['address'] ?? '', 'phone' => $c['phone'] ?? '', 'email' => $c['email'] ?? '',
                'website' => $c['website'] ?? '', 'logo' => TemplateRenderer::logoUri()],
            'company_name' => $c['name'] ?? '', 'company_address' => $c['address'] ?? '', 'company_phone' => $c['phone'] ?? '', 'company_email' => $c['email'] ?? '',
            'doc_title' => $t['title'], 'printed_at' => now(), 'printed_by' => $user->name, 'line_count' => count(array_filter($doc['lines'], fn ($l) => empty($l['_row']))),
        ];
        $scope['lines'] = $doc['lines'];
        // no prices for who may not see them: gone before any formula can read them
        if (! PrintCatalog::seesPrices($user, $type)) {
            $money = PrintCatalog::moneyPaths($type);
            foreach ($money['header'] as $k) {
                $scope[$k] = null;
            }
            foreach ($scope['lines'] as &$l) {
                foreach ([...$money['lines'], 'group_amount'] as $k) {
                    $l[$k] = null;
                }
            }
            unset($l);
        }

        return $scope;
    }

    /** made-up values, when there is no document to preview with */
    private function sample(string $type): array
    {
        $value = fn (string $label, string $kind, int $n = 1) => match ($kind) {
            'date', 'datetime' => now(), 'number' => 10 * $n, 'money' => 125000 * $n, 'bool' => true, 'image' => null, default => $label,
        };
        $f = PrintCatalog::fields($type);
        $header = [];
        foreach ($f['groups'] as $g) {
            if (in_array($g['key'], ['company', 'system'], true)) {
                continue;
            }
            foreach ($g['fields'] as $x) {
                data_set($header, $x['key'], $value($g['key'] === '' ? $x['label'] : "{$g['label']} {$x['label']}", $x['type']));
            }
        }
        $lines = [];
        for ($i = 1; $i <= 3; $i++) {
            $line = [];
            foreach ($f['lines'] as $g) {
                foreach ($g['fields'] as $x) {
                    data_set($line, $x['key'], $value($x['label'].' '.$i, $x['type'], $i));
                }
            }
            $line['no'] = $i;
            $lines[] = $line;
        }

        return ['header' => $header, 'lines' => $lines];
    }

    private function fieldKeys(string $type): array
    {
        $f = PrintCatalog::fields($type);
        $keys = array_map(fn ($x) => 'header.'.$x['key'], $f['header']);
        foreach ($f['lines'] as $g) {
            foreach ($g['fields'] as $x) {
                $keys[] = 'line.'.$x['key'];
            }
        }

        return $keys;
    }

    private function roles(array $roles): ?array
    {
        $known = DB::table('roles')->whereIn('slug', array_unique($roles))->pluck('slug')->all();

        return $known ?: null;
    }

    private function paper(array $layout): string
    {
        $p = $layout['page'] ?? [];

        return ($p['size'] ?? 'A4') === 'CUSTOM' ? round((float) $p['width'], 1).' × '.round((float) $p['height'], 1).' mm' : ($p['size'] ?? 'A4').' '.($p['orientation'] ?? 'portrait');
    }

    private function row(PrintTemplate $t, bool $layout = false): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'doc_type' => $t->doc_type, 'paper' => $this->paper($t->layout), 'is_default' => (bool) $t->is_default,
            'is_active' => (bool) $t->is_active, 'roles' => array_values((array) $t->roles), 'updated_at' => $t->updated_at?->toIso8601String(),
            'updated_by' => $t->updater?->name] + ($layout ? ['layout' => $t->layout] : []);
    }
}
