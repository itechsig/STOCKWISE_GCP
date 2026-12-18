<?php

namespace App\Services;

use App\Support\RiSerials;
use App\Support\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The serial numbers of an item still in the warehouse, from both sides kept in step:
 *   Accurate: a serial whose history (SNHISTORY, +1 in / −1 out) sums above zero;
 *   STOCKWISE: after that, the last thing that happened to it: received by an RI made here = in, given out by an
 *   NPBG made here = out. One that came back is in stock again. Used goods back (RI BEKAS) are no stock: not counted.
 * One serial = one unit (Accurate keeps QUANTITY 1 per serial, a pack range included).
 */
class SerialStock
{
    /** SUM(h.SNSIGN * h.QUANTITY), Accurate's upper-case columns quoted by the driver (PostgreSQL folds unquoted names to lower case). */
    private static function net(): string
    {
        $g = DB::getQueryGrammar();

        return "SUM({$g->wrap('h.SNSIGN')} * {$g->wrap('h.QUANTITY')})";
    }

    /**
     * @return list<array{serial:string, source:string, expired:?string}>
     */
    public function available(string $code, ?int $exceptNpbgId = null, ?int $exceptRequestId = null): array
    {
        $in = array_filter($this->states($code, $exceptNpbgId), fn ($r) => $r['status'] === 'IN_STOCK');
        // held by an Item Request still open (picked while verifying); the request being worked on keeps its own
        foreach (self::held($code, $exceptRequestId) as $s) {
            unset($in[self::key($s)]);
        }

        return array_values(array_map(fn ($r) => ['serial' => $r['serial'], 'source' => $r['source'], 'expired' => $r['expired']], $in));
    }

    /** Units on hand whose serial number is recorded nowhere (old stock received without them): these may be typed from the label.
     * $leaving: units whose serials are written but that are still on hand (the lines before this one in the same serah terima). */
    public function unrecorded(string $code, ?int $exceptNpbgId = null, float $leaving = 0): int
    {
        $onHand = (float) DB::table('inventory as v')->join('items as i', 'i.id', '=', 'v.item_id')->where('i.code', $code)->sum('v.actual_qty');
        $recorded = count(array_filter($this->states($code, $exceptNpbgId), fn ($r) => $r['status'] === 'IN_STOCK'));

        return max(0, (int) floor($onHand - $leaving + 0.0001) - $recorded);
    }

