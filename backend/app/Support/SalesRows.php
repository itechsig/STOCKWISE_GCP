<?php

namespace App\Support;

use App\Services\Mrp\MrpQty;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The rows of a Sales Quotation or Sales Order: items, and between them sections (SECT), subsections (GROUP) and notes
 * (NOTE) that are never counted. A section runs up to the next section, a subsection up to the next subsection or section. An item may be optional: outside the total, the warehouse and Sales Information until it is selected.
 * hide_prices / hide_composition only change what the customer's document prints; the prices stay stored and every
 * STOCKWISE page shows them.
 *
 * The models' lines() gives what counts, rows() everything in its order.
 */
final class SalesRows
{
    public const SECTION = 'SECT';

    public const GROUP = 'GROUP';

    public const NOTE = 'NOTE';

    public const TEXTS = [self::SECTION, self::GROUP, self::NOTE];

    public const NAMES = [self::SECTION => 'Section', self::GROUP => 'Subsection', self::NOTE => 'Note'];

    /** Until migration 2026_12_23_140000 has run there are only items, each counted. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('sales_order_lines', 'hide_composition');
    }

    /** keeps the items that count (a query, or a relation) */
    public static function counted($query)
    {
        return self::ready() ? $query->whereNotIn('line_type', self::TEXTS)->where(fn ($q) => $q->where('is_optional', false)->orWhere('optional_selected', true)) : $query;
    }

    public static function isText(object $row): bool
    {
        return in_array($row->line_type ?? null, self::TEXTS, true);
    }

    public static function isCounted(object $row): bool
    {
        return ! self::isText($row) && (! ($row->is_optional ?? false) || ($row->optional_selected ?? false));
    }

    /** @return array<string, array<int, mixed>> the rules every form shares */
    public static function rules(): array
    {
        return [
            'lines.*.line_type' => ['nullable', Rule::in(['ITEM', 'FREE', 'TEXT', ...self::TEXTS])],
            'lines.*.qty' => [self::requiredForItems()],
            'lines.*.optional' => ['nullable', 'boolean'],
            'lines.*.selected' => ['nullable', 'boolean'],
            'lines.*.hide_prices' => ['nullable', 'boolean'],
            'lines.*.hide_composition' => ['nullable', 'boolean'],
        ];
    }

    public static function requiredForItems(): string
    {
        return 'required_unless:lines.*.line_type,'.implode(',', self::TEXTS);
    }

    /** A section, subsection or note as it is stored; null for an item. */
    public static function text(array $l, int $i): ?array
    {
        $type = $l['line_type'] ?? null;
        if (! in_array($type, self::TEXTS, true)) {
            return null;
        }
        if (! self::ready()) {
            throw ValidationException::withMessages(["lines.{$i}.line_type" => 'Section, Subsection dan Note belum bisa dipakai: migrasi database belum dijalankan.']);
        }
        $text = mb_substr(trim((string) ($l['description'] ?? '')), 0, 400);
        if ($text === '') {
            throw ValidationException::withMessages(["lines.{$i}.description" => $type === self::NOTE ? 'Isi catatannya, atau hapus barisnya.' : 'Isi judul '.strtolower(self::NAMES[$type]).'.']);
        }
        $flags = self::flags($l);

        return ['line_type' => $type, 'item_id' => null, 'item_code' => null, 'description' => $text, 'qty' => '0', 'unit' => null, 'unit_ratio' => '1', 'base_qty' => '0', 'base_unit' => null,
            'price' => '0', 'discount_pct' => '0', 'line_total' => '0', 'note' => null, 'sort' => $i, 'is_optional' => false, 'optional_selected' => false,
            'hide_prices' => $type !== self::NOTE && $flags['hide_prices'], 'hide_composition' => $type !== self::NOTE && $flags['hide_composition']];
    }

    /** @return array<string, bool> the switches of an item, as columns (none until the migration has run) */
    public static function flags(array $l): array
    {
        $on = fn (string $k) => filter_var($l[$k] ?? false, FILTER_VALIDATE_BOOLEAN);

        return self::ready() ? ['is_optional' => $on('optional'), 'optional_selected' => $on('optional') && $on('selected'),
            'hide_prices' => $on('hide_prices'), 'hide_composition' => $on('hide_composition')] : [];
    }

    /** @return array<string, mixed> what the pages read of a row */
    public static function read(object $row): array
    {
        return ['optional' => (bool) ($row->is_optional ?? false), 'selected' => (bool) ($row->optional_selected ?? false),
            'hide_prices' => (bool) ($row->hide_prices ?? false), 'hide_composition' => (bool) ($row->hide_composition ?? false)];
    }

    /** @return list<array<int, mixed>> for the fingerprint of an approved quotation; empty when it only has plain items */
    public static function fingerprint(iterable $rows): array
    {
        $rows = collect($rows);
        $plain = $rows->every(fn ($r) => ! self::isText($r) && ! array_filter(self::read($r)));

        return $plain ? [] : $rows->map(fn ($r) => [$r->line_type, self::isText($r) ? $r->description : null, ...array_values(self::read($r))])->values()->all();
    }

