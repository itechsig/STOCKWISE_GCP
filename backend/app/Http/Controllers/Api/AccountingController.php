<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccAccount;
use App\Models\AccCategoryAccount;
use App\Models\AccJournal;
use App\Models\AccJournalLine;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemCost;
use App\Services\Accounting\Accounting;
use App\Services\Accounting\CategoryAccounts;
use App\Services\Accounting\InventoryValuation;
use App\Services\Accounting\JournalService;
use App\Support\Accounting\AccountRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Accounting step 1 (docs/accounting-flow.html): chart of accounts, accounts of the item categories, opening and
 * moving-average value of the stock, journals (automatic from the stock ledger, or by hand), trial balance and
 * general ledger. 503 until its migration ran. The warehouse never gets these permissions (App\Support\Prices).
 */
class AccountingController extends Controller
{
    public function __construct(private JournalService $journals, private InventoryValuation $valuation) {}

    private function ready(): void
    {
        abort_unless(Accounting::ready(), 503, 'Modul Accounting belum aktif: migrasinya belum dijalankan.');
    }

    /** GET /accounting/status — whether the valuation started, and what the setup still lacks */
    public function status(): JsonResponse
    {
        if (! Accounting::ready()) {
            return response()->json(['data' => ['ready' => false]]);
        }
        $roles = AccountRoles::all();
        $stock = ItemCost::query()->selectRaw('COUNT(*) n, COALESCE(SUM(value), 0) v, SUM(CASE WHEN avg_cost = 0 AND qty > 0 THEN 1 ELSE 0 END) z')->first();

        return response()->json(['data' => [
            'ready' => true,
            'started_at' => Accounting::startedAt()?->toIso8601String(),
            'accounts' => AccAccount::count(),
            'missing_roles' => array_values(array_keys(array_filter(AccountRoles::LABELS, fn ($v, $k) => empty($roles[$k]), ARRAY_FILTER_USE_BOTH))),
            'items_valued' => (int) $stock->n,
            'items_without_cost' => (int) $stock->z,
            'inventory_value' => round((float) $stock->v, 2),
            'journals' => AccJournal::count(),
        ]]);
    }

    // ── chart of accounts ────────────────────────────────────────────────

    public function accounts(Request $request): JsonResponse
    {
        $this->ready();
        $used = AccJournalLine::query()->selectRaw('account_id, COUNT(*) n')->groupBy('account_id')->pluck('n', 'account_id');

        return response()->json(['data' => AccAccount::orderBy('code')->get()->map(fn (AccAccount $a) => $this->account($a) + ['lines' => (int) ($used[$a->id] ?? 0)])]);
    }

