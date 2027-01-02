<?php

namespace App\Support\Printing;

use Illuminate\Validation\ValidationException;

/**
 * The layout of a print design: checked and kept to what TemplateRenderer draws (see there), and the standard
 * layout a new design starts from (Accurate's "Layout" choice: Standar or Kosong).
 */
final class PrintLayout
{
    /** paper in mm, portrait */
    public const PAPERS = ['A3' => [297, 420], 'A4' => [210, 297], 'A5' => [148, 210]];

    public const FONTS = [
        'Arial' => 'Arial,Helvetica,sans-serif',
        'Calibri' => 'Calibri,Carlito,Arial,sans-serif',
        'Tahoma' => 'Tahoma,Verdana,sans-serif',
        'Times New Roman' => '"Times New Roman",Times,serif',
        'Courier New' => '"Courier New",Courier,monospace',
    ];

    public const TYPES = ['text', 'image', 'line', 'rect', 'table', 'barcode', 'grid'];

    public const MAX_GRID = 60; // rows of a free table, and its columns at most 20

    public const MAX_ELEMENTS = 300;

    /** one image of a design (base64 counts ~4/3 of the file) */
    public const MAX_IMAGE_CHARS = 700_000;

    /** $trusted: made by the server (a user's signature, the logo), not uploaded in a design */
    public static function validImage(string $src, bool $trusted = false): bool
    {
        return (bool) preg_match('#^data:image/(png|jpeg|jpg|gif|webp);base64,[A-Za-z0-9+/=]+$#', $src) && strlen($src) <= ($trusted ? 5_000_000 : self::MAX_IMAGE_CHARS);
    }

    /** a formula of an element that does not parse: refused with where it is */
    private static function checkFormula(string $text, string $where, bool $template): void
    {
        try {
            foreach ($template ? PrintExpression::parts($text) : [$text] as $f) {
                if (trim($f) !== '') {
                    PrintExpression::check(trim($f));
                }
            }
        } catch (ExpressionError $e) {
            throw ValidationException::withMessages(['layout' => "{$where}: ".$e->getMessage()]);
        }
    }