    /**
     * Every serial known for an item and whether it is in or out, by the last thing that happened to it.
     *
     * @return array<string, array<string, mixed>> by key()
     */
    private function states(string $code, ?int $exceptNpbgId = null): array
    {
        $rows = [];
        if (Schema::hasTable('accurate_serialnumbers') && Schema::hasTable('accurate_snhistory')) {
            $acc = DB::table('accurate_serialnumbers as s')->leftJoin('accurate_snhistory as h', 'h.SNID', '=', 's.SNID')
                ->where('s.ITEMNO', $code)->groupBy('s.SNID', 's.SERIALNUMBER', 's.EXPIREDDATE')->orderBy('s.SERIALNUMBER')
                ->get(['s.SERIALNUMBER as serial', 's.EXPIREDDATE as expired', DB::raw('COALESCE('.self::net().', 0) as net')]);
            foreach ($acc as $r) {
                $rows[self::key((string) $r->serial)] = self::row((string) $r->serial, ['expired' => $r->expired ? substr((string) $r->expired, 0, 10) : null,
                    'status' => (float) $r->net > 0 ? 'IN_STOCK' : 'OUT']);
            }
        }
        $events = [];
        $ri = DB::table('ri')->whereNull('accurate_synced_at')->where('kode_barang', $code)->whereNotNull('no_seri')
            ->where(fn ($q) => $q->whereNull('sumber')->orWhere('sumber', '!=', 'BEKAS'))->orderBy('id')->get(['id', 'no_seri', 'no_ri', 'tgl_ri', 'created_at']);
        foreach ($ri as $r) {
            $events[] = ['at' => (string) $r->created_at, 'out' => 0, 'id' => (int) $r->id, 'text' => $r->no_seri,
                'set' => ['status' => 'IN_STOCK', 'in_doc' => $r->no_ri, 'in_date' => $r->tgl_ri ? substr((string) $r->tgl_ri, 0, 10) : null, 'out_doc' => null, 'out_date' => null, 'out_to' => null]];
        }
        // an NPBG of a request is made when the goods are prepared: they leave at its serah terima
        $handed = DB::table('item_request_fulfillment_lines as fl')->join('item_request_fulfillments as f', 'f.id', '=', 'fl.item_request_fulfillment_id')
            ->whereNotNull('fl.npbg_id')->groupBy('fl.npbg_id')->selectRaw('fl.npbg_id, MAX(f.handed_at) as handed_at');
        $npbg = DB::table('npbg as n')->leftJoinSub($handed, 'h', 'h.npbg_id', '=', 'n.id')->whereNull('n.accurate_synced_at')->where('n.kode_barang', $code)->whereNotNull('n.no_seri')
            ->when($exceptNpbgId, fn ($q, $id) => $q->where('n.id', '!=', $id))->orderBy('n.id')
            ->get(['n.id', 'n.no_seri', 'n.no_npbg', 'n.tgl_npbg', 'n.pelanggan', 'n.peminta', 'n.created_at', 'n.updated_at', 'h.npbg_id as of_request', 'h.handed_at']);
        foreach ($npbg as $n) {
            // (its serials are written just before handed_at, in the same transaction)
            $events[] = ['at' => (string) ($n->of_request ? ($n->handed_at ?? $n->updated_at) : $n->created_at), 'out' => 1, 'id' => (int) $n->id, 'text' => $n->no_seri,
                'set' => ['status' => 'OUT', 'out_doc' => $n->no_npbg, 'out_date' => $n->tgl_npbg ? substr((string) $n->tgl_npbg, 0, 10) : null, 'out_to' => $n->peminta ?: $n->pelanggan]];
        }
        // sent back to the vendor (Purchase Return): its serials are written when it is sent
        if (SchemaCache::hasColumn('purchase_return_lines', 'serials')) {
            $back = DB::table('purchase_return_lines as l')->join('purchase_returns as p', 'p.id', '=', 'l.purchase_return_id')->where('l.kode_barang', $code)->whereNotNull('l.serials')
                ->orderBy('l.id')->get(['l.id', 'l.serials', 'l.updated_at', 'p.sent_at', 'p.number', 'p.vendor']);
            foreach ($back as $b) {
                $at = (string) ($b->sent_at ?? $b->updated_at);
                $events[] = ['at' => $at, 'out' => 1, 'id' => (int) $b->id, 'text' => $b->serials,
                    'set' => ['status' => 'OUT', 'out_doc' => $b->number, 'out_date' => substr($at, 0, 10), 'out_to' => $b->vendor]];
            }
        }
        // gone when a count or an adjustment lowered the stock; back again by its reversal
        if (SchemaCache::hasColumn('stock_adjustments', 'serials')) {
            $adjusted = DB::table('stock_adjustments as a')->join('items as i', 'i.id', '=', 'a.item_id')
                ->leftJoin('stock_adjustment_lines as l', 'l.id', '=', 'a.stock_adjustment_line_id')->leftJoin('stock_adjustment_docs as d', 'd.id', '=', 'l.stock_adjustment_doc_id')
                ->leftJoin('stock_opname_items as oi', 'oi.id', '=', 'a.stock_opname_item_id')->leftJoin('stock_opnames as o', 'o.id', '=', 'oi.stock_opname_id')
                ->where('i.code', $code)->whereNotNull('a.serials')->orderBy('a.id')
                ->get(['a.id', 'a.serials', 'a.difference', 'a.created_at', 'd.number as doc', 'o.number as opname']);
            foreach ($adjusted as $a) {
                $doc = $a->doc ?? $a->opname;
                $date = substr((string) $a->created_at, 0, 10);
                $out = (float) $a->difference < 0;
                // in the order they were posted (a reversal may come within the same second)
                $events[] = ['at' => (string) $a->created_at, 'out' => 1, 'id' => (int) $a->id, 'text' => $a->serials,
                    'set' => $out ? ['status' => 'OUT', 'lost' => true, 'out_doc' => $doc, 'out_date' => $date, 'out_to' => null]
                        : ['status' => 'IN_STOCK', 'in_doc' => $doc, 'in_date' => $date, 'out_doc' => null, 'out_date' => null, 'out_to' => null]];
            }
        }
        usort($events, fn ($a, $b) => [$a['at'], $a['out'], $a['id']] <=> [$b['at'], $b['out'], $b['id']]);
        foreach ($events as $e) {
            foreach (RiSerials::split($e['text']) as $sn) {
                $k = self::key($sn);
                $rows[$k] = array_merge($rows[$k] ?? self::row($sn, ['source' => 'RI']), ['lost' => false], $e['set']);
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private static function row(string $serial, array $fields): array
    {
        return $fields + ['serial' => trim($serial), 'status' => 'IN_STOCK', 'source' => 'ACCURATE', 'expired' => null,
            'in_doc' => null, 'in_date' => null, 'out_doc' => null, 'out_date' => null, 'out_to' => null, 'request' => null];
    }

    /** serials of this item picked on the lines of open Item Requests (verified, not finished / rejected / cancelled) */
    public static function held(string $code, ?int $exceptRequestId = null): array
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn('item_request_lines', 'serials');
        if (! $hasColumn) {
            return [];
        }
        $rows = DB::table('item_request_lines as l')->join('item_requests as r', 'r.id', '=', 'l.item_request_id')
            ->where('l.kode_barang', $code)->whereNotNull('l.serials')->whereNull('l.closed_at')
            ->whereNotIn('r.status', ['SELESAI', 'DITOLAK', 'DIBATALKAN'])
            ->when($exceptRequestId, fn ($q, $id) => $q->where('r.id', '!=', $id))
            ->pluck('l.serials');

        return $rows->flatMap(fn ($t) => RiSerials::split($t))->all();
    }

    /**
     * The serials picked for an item going out: one per unit (a whole quantity), each once, each still in stock.
     * $allowTyped (the handover): units on hand without a recorded serial (old stock) go out with the one read from
     * the label, unless it is known to be out or held by another request.
     *
     * @return list<string>
     */
    public function pick(string $code, float $qty, array $picked, ?int $exceptNpbgId = null, string $field = 'serials', ?int $exceptRequestId = null, bool $allowTyped = false, float $leaving = 0): array
    {
        $list = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $picked), fn ($s) => $s !== ''));
        if (floor($qty) !== $qty) {
            throw ValidationException::withMessages([$field => "{$code} memakai nomor seri: jumlah harus bulat."]);
        }
        if (count($list) !== (int) $qty) {
            throw ValidationException::withMessages([$field => "{$code} memakai nomor seri: pilih ".(int) $qty.' nomor seri (sekarang '.count($list).').']);
        }
        if ($twice = RiSerials::firstRepeated($list)) {
            throw ValidationException::withMessages([$field => "Nomor seri {$twice} dipilih lebih dari sekali."]);
        }
        $stock = collect($this->available($code, $exceptNpbgId, $exceptRequestId))->keyBy(fn ($s) => self::key($s['serial']));
        $missing = collect($list)->reject(fn ($s) => $stock->has(self::key($s)))->values();
        if ($allowTyped && $missing->isNotEmpty()) {
            if ($bad = $missing->first(fn ($s) => str_contains($s, ';'))) {
                throw ValidationException::withMessages([$field => "{$code}: nomor seri tidak boleh berisi tanda titik koma ({$bad})."]);
            }
            // one written off by a count may turn up again: its label can be typed for a unit found back
            $known = array_filter($this->states($code, $exceptNpbgId), fn ($r) => ! ($r['lost'] ?? false)) + array_flip(array_map(self::key(...), self::held($code, $exceptRequestId)));
            $typed = $missing->reject(fn ($s) => isset($known[self::key($s)]));
            // never less than what the recorded ones cannot cover
            $room = max($this->unrecorded($code, $exceptNpbgId, $leaving), count($list) - $stock->count());
            if ($typed->count() > $room && $typed->count() === $missing->count()) {
                throw ValidationException::withMessages([$field => "{$code}: ".($room > 0 ? "hanya {$room} unit di stok yang nomor serinya belum tercatat" : 'semua unit di stok sudah tercatat nomor serinya').', pilih dari daftar: '.$typed->take(5)->implode(', ').' tidak ada di stok.']);
            }
            $missing = $missing->reject(fn ($s) => ! isset($known[self::key($s)]))->values();
        }
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([$field => "{$code}: nomor seri tidak ada di stok / sudah keluar: ".$missing->take(5)->implode(', ').'.']);
        }

        return $list;
    }

    /**
     * The serials of the units no longer there when the stock is lowered by $qty (a count, an adjustment): those recorded
     * and free now. A unit without a recorded serial has none to give, so fewer may be picked — never so few that more
     * serials than units stay in stock.
     *
     * @return list<string>
     */
    public function lost(string $code, float $qty, array $picked, string $field = 'serials'): array
    {
        $list = array_values(array_filter(array_map(fn ($s) => trim((string) $s), $picked), fn ($s) => $s !== ''));
        if ($twice = RiSerials::firstRepeated($list)) {
            throw ValidationException::withMessages([$field => "Nomor seri {$twice} dipilih lebih dari sekali."]);
        }
        $most = (int) ceil($qty - 0.0001);
        $least = max(0, $most - $this->unrecorded($code));
        if (count($list) < $least || count($list) > $most) {
            throw ValidationException::withMessages([$field => "{$code} memakai nomor seri: pilih ".($least === $most ? $most : "{$least} sampai {$most}").' nomor seri yang tidak ada lagi (sekarang '.count($list).').']);
        }
        $stock = collect($this->available($code))->keyBy(fn ($s) => self::key($s['serial']));
        $missing = collect($list)->reject(fn ($s) => $stock->has(self::key($s)));
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([$field => "{$code}: nomor seri tidak ada di stok atau sedang dipesan: ".$missing->take(5)->implode(', ').'.']);
        }

        return $list;
    }

    /**
     * Of the serials document $doc wrote off, those still off because of it (its reversal brings them back).
     *
     * @return list<string>
     */
    public function stillLost(string $code, ?string $serials, string $doc): array
    {
        $states = $this->states($code);

        return array_values(array_filter(RiSerials::split($serials), fn ($s) => ($states[self::key($s)]['lost'] ?? false) && $states[self::key($s)]['out_doc'] === $doc));
    }

    /**
     * One after the other for whoever takes serials of these items, until the transaction ends.
     * Not FOR UPDATE: a receipt holding the stock row writes its movement against the item, the two would block each other.
     */
    public static function lock(array $codes): void
    {
        if ($codes !== []) {
            \App\Models\Item::whereIn('code', $codes)->orderBy('id')->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->get(['id']);
        }
    }

    /**
     * A receipt of an item with serial numbers: every unit has its own, and none is still in the warehouse.
     *
     * @param  list<string>  $serials
     */
    public function checkReceived(?\App\Models\Item $item, array $serials, string $label): void
    {
        if (! $item?->manage_sn) {
            return;
        }
        if ($serials === []) {
            throw ValidationException::withMessages(['serials' => "{$label} memakai nomor seri: isi nomor seri setiap unit yang diterima."]);
        }
        $states = $this->states($item->code);
        $here = array_values(array_filter($serials, fn ($s) => ($states[self::key($s)]['status'] ?? null) === 'IN_STOCK'));
        if ($here !== []) {
            $doc = $states[self::key($here[0])]['in_doc'];
            throw ValidationException::withMessages(['serials' => "{$label}: nomor seri ".implode(', ', array_slice($here, 0, 5)).' masih ada di stok'.($doc ? " (RI {$doc})" : '').', tidak bisa diterima lagi.']);
        }
    }

    /** item codes of these that go out by serial number (none until the Master Barang has the flag) */
    public static function managedCodes(iterable $codes): array
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn('items', 'manage_sn');
        $codes = collect($codes)->filter()->unique()->values();
        if (! $hasColumn || $codes->isEmpty()) {
            return [];
        }

        return \App\Models\Item::whereIn('code', $codes)->where('manage_sn', true)->pluck('code')->all();
    }

    /**
     * Every serial number known for an item and where it is now: in stock, held by an open Item Request
     * (picked while verifying), or out (an NPBG made here, or Accurate's history at zero).
     *
     * @return list<array<string, mixed>>
     */
    public function ledger(string $code): array
    {
        $rows = $this->states($code);
        if (Schema::hasColumn('item_request_lines', 'serials')) {
            $held = DB::table('item_request_lines as l')->join('item_requests as r', 'r.id', '=', 'l.item_request_id')
                ->where('l.kode_barang', $code)->whereNotNull('l.serials')->whereNull('l.closed_at')
                ->whereNotIn('r.status', ['SELESAI', 'DITOLAK', 'DIBATALKAN'])->get(['l.serials', 'r.id', 'r.number', 'r.requester_name']);
            foreach ($held as $h) {
                foreach (RiSerials::split($h->serials) as $sn) {
                    if (($rows[self::key($sn)]['status'] ?? null) === 'IN_STOCK') {
                        $rows[self::key($sn)] = array_merge($rows[self::key($sn)], ['status' => 'HELD', 'request' => ['id' => (int) $h->id, 'number' => $h->number, 'requester' => $h->requester_name]]);
                    }
                }
            }
        }
        $order = ['IN_STOCK' => 0, 'HELD' => 1, 'OUT' => 2];
        $list = array_values($rows);
        usort($list, fn ($a, $b) => [$order[$a['status']], $a['serial']] <=> [$order[$b['status']], $b['serial']]);

        return $list;
    }

    public static function key(string $serial): string
    {
        return mb_strtoupper(trim($serial));
    }
}