    private function account(AccAccount $a): array
    {
        return ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'parent_id' => $a->parent_id,
            'is_header' => $a->is_header, 'is_active' => $a->is_active, 'description' => $a->description];
    }

    private function accountRules(?AccAccount $a = null): array
    {
        return [
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z.\-]+$/', Rule::unique('acc_accounts', 'code')->ignore($a?->id)],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(AccAccount::TYPES)],
            'parent_id' => ['nullable', 'integer', Rule::exists('acc_accounts', 'id')->where(fn ($q) => $q->where('is_header', true))],
            'is_header' => ['boolean'],
            'is_active' => ['boolean'],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $this->ready();
        $a = AccAccount::create($request->validate($this->accountRules()));

        return response()->json(['data' => $this->account($a)], 201);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $a = AccAccount::findOrFail($id);
        $f = $request->validate($this->accountRules($a));
        if (($f['parent_id'] ?? null) === $a->id) {
            throw ValidationException::withMessages(['parent_id' => 'Akun tidak bisa menjadi induk dirinya sendiri.']);
        }
        $used = $a->lines()->exists();
        if ($used && ($f['is_header'] ?? false)) {
            throw ValidationException::withMessages(['is_header' => 'Akun ini sudah punya jurnal, tidak bisa dijadikan akun induk.']);
        }
        if ($used && $f['type'] !== $a->type) {
            throw ValidationException::withMessages(['type' => 'Akun ini sudah punya jurnal, tipenya tidak bisa diubah.']);
        }
        $a->update($f);

        return response()->json(['data' => $this->account($a)]);
    }

    public function destroyAccount(int $id): JsonResponse
    {
        $this->ready();
        $a = AccAccount::findOrFail($id);
        $why = match (true) {
            $a->lines()->exists() => 'sudah punya jurnal; nonaktifkan saja.',
            AccAccount::where('parent_id', $a->id)->exists() => 'masih punya akun anak.',
            in_array($a->id, array_map('intval', array_filter(AccountRoles::all())), true) => 'dipakai di Akun Otomatis.',
            AccCategoryAccount::where(fn ($q) => $q->where('inventory_account_id', $a->id)->orWhere('expense_account_id', $a->id)->orWhere('cogs_account_id', $a->id))->exists() => 'dipakai kategori barang.',
            default => null,
        };
        if ($why) {
            throw ValidationException::withMessages(['account' => "Akun {$a->code} tidak bisa dihapus: {$why}"]);
        }
        $a->delete();

        return response()->json(['ok' => true]);
    }

    // ── automatic accounts: by role and by item category ──────────────────

    public function settings(): JsonResponse
    {
        $this->ready();
        $roles = AccountRoles::all();
        $own = AccCategoryAccount::all()->keyBy('category_id');

        return response()->json(['data' => [
            'roles' => collect(AccountRoles::LABELS)->map(fn ($v, $k) => ['role' => $k, 'label' => $v[0], 'hint' => $v[1], 'account_id' => isset($roles[$k]) ? (int) $roles[$k] ?: null : null])->values(),
            'categories' => Category::orderBy('path')->orderBy('name')->get(['id', 'parent_id', 'name', 'level', 'path', 'is_active'])->map(fn (Category $c) => [
                'id' => $c->id, 'parent_id' => $c->parent_id, 'name' => $c->name, 'level' => (int) $c->level, 'path' => $c->path, 'is_active' => (bool) $c->is_active,
                'inventory_account_id' => $own[$c->id]->inventory_account_id ?? null,
                'expense_account_id' => $own[$c->id]->expense_account_id ?? null,
                'cogs_account_id' => $own[$c->id]->cogs_account_id ?? null,
            ]),
        ]]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $this->ready();
        $postable = Rule::exists('acc_accounts', 'id')->where(fn ($q) => $q->where('is_header', false)->where('is_active', true));
        $f = $request->validate([
            'roles' => ['sometimes', 'array'], 'roles.*' => ['nullable', 'integer', $postable],
            'categories' => ['sometimes', 'array', 'max:2000'],
            'categories.*.category_id' => ['required', 'integer', 'exists:categories,id'],
            'categories.*.inventory_account_id' => ['nullable', 'integer', $postable],
            'categories.*.expense_account_id' => ['nullable', 'integer', $postable],
            'categories.*.cogs_account_id' => ['nullable', 'integer', $postable],
        ]);
        DB::transaction(function () use ($f) {
            if (isset($f['roles'])) {
                AccountRoles::save(array_map(fn ($v) => $v ? (int) $v : null, $f['roles']));
            }
            foreach ($f['categories'] ?? [] as $c) {
                $vals = array_intersect_key($c, array_flip(CategoryAccounts::FIELDS));
                if (array_filter($vals)) {
                    AccCategoryAccount::updateOrCreate(['category_id' => $c['category_id']], $vals + array_fill_keys(CategoryAccounts::FIELDS, null));
                } else {
                    AccCategoryAccount::where('category_id', $c['category_id'])->delete();
                }
            }
        });
        Accounting::forget();

        return $this->settings();
    }

    // ── valuation ─────────────────────────────────────────────────────────

    /** GET /accounting/valuation/preview?sources[]=PO&sources[]=PI — what the opening would be */
    public function preview(Request $request): JsonResponse
    {
        $this->ready();
        $sources = $this->sources($request);
        $rows = $this->valuation->openingRows($sources);
        $items = Item::with('unit:id,code')->whereIn('id', $rows->pluck('item_id'))->get(['id', 'code', 'description', 'unit_id'])->keyBy('id');

        return response()->json(['data' => [
            'started_at' => Accounting::startedAt()?->toIso8601String(),
            'sources' => $sources,
            'items' => $rows->count(),
            'by_source' => $rows->countBy('source'),
            'total' => round($rows->sum(fn ($r) => $r['qty'] * $r['cost']), 2),
            'rows' => $rows->map(fn ($r) => $r + ['code' => $items[$r['item_id']]->code ?? null, 'description' => $items[$r['item_id']]->description ?? null,
                'unit' => $items[$r['item_id']]?->unit?->code, 'value' => round($r['qty'] * $r['cost'], 2)])->sortBy('code')->values(),
        ]]);
    }

    /** @return list<string> */
    private function sources(Request $request): array
    {
        $f = $request->validate(['sources' => ['nullable', 'array'], 'sources.*' => [Rule::in(InventoryValuation::SOURCES)]]);

        return array_values(array_unique($f['sources'] ?? InventoryValuation::SOURCES));
    }

    /** POST /accounting/valuation/start {date, sources[], overrides: {item_id: cost}} */
    public function start(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'date' => ['required', 'date'], 'sources' => ['nullable', 'array'], 'sources.*' => [Rule::in(InventoryValuation::SOURCES)],
            'overrides' => ['nullable', 'array', 'max:20000'], 'overrides.*' => ['numeric', 'min:0'],
        ]);
        if (AccountRoles::id(AccountRoles::INVENTORY) === null || AccountRoles::id(AccountRoles::OPENING_EQUITY) === null) {
            throw ValidationException::withMessages(['start' => 'Isi dulu akun Persediaan dan Ekuitas saldo awal di Akun Otomatis.']);
        }
        $journal = $this->valuation->start($request->user(), Carbon::parse($f['date']), array_values($f['sources'] ?? InventoryValuation::SOURCES),
            collect($f['overrides'] ?? [])->mapWithKeys(fn ($v, $k) => [(int) $k => (float) $v])->all());

        return response()->json(['data' => ['started_at' => Accounting::startedAt()?->toIso8601String(), 'journal_id' => $journal?->id, 'journal_number' => $journal?->number]]);
    }

    /** GET /accounting/inventory?search=&without_cost=1 — the value of the stock per item */
    public function inventory(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'without_cost' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:200']]);
        $q = ItemCost::query()->join('items', 'items.id', '=', 'item_costs.item_id')->leftJoin('units', 'units.id', '=', 'items.unit_id')
            ->leftJoin('categories', 'categories.id', '=', 'items.category_id')
            ->when($f['without_cost'] ?? false, fn ($x) => $x->where('item_costs.avg_cost', 0)->where('item_costs.qty', '>', 0))
            ->select('item_costs.*', 'items.code', 'items.description', 'units.code as unit', 'categories.name as category');
        foreach (preg_split('/\s+/', trim((string) ($f['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $q->where(fn ($x) => $x->where('items.code', 'like', "%{$w}%")->orWhere('items.description', 'like', "%{$w}%"));
        }
        $total = round((float) (clone $q)->toBase()->sum('item_costs.value'), 2);
        $page = $q->orderByDesc('item_costs.value')->orderBy('items.code')->paginate((int) ($f['per_page'] ?? 50));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => ['item_id' => (int) $r->item_id, 'code' => $r->code, 'description' => $r->description, 'unit' => $r->unit, 'category' => $r->category,
                'qty' => (float) $r->qty, 'avg_cost' => (float) $r->avg_cost, 'value' => (float) $r->value, 'opening_source' => $r->opening_source, 'updated_at' => $r->updated_at?->toIso8601String()]),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'value' => $total],
        ]);
    }

    /** POST /accounting/inventory/{item}/revalue {cost, reason} */
    public function revalue(Request $request, int $item): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['cost' => ['required', 'numeric', 'min:0'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $journal = $this->valuation->revalue(Item::findOrFail($item), (float) $f['cost'], $request->user(), $f['reason']);

        return response()->json(['data' => ['journal_id' => $journal?->id, 'journal_number' => $journal?->number]]);
    }

    /**
     * POST /accounting/inventory/revalue-bulk {reason, rows: [{code, cost}]} — new averages pasted from Excel, one
     * journal. Codes not in the Master Item are returned, the rest applied.
     */
    public function revalueBulk(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:200'],
            'rows' => ['required', 'array', 'min:1', 'max:5000'],
            'rows.*.code' => ['required', 'string', 'max:60'], 'rows.*.cost' => ['required', 'numeric', 'min:0'],
        ]);
        $byCode = collect($f['rows'])->mapWithKeys(fn ($r) => [mb_strtoupper(trim($r['code'])) => (float) $r['cost']]);
        $items = Item::whereIn(DB::raw('UPPER(code)'), $byCode->keys()->all())->get(['id', 'code']);
        $costs = $items->mapWithKeys(fn (Item $i) => [$i->id => $byCode[mb_strtoupper($i->code)]])->all();
        $unknown = $byCode->keys()->diff($items->map(fn ($i) => mb_strtoupper($i->code)))->values();
        if ($costs === []) {
            throw ValidationException::withMessages(['rows' => 'Tidak ada kode barang yang ditemukan di Master Produk.']);
        }
        $journal = $this->valuation->revalueMany($costs, $request->user(), $f['reason']);

        return response()->json(['data' => ['changed' => count($costs), 'unknown' => $unknown, 'journal_id' => $journal?->id, 'journal_number' => $journal?->number]]);
    }

    // ── journals ──────────────────────────────────────────────────────────

    public function journals(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'source' => ['nullable', Rule::in(AccJournal::SOURCES)], 'account_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $q = AccJournal::query()->with('creator:id,name')
            ->when($f['source'] ?? null, fn ($x, $v) => $x->where('source', $v))
            ->when($f['from'] ?? null, fn ($x, $v) => $x->whereDate('date', '>=', $v))
            ->when($f['to'] ?? null, fn ($x, $v) => $x->whereDate('date', '<=', $v))
            ->when($f['account_id'] ?? null, fn ($x, $v) => $x->whereHas('lines', fn ($l) => $l->where('account_id', $v)));
        foreach (preg_split('/\s+/', trim((string) ($f['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $q->where(fn ($x) => $x->where('number', 'like', "%{$w}%")->orWhere('description', 'like', "%{$w}%")
                ->orWhereHas('lines.item', fn ($i) => $i->where('code', 'like', "%{$w}%")));
        }
        $page = $q->orderByDesc('date')->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 30));

        return response()->json([
            'data' => collect($page->items())->map(fn (AccJournal $j) => $this->journalRow($j)),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    private function journalRow(AccJournal $j): array
    {
        return ['id' => $j->id, 'number' => $j->number, 'date' => $j->date?->toDateString(), 'source' => $j->source, 'description' => $j->description,
            'total' => (float) $j->total, 'reference' => $this->reference($j), 'reversal_of_id' => $j->reversal_of_id, 'reversed_by_id' => $j->reversed_by_id,
            'created_by' => $j->creator?->name, 'created_at' => $j->created_at?->toIso8601String()];
    }

    /** the document a journal came from, as a link the screen can open */
    private function reference(AccJournal $j): ?array
    {
        if (! $j->reference_type || ! $j->reference_id) {
            return null;
        }
        $ref = $j->reference;

        return match (true) {
            $ref instanceof \App\Models\Ri => ['label' => "RI {$ref->no_ri}", 'to' => "/ri/{$ref->id}"],
            $ref instanceof \App\Models\Npbg => ['label' => "DO {$ref->no_npbg}", 'to' => "/npbg/{$ref->id}"],
            $ref instanceof \App\Models\StockTransfer => ['label' => "Transfer {$ref->number}", 'to' => "/stock-transfers/{$ref->id}"],
            $ref instanceof Item => ['label' => $ref->code, 'to' => null],
            $ref !== null && isset($ref->number) => ['label' => (string) $ref->number, 'to' => null],
            default => ['label' => class_basename($j->reference_type)." #{$j->reference_id}", 'to' => null],
        };
    }

    public function journal(int $id): JsonResponse
    {
        $this->ready();
        $j = AccJournal::with(['lines.account:id,code,name', 'lines.item:id,code,description', 'creator:id,name', 'reversalOf:id,number', 'reversedBy:id,number'])->findOrFail($id);

        return response()->json(['data' => $this->journalRow($j) + [
            'reversal_of' => $j->reversalOf?->number, 'reversed_by' => $j->reversedBy?->number,
            'lines' => $j->lines->map(fn (AccJournalLine $l) => ['id' => $l->id, 'account_id' => $l->account_id, 'account' => $l->account ? "{$l->account->code} {$l->account->name}" : null,
                'debit' => (float) $l->debit, 'credit' => (float) $l->credit, 'item' => $l->item ? "{$l->item->code} {$l->item->description}" : null,
                'dimension' => $l->dimension, 'memo' => $l->memo]),
            'can_reverse' => request()->user()?->hasPermission('accounting.journal') && ! $j->reversed_by_id && in_array($j->source, ['MANUAL'], true),
        ]]);
    }

    /** POST /accounting/journals {date, description, lines: [{account_id, debit, credit, memo, dimension}]} — a general journal */
    public function storeJournal(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate([
            'date' => ['required', 'date'], 'description' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'integer'], 'lines.*.debit' => ['nullable', 'numeric', 'min:0'], 'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'], 'lines.*.dimension' => ['nullable', 'string', 'max:120'],
        ]);
        if (Carbon::parse($f['date'])->isAfter(now()->endOfDay())) {
            throw ValidationException::withMessages(['date' => 'Tanggal jurnal tidak boleh di masa depan.']);
        }
        $j = $this->journals->post('MANUAL', $f['date'], $f['description'], $f['lines'], null, $request->user());

        return $this->journal($j->id)->setStatusCode(201);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $back = $this->journals->reverse(AccJournal::findOrFail($id), $request->user(), $f['reason']);

        return $this->journal($back->id);
    }

    // ── reports ───────────────────────────────────────────────────────────

    /** GET /accounting/trial-balance?from=&to= — per account: balance before, debit and credit of the period, balance after */
    public function trialBalance(Request $request): JsonResponse
    {
        $this->ready();
        [$from, $to] = $this->period($request);
        $sum = fn ($q) => $q->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')->groupBy('acc_journal_lines.account_id')
            ->selectRaw('acc_journal_lines.account_id, SUM(acc_journal_lines.debit) d, SUM(acc_journal_lines.credit) c');
        $before = $sum(AccJournalLine::query()->where('j.date', '<', $from))->get()->keyBy('account_id');
        $during = $sum(AccJournalLine::query()->whereBetween('j.date', [$from, $to]))->get()->keyBy('account_id');
        $rows = AccAccount::orderBy('code')->get()->map(function (AccAccount $a) use ($before, $during) {
            $sign = $a->debitNormal() ? 1 : -1;
            $open = $sign * ((float) ($before[$a->id]->d ?? 0) - (float) ($before[$a->id]->c ?? 0));
            $d = (float) ($during[$a->id]->d ?? 0);
            $c = (float) ($during[$a->id]->c ?? 0);

            return ['account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type, 'is_header' => $a->is_header, 'parent_id' => $a->parent_id,
                'opening' => round($open, 2), 'debit' => round($d, 2), 'credit' => round($c, 2), 'closing' => round($open + $sign * ($d - $c), 2)];
        })->filter(fn ($r) => $r['is_header'] || $r['opening'] != 0 || $r['debit'] != 0 || $r['credit'] != 0)->values();

        return response()->json(['data' => ['from' => $from, 'to' => $to, 'rows' => $rows,
            'debit' => round($rows->sum('debit'), 2), 'credit' => round($rows->sum('credit'), 2)]]);
    }

    /** GET /accounting/ledger?account_id=&from=&to= — the lines of one account with its running balance */
    public function ledger(Request $request): JsonResponse
    {
        $this->ready();
        $f = $request->validate(['account_id' => ['required', 'integer', 'exists:acc_accounts,id']]);
        [$from, $to] = $this->period($request);
        $a = AccAccount::findOrFail($f['account_id']);
        $sign = $a->debitNormal() ? 1 : -1;
        $base = fn () => AccJournalLine::query()->join('acc_journals as j', 'j.id', '=', 'acc_journal_lines.journal_id')->where('acc_journal_lines.account_id', $a->id);
        $o = $base()->where('j.date', '<', $from)->selectRaw('COALESCE(SUM(debit), 0) d, COALESCE(SUM(credit), 0) c')->first();
        $balance = $sign * ((float) $o->d - (float) $o->c);
        $opening = round($balance, 2);
        $lines = $base()->whereBetween('j.date', [$from, $to])->leftJoin('items', 'items.id', '=', 'acc_journal_lines.item_id')
            ->orderBy('j.date')->orderBy('j.id')->orderBy('acc_journal_lines.id')->limit(5000)
            ->get(['acc_journal_lines.*', 'j.number', 'j.date', 'j.description', 'j.source', 'items.code as item_code'])
            ->map(function ($l) use (&$balance, $sign) {
                $balance += $sign * ((float) $l->debit - (float) $l->credit);

                return ['journal_id' => (int) $l->journal_id, 'number' => $l->number, 'date' => substr((string) $l->date, 0, 10), 'source' => $l->source,
                    'description' => $l->description, 'item' => $l->item_code, 'dimension' => $l->dimension, 'memo' => $l->memo,
                    'debit' => (float) $l->debit, 'credit' => (float) $l->credit, 'balance' => round($balance, 2)];
            });

        return response()->json(['data' => ['account' => $this->account($a), 'from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => round($balance, 2), 'lines' => $lines]]);
    }

    /** @return array{0:string, 1:string} the period asked, this month by default */
    private function period(Request $request): array
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        return [Carbon::parse($f['from'] ?? now()->startOfMonth())->toDateString(), Carbon::parse($f['to'] ?? now())->toDateString()];
    }
}