    /** The layout as sent by the designer, checked: what is unknown is dropped, numbers kept inside the page. */
    public static function normalize(mixed $layout, array $fieldKeys): array
    {
        if (! is_array($layout) || ! is_array($layout['page'] ?? null) || ! is_array($layout['elements'] ?? null)) {
            throw ValidationException::withMessages(['layout' => 'Desain tidak terbaca.']);
        }
        $p = $layout['page'];
        $size = in_array($p['size'] ?? null, ['A3', 'A4', 'A5', 'CUSTOM'], true) ? $p['size'] : 'A4';
        $orientation = ($p['orientation'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait';
        if ($size === 'CUSTOM') {
            $w = round((float) ($p['width'] ?? 0), 1);
            $h = round((float) ($p['height'] ?? 0), 1);
            if ($w < 50 || $w > 1000 || $h < 50 || $h > 1500) {
                throw ValidationException::withMessages(['layout' => 'Ukuran kertas custom: lebar dan tinggi 50–1000 mm / 50–1500 mm.']);
            }
        } else {
            [$w, $h] = self::PAPERS[$size];
            if ($orientation === 'landscape') {
                [$w, $h] = [$h, $w];
            }
        }
        if (count($layout['elements']) > self::MAX_ELEMENTS) {
            throw ValidationException::withMessages(['layout' => 'Terlalu banyak elemen (maks '.self::MAX_ELEMENTS.').']);
        }
        $num = fn ($v, $min, $max) => max($min, min($max, round((float) $v, 2)));
        $fields = array_flip($fieldKeys);
        $elements = [];
        $tables = 0;
        foreach (array_values($layout['elements']) as $i => $e) {
            if (! is_array($e) || ! in_array($e['type'] ?? null, self::TYPES, true)) {
                continue;
            }
            $where = ['text' => 'Teks', 'image' => 'Gambar', 'line' => 'Garis', 'rect' => 'Kotak', 'table' => 'Tabel barang', 'barcode' => 'Barcode', 'grid' => 'Tabel bebas'][$e['type']].' #'.($i + 1);
            $base = [
                'id' => preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) ($e['id'] ?? '')) ? (string) $e['id'] : 'e'.($i + 1),
                'type' => $e['type'],
                'x' => $num($e['x'] ?? 0, -10, $w), 'y' => $num($e['y'] ?? 0, -10, $h),
                'w' => $num($e['w'] ?? 10, 0, $w + 10), 'h' => $num($e['h'] ?? 5, 0, $h + 10),
                'show' => in_array($e['show'] ?? 'all', ['all', 'first', 'last', 'notlast'], true) ? ($e['show'] ?? 'all') : 'all',
                'visibleIf' => mb_substr(trim((string) ($e['visibleIf'] ?? '')), 0, 500),
                'name' => mb_substr(trim((string) ($e['name'] ?? '')), 0, 60),
                'locked' => (bool) ($e['locked'] ?? false),
            ];
            if ($base['visibleIf'] !== '') {
                self::checkFormula($base['visibleIf'], $where.' (tampil bila)', false);
            }
            $font = [
                'size' => $num($e['size'] ?? 9, 4, 72), 'font' => isset(self::FONTS[$e['font'] ?? '']) ? $e['font'] : 'Arial',
                'color' => self::color($e['color'] ?? null) ?? '#111111',
            ];
            $dash = in_array($e['dash'] ?? 'solid', ['solid', 'dashed', 'dotted'], true) ? ($e['dash'] ?? 'solid') : 'solid';
            $el = match ($e['type']) {
                'text' => $base + $font + [
                    'text' => mb_substr((string) ($e['text'] ?? ''), 0, 4000),
                    'bold' => (bool) ($e['bold'] ?? false), 'italic' => (bool) ($e['italic'] ?? false), 'underline' => (bool) ($e['underline'] ?? false),
                    'align' => in_array($e['align'] ?? 'left', ['left', 'center', 'right', 'justify'], true) ? ($e['align'] ?? 'left') : 'left',
                    'valign' => in_array($e['valign'] ?? 'top', ['top', 'middle', 'bottom'], true) ? ($e['valign'] ?? 'top') : 'top',
                    'border' => (bool) ($e['border'] ?? false), 'borderWidth' => $num($e['borderWidth'] ?? 0.25, 0.1, 3), 'borderColor' => self::color($e['borderColor'] ?? null) ?? '#111111',
                    'fill' => self::color($e['fill'] ?? null), 'nowrap' => (bool) ($e['nowrap'] ?? false),
                    'rotate' => in_array((int) ($e['rotate'] ?? 0), [0, 90, 180, 270], true) ? (int) ($e['rotate'] ?? 0) : 0,
                    'spacing' => $num($e['spacing'] ?? 0, -2, 20),
                ],
                'image' => $base + ['src' => self::imageSrc($e['src'] ?? 'logo'), 'fit' => ($e['fit'] ?? 'contain') === 'stretch' ? 'stretch' : 'contain',
                    'align' => in_array($e['align'] ?? 'left', ['left', 'center', 'right'], true) ? ($e['align'] ?? 'left') : 'left'],
                'line' => $base + ['thickness' => $num($e['thickness'] ?? 0.3, 0.1, 5), 'color' => $font['color'], 'dash' => $dash],
                'rect' => $base + ['thickness' => $num($e['thickness'] ?? 0.3, 0, 5), 'color' => $font['color'], 'fill' => self::color($e['fill'] ?? null), 'radius' => $num($e['radius'] ?? 0, 0, 20), 'dash' => $dash],
                'barcode' => $base + ['value' => mb_substr((string) ($e['value'] ?? ''), 0, 1000), 'kind' => ($e['kind'] ?? 'code128') === 'qr' ? 'qr' : 'code128',
                    'showText' => (bool) ($e['showText'] ?? false), 'size' => $num($e['size'] ?? 7, 4, 24)],
                'table' => $base + $font + self::table($e, $fields, $num, $where),
                'grid' => $base + $font + self::grid($e, $num, $where),
            };
            if ($el['type'] === 'text') {
                self::checkFormula($el['text'], $where, true);
            }
            if ($el['type'] === 'barcode') {
                self::checkFormula($el['value'], $where, true);
            }
            if ($el['type'] === 'image' && str_starts_with($el['src'], 'field:')) {
                self::checkFormula(substr($el['src'], 6), $where, false);
            }
            if ($el['type'] === 'table' && ++$tables > 1) {
                throw ValidationException::withMessages(['layout' => 'Satu desain hanya punya satu tabel barang.']);
            }
            $elements[] = $el;
        }

        return ['page' => ['size' => $size, 'orientation' => $orientation, 'width' => $w, 'height' => $h], 'elements' => $elements];
    }