    /**
     * The rows as the customer's document prints them, in order:
     *   _row      SECT / GROUP / NOTE; an item has none and carries its number (no)
     *   _hide     what is left blank of an item (its value stays: sums need it)
     *   _skip     inside a section or subsection that hides its composition: not printed
     *   group_amount  total of a section or subsection; null for a subsection in a section that hides its prices
     *   amount    null for an optional item not selected: it is not in the total
     *
     * @return list<array<string, mixed>>
     */
    public static function forDocument(iterable $rows): array
    {
        $out = [];
        $section = $group = null; // index in $out of the section and the subsection the rows are in
        $on = function (?int $at, string $flag) use (&$out) {
            return $at !== null && $out[$at]['_flags'][$flag];
        };
        $no = 0;
        foreach ($rows as $r) {
            if (self::isText($r)) {
                if ($r->line_type === self::SECTION) {
                    $section = null;
                }
                if ($r->line_type !== self::NOTE) {
                    $group = null;
                }
                $out[] = ['_row' => $r->line_type, '_item' => null, 'no' => null, 'description' => $r->description, 'group_amount' => $r->line_type === self::NOTE ? null : 0.0,
                    '_hide' => $r->line_type === self::GROUP && $on($section, 'hide_prices') ? ['group_amount'] : [],
                    '_skip' => $on($section, 'hide_composition') || $on($group, 'hide_composition'), '_flags' => self::read($r)];
                if ($r->line_type === self::SECTION) {
                    $section = count($out) - 1;
                } elseif ($r->line_type === self::GROUP) {
                    $group = count($out) - 1;
                }

                continue;
            }
            $f = self::read($r);
            $counted = self::isCounted($r);
            foreach (array_filter([$section, $group], fn ($at) => $counted && $at !== null) as $at) {
                $out[$at]['group_amount'] = round($out[$at]['group_amount'] + (float) $r->line_total, 2);
            }
            $skip = $on($section, 'hide_composition') || $on($group, 'hide_composition');
            $hide = [
                ...($f['hide_composition'] ? ['item_code', 'item', 'qty', 'unit', 'price', 'discount', 'note'] : []),
                ...($f['hide_prices'] || $on($section, 'hide_prices') || $on($group, 'hide_prices') ? ['price', 'discount', 'amount'] : []),
            ];
            $out[] = ['_row' => null, '_item' => $r->item_id, 'no' => $skip ? null : ++$no, 'kind' => $r->line_type ?? 'ITEM', 'section' => $r->section ?? $out[$section ?? $group ?? -1]['description'] ?? null, 'item_code' => $r->item_code,
                'description' => $r->description.($counted ? '' : ' (Opsional, belum termasuk total)'), 'qty' => $r->qty, 'unit' => $r->unit, 'price' => $r->price,
                'discount' => $r->discount_pct, 'amount' => $counted ? $r->line_total : null, 'note' => $r->note, '_hide' => array_values(array_unique($hide)), '_skip' => $skip, '_flags' => $f];
        }

        return array_map(fn ($r) => array_diff_key(in_array('group_amount', $r['_hide'], true) ? ['group_amount' => null] + $r : $r, ['_flags' => 1]), $out);
    }

    /** What a save changed, for the activity: rows added / removed, quantities and prices, and the switches. */
    public static function changes(iterable $before, iterable $after): ?string
    {
        $index = function (iterable $rows) {
            $out = [];
            $seen = [];
            foreach ($rows as $r) {
                $name = self::isText($r) ? self::NAMES[$r->line_type].' "'.mb_strimwidth((string) $r->description, 0, 40, '…').'"' : ($r->item_code ?: mb_strimwidth((string) $r->description, 0, 40, '…'));
                $n = $seen[$name] = ($seen[$name] ?? 0) + 1;
                $out[$n > 1 ? "{$name} ({$n})" : $name] = $r;
            }

            return $out;
        };
        $a = $index($before);
        $b = $index($after);
        $said = [];
        foreach (['Ditambah' => array_diff_key($b, $a), 'Dihapus' => array_diff_key($a, $b)] as $label => $rows) {
            if ($rows) {
                $said[] = "{$label}: ".implode(', ', array_keys($rows));
            }
        }
        $money = fn ($v) => number_format((float) $v, 2, ',', '.');
        $switches = [];
        foreach ($b as $name => $r) {
            $old = $a[$name] ?? null;
            if ($old && ! self::isText($r)) {
                if ((float) $old->qty !== (float) $r->qty || $old->unit !== $r->unit) {
                    $said[] = "{$name}: ".MrpQty::show($old->qty)." {$old->unit} → ".MrpQty::show($r->qty)." {$r->unit}";
                }
                if ((float) $old->price !== (float) $r->price || (float) $old->discount_pct !== (float) $r->discount_pct) {
                    $said[] = "{$name}: Rp {$money($old->price)} → Rp {$money($r->price)}".((float) $r->discount_pct ? ' − '.MrpQty::show($r->discount_pct).'%' : '');
                }
            }
            $was = $old ? self::read($old) : ['optional' => false, 'selected' => false, 'hide_prices' => false, 'hide_composition' => false];
            $is = self::read($r);
            foreach (['optional' => ['Opsional', 'Tidak opsional lagi'], 'selected' => ['Opsional dipilih', 'Opsional tidak dipilih'], 'hide_prices' => ['Harga disembunyikan', 'Harga ditampilkan'], 'hide_composition' => ['Komposisi disembunyikan', 'Komposisi ditampilkan']] as $k => [$on, $off]) {
                if ($was[$k] !== $is[$k] && ! ($k === 'selected' && ! $is['optional'])) {
                    $switches[$is[$k] ? $on : $off][] = $name;
                }
            }
        }
        foreach ($switches as $label => $names) {
            $said[] = "{$label}: ".implode(', ', $names);
        }

        return $said ? implode(' · ', $said) : null;
    }
}