    private static function table(array $e, array $fields, \Closure $num, string $where): array
    {
        $cols = [];
        foreach (array_slice((array) ($e['columns'] ?? []), 0, 30) as $k => $c) {
            if (! is_array($c)) {
                continue;
            }
            $expr = mb_substr(trim((string) ($c['expr'] ?? '')), 0, 1000);
            $field = (string) ($c['field'] ?? '');
            if ($expr === '' && ! isset($fields['line.'.$field])) {
                continue; // a field that is not there (any more), no formula: dropped
            }
            $footer = mb_substr(trim((string) ($c['footer'] ?? '')), 0, 1000);
            $col = ['field' => $expr === '' ? $field : (isset($fields['line.'.$field]) ? $field : ''), 'expr' => $expr, 'header' => mb_substr((string) ($c['header'] ?? ''), 0, 80),
                'w' => $num($c['w'] ?? 20, 1, 500), 'align' => in_array($c['align'] ?? 'left', ['left', 'center', 'right'], true) ? ($c['align'] ?? 'left') : 'left', 'footer' => $footer];
            self::checkFormula($expr, $where.' kolom '.($k + 1), true);
            self::checkFormula($footer, $where.' total kolom '.($k + 1), true);
            $cols[] = $col;
        }
        if ($cols === []) {
            throw ValidationException::withMessages(['layout' => 'Tabel barang belum punya kolom.']);
        }
        $row = $num($e['rowHeight'] ?? 6, 3, 60);
        $head = $num($e['headerHeight'] ?? 7, 3, 60);
        if ((float) ($e['h'] ?? 0) < $head + $row) {
            throw ValidationException::withMessages(['layout' => 'Tabel barang terlalu pendek: paling tidak satu baris.']);
        }
        $sortBy = mb_substr(trim((string) ($e['sortBy'] ?? '')), 0, 300);
        $filter = mb_substr(trim((string) ($e['rowFilter'] ?? '')), 0, 500);
        if ($sortBy !== '') {
            self::checkFormula($sortBy, $where.' (urutkan)', false);
        }
        if ($filter !== '') {
            self::checkFormula($filter, $where.' (saring baris)', false);
        }

        return ['rowHeight' => $row, 'headerHeight' => $head,
            'border' => in_array($e['border'] ?? 'grid', ['grid', 'rows', 'outer', 'none'], true) ? ($e['border'] ?? 'grid') : 'grid',
            'lineWidth' => $num($e['lineWidth'] ?? 0.25, 0.1, 2), 'lineColor' => self::color($e['lineColor'] ?? null) ?? '#111111',
            'headerFill' => self::color($e['headerFill'] ?? null), 'headerColor' => self::color($e['headerColor'] ?? null),
            'footerFill' => self::color($e['footerFill'] ?? null), 'zebra' => self::color($e['zebra'] ?? null),
            'fillEmpty' => (bool) ($e['fillEmpty'] ?? false), 'wrap' => (bool) ($e['wrap'] ?? false),
            'valign' => in_array($e['valign'] ?? 'middle', ['top', 'middle', 'bottom'], true) ? ($e['valign'] ?? 'middle') : 'middle',
            'sortBy' => $sortBy, 'sortDir' => ($e['sortDir'] ?? 'asc') === 'desc' ? 'desc' : 'asc', 'rowFilter' => $filter, 'columns' => $cols,
            'extraRows' => self::cellRows($e['extraRows'] ?? [], count($cols), 20, $num, $where.' baris tambahan', false)];
    }

    /** a free table (Tabel bebas): columns by width, rows the designer makes, each cell a text with {{ }} */
    private static function grid(array $e, \Closure $num, string $where): array
    {
        $cols = [];
        foreach (array_slice((array) ($e['cols'] ?? []), 0, 20) as $w) {
            $cols[] = $num(is_array($w) ? ($w['w'] ?? 20) : $w, 1, 500);
        }
        if ($cols === []) {
            throw ValidationException::withMessages(['layout' => "{$where}: belum punya kolom."]);
        }
        $rows = self::cellRows($e['rows'] ?? [], count($cols), self::MAX_GRID, $num, $where, true);
        if ($rows === []) {
            throw ValidationException::withMessages(['layout' => "{$where}: belum punya baris."]);
        }

        return ['cols' => $cols, 'rows' => $rows,
            'border' => in_array($e['border'] ?? 'grid', ['grid', 'rows', 'outer', 'none'], true) ? ($e['border'] ?? 'grid') : 'grid',
            'lineWidth' => $num($e['lineWidth'] ?? 0.25, 0.1, 2), 'lineColor' => self::color($e['lineColor'] ?? null) ?? '#111111',
            'valign' => in_array($e['valign'] ?? 'middle', ['top', 'middle', 'bottom'], true) ? ($e['valign'] ?? 'middle') : 'middle',
            'wrap' => (bool) ($e['wrap'] ?? true)];
    }

    /**
     * Rows typed by the designer: {h?, bold, fill, visibleIf, cells: [{text, span, align, bold, fill}]}, one cell per
     * column; a cell spanning n columns covers the next n-1 (their cells are kept but not printed).
     */
    private static function cellRows(mixed $rows, int $ncols, int $max, \Closure $num, string $where, bool $height): array
    {
        $out = [];
        foreach (array_slice(array_values((array) $rows), 0, $max) as $r => $row) {
            if (! is_array($row)) {
                continue;
            }
            $cells = [];
            $given = array_values((array) ($row['cells'] ?? []));
            for ($c = 0; $c < $ncols; $c++) {
                $x = is_array($given[$c] ?? null) ? $given[$c] : [];
                $text = mb_substr((string) ($x['text'] ?? ''), 0, 2000);
                self::checkFormula($text, $where.' baris '.($r + 1).' kolom '.($c + 1), true);
                $cells[] = ['text' => $text, 'span' => (int) max(1, min($ncols - $c, (int) ($x['span'] ?? 1))),
                    'align' => in_array($x['align'] ?? 'left', ['left', 'center', 'right'], true) ? ($x['align'] ?? 'left') : 'left',
                    'bold' => (bool) ($x['bold'] ?? false), 'fill' => self::color($x['fill'] ?? null)];
            }
            $visible = mb_substr(trim((string) ($row['visibleIf'] ?? '')), 0, 500);
            if ($visible !== '') {
                self::checkFormula($visible, $where.' baris '.($r + 1).' (tampil bila)', false);
            }
            $out[] = ($height ? ['h' => $num($row['h'] ?? 6, 2, 200)] : []) + ['bold' => (bool) ($row['bold'] ?? false),
                'fill' => self::color($row['fill'] ?? null), 'visibleIf' => $visible, 'cells' => $cells];
        }

        return $out;
    }

    private static function imageSrc(mixed $src): string
    {
        if ($src === 'logo' || $src === null || $src === '') {
            return 'logo';
        }
        if (is_string($src) && preg_match('/^field:[A-Za-z_][A-Za-z0-9_.]{0,80}$/', $src)) {
            return $src;
        }
        if (! is_string($src) || ! self::validImage($src)) {
            throw ValidationException::withMessages(['layout' => 'Gambar harus PNG / JPG / GIF / WEBP, maksimal ±500 KB.']);
        }

        return $src;
    }

    private static function color(mixed $c): ?string
    {
        return is_string($c) && preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', $c) ? strtolower($c) : null;
    }

    /** An empty page (Layout "Kosong"). */
    public static function blank(string $size = 'A4', string $orientation = 'portrait'): array
    {
        [$w, $h] = self::PAPERS[$size] ?? self::PAPERS['A4'];

        return ['page' => ['size' => $size, 'orientation' => $orientation, 'width' => $orientation === 'landscape' ? $h : $w, 'height' => $orientation === 'landscape' ? $w : $h], 'elements' => []];
    }

    /**
     * The standard design of a document type (Layout "Standar"): letterhead, title, its header fields in two
     * columns, the item table, totals and signatures on the last page, page number below.
     */
    public static function standard(string $type, string $size = 'A4', string $orientation = 'portrait'): array
    {
        $t = PrintCatalog::types()[$type];
        $layout = self::blank($size, $orientation);
        $W = $layout['page']['width'];
        $H = $layout['page']['height'];
        $m = 10;
        $inner = $W - 2 * $m;
        $n = 0;
        $id = function () use (&$n) {
            return 'e'.(++$n);
        };
        $text = function ($x, $y, $w, $h, $s, array $o = []) use ($id) {
            return array_merge(['id' => $id(), 'type' => 'text', 'x' => round($x, 2), 'y' => round($y, 2), 'w' => round($w, 2), 'h' => round($h, 2), 'text' => $s,
                'size' => 9, 'font' => 'Arial', 'color' => '#111111', 'bold' => false, 'italic' => false, 'underline' => false, 'align' => 'left', 'valign' => 'top',
                'border' => false, 'fill' => null, 'show' => 'all', 'visibleIf' => ''], $o);
        };
        $el = [];
        $el[] = ['id' => $id(), 'type' => 'image', 'x' => $m, 'y' => $m, 'w' => 22, 'h' => 14, 'src' => 'logo', 'show' => 'all'];
        $el[] = $text($m + 25, $m, $inner * 0.5, 6, '{{company_name}}', ['bold' => true, 'size' => 11]);
        $el[] = $text($m + 25, $m + 6, $inner * 0.5, 9, "{{company_address}}\n{{company_phone}}", ['size' => 8]);
        $el[] = $text($m + $inner * 0.5, $m, $inner * 0.5, 7, $t['title'], ['bold' => true, 'size' => 13, 'align' => 'right']);
        $el[] = $text($m + $inner * 0.5, $m + 7, $inner * 0.5, 5, '{{number}}', ['bold' => true, 'size' => 10, 'align' => 'right']);
        $el[] = ['id' => $id(), 'type' => 'line', 'x' => $m, 'y' => $m + 17, 'w' => $inner, 'h' => 0, 'thickness' => 0.4, 'color' => '#111111', 'show' => 'all'];

        // header fields (no money, no number/title) in two columns
        $fields = collect($t['header'])->reject(fn ($f, $k) => $f[1] === 'money' || in_array($k, ['number', 'total_qty', 'ppn_rate', 'revision'], true))->all();
        // one field in full over the whole width: [field, height in mm]
        [$wideKey, $wideH] = ['SD' => ['ship_address', 9], 'IR' => ['description', 60]][$type] ?? [null, 0];
        $wide = $wideKey ? $fields[$wideKey] : null;
        if ($wide) {
            unset($fields[$wideKey]);
        }
        $y0 = $m + 20;
        $col = $inner / 2;
        $i = 0;
        foreach ($fields as $k => [$label]) {
            $cx = $m + ($i % 2) * $col;
            $cy = $y0 + intdiv($i, 2) * 5;
            $el[] = $text($cx, $cy, 30, 5, $label, ['bold' => true, 'size' => 8]);
            $el[] = $text($cx + 30, $cy, $col - 32, 5, ': {{'.$k.'}}', ['size' => 8]);
            $i++;
        }
        $tableY = $y0 + (int) ceil($i / 2) * 5 + 3;
        if ($wide) {
            $el[] = $text($m, $tableY - 3, 30, 5, $wide[0], ['bold' => true, 'size' => 8]);
            $el[] = $text($m + 30, $tableY - 3, $inner - 32, $wideH, ': {{'.$wideKey.'}}', ['size' => 8]);
            $tableY += $wideH;
        }

        // the item table: No. and the description get their own widths, the rest shares
        $money = collect($t['header'])->filter(fn ($f) => $f[1] === 'money')->keys()->all();
        $footer = 6;
        $signH = 28;
        $totalsH = $money ? count($money) * 5 + 2 : 0;
        $tableH = max(30, $H - $m - $footer - $signH - $totalsH - $tableY);
        $widths = ['no' => 8, 'item_code' => 22, 'description' => 60, 'serials' => 28, 'note' => 30, 'qty' => 16, 'unit' => 14, 'vendor' => 40, 'chosen' => 14, 'position' => 40, 'submitted_at' => 30];
        $sums = ['qty' => '{{sum(lines.qty)}}', 'amount' => '{{sum(lines.amount)}}', 'total_qty' => '', 'difference' => '{{sum(lines.difference)}}'];
        $cols = collect($t['lines'])->map(fn ($f, $k) => ['field' => $k, 'expr' => '', 'header' => $f[0], 'w' => $widths[$k] ?? 20,
            'align' => $k === 'no' ? 'center' : (in_array($f[1], ['number', 'money'], true) ? 'right' : 'left'),
            'footer' => $k === 'description' ? 'Total' : ($sums[$k] ?? '')])->values()->all();
        $el[] = ['id' => $id(), 'type' => 'table', 'x' => $m, 'y' => $tableY, 'w' => $inner, 'h' => $tableH, 'rowHeight' => 6, 'headerHeight' => 7,
            'size' => 8, 'font' => 'Arial', 'color' => '#111111', 'border' => 'grid', 'headerFill' => '#eeeeee', 'fillEmpty' => false, 'columns' => $cols, 'show' => 'all',
            'visibleIf' => '', 'sortBy' => '', 'sortDir' => 'asc', 'rowFilter' => '', 'footerFill' => '#f5f5f5', 'wrap' => false];

        // totals (money) and the total in words, last page
        $y = $tableY + $tableH + 2;
        foreach ($money as $k) {
            $el[] = $text($m + $inner - 80, $y, 40, 5, $t['header'][$k][0], ['bold' => true, 'size' => 8, 'align' => 'right', 'show' => 'last']);
            $el[] = $text($m + $inner - 40, $y, 40, 5, '{{'.$k.'}}', ['size' => 8, 'align' => 'right', 'show' => 'last']);
            $y += 5;
        }
        if (in_array('total', $money, true)) {
            $el[] = $text($m, $tableY + $tableH + 2, $inner - 85, 10, 'Terbilang: {{total | terbilang}}', ['size' => 8, 'italic' => true, 'show' => 'last', 'visibleIf' => 'total > 0']);
        }

        // signatures, last page
        $sy = $H - $m - $footer - $signH + 2;
        // who made / approved it: their name and, when they set one, their signature
        $rel = PrintCatalog::RELATIONS[$type] ?? [];
        $roles = [['Dibuat oleh', isset($rel['creator']) ? 'creator' : null], ['Diperiksa oleh', null], ['Disetujui oleh', isset($rel['approver']) ? 'approver' : null]];
        if ($type === 'SD') {
            $roles = [['Gudang', null], ['Pengirim / driver', null], ['Penerima (nama, tanda tangan, tanggal)', null]];
        }
        $sw = $inner / count($roles);
        foreach ($roles as $j => [$r, $who]) {
            $x = $m + $j * $sw;
            $el[] = $text($x, $sy, $sw - 6, 5, $r, ['size' => 8, 'align' => 'center', 'show' => 'last']);
            if ($who) {
                $el[] = ['id' => $id(), 'type' => 'image', 'x' => $x + 8, 'y' => $sy + 5, 'w' => $sw - 22, 'h' => 15, 'src' => 'field:'.$who.'.signature', 'fit' => 'contain', 'align' => 'center', 'show' => 'last', 'visibleIf' => ''];
            }
            $el[] = ['id' => $id(), 'type' => 'line', 'x' => $x + 6, 'y' => $sy + 21, 'w' => $sw - 18, 'h' => 0, 'thickness' => 0.25, 'color' => '#111111', 'show' => 'last'];
            if ($who) {
                $el[] = $text($x, $sy + 22, $sw - 6, 5, '{{'.$who.'.name}}', ['size' => 8, 'align' => 'center', 'show' => 'last']);
            }
        }

        // footer, every page
        $el[] = $text($m, $H - $m - 4, $inner / 2, 4, 'Dicetak {{printed_at}} oleh {{printed_by}}', ['size' => 7, 'color' => '#555555']);
        $el[] = $text($m + $inner / 2, $H - $m - 4, $inner / 2, 4, 'Hal. {{page}} / {{pages}}', ['size' => 7, 'color' => '#555555', 'align' => 'right']);

        $layout['elements'] = $el;

        return $layout;
    }
}
