<?php

namespace App\Support\Printing;

use Carbon\CarbonInterface;
use App\Support\SalesRows;

/**
 * Prints one document with a print design (Desain Cetakan) on plain paper: every element at its place in mm, the
 * item table filling as many pages as its rows need. An element prints on every page, the first or the last, and
 * only when its condition ("Show when") holds. Text is a template: {{formula}} (PrintExpression) is replaced by its
 * value, formatted by the field's type when it is a plain field.
 *
 * Layout (PrintLayout::normalize keeps it to this):
 *   page:     {size: A3|A4|A5|CUSTOM, orientation, width, height}  (mm)
 *   elements: text    {x,y,w,h,text,size,bold,italic,underline,align,valign,color,font,border,fill,show,visibleIf}
 *             image   {…, src: 'logo' | 'field:<path>' | data:image/…}
 *             line    {…, thickness, color}        rect {…, thickness, color, fill, radius}
 *             barcode {…, value, kind: code128|qr, showText}
 *             table   {…, rowHeight, headerHeight, border, headerFill, fillEmpty, sortBy, sortDir, rowFilter,
 *                      columns: [{field | expr, header, w, align, footer}], extraRows: [row]}  (one per design)
 *             grid    {…, cols: [w], rows: [row], border, lineWidth, lineColor, valign, wrap}  (a free table)
 *   row:      {h (grid), bold, fill, visibleIf, cells: [{text, span, align, bold, fill}]}  one cell per column
 */
final class TemplateRenderer
{
    /**
     * @param  array  $scope  the document: its fields, related records, company, lines (PrintCatalog + system)
     * @param  array<string, string>  $types  path => type (PrintCatalog::typesOf)
     */
    public static function html(array $layout, array $scope, array $types, string $title): string
    {
        $page = $layout['page'];
        $elements = $layout['elements'];
        $table = collect($elements)->firstWhere('type', 'table');
        $lines = $table ? self::rows($table, $scope) : ($scope['lines'] ?? []);
        $footer = $table && collect($table['columns'])->contains(fn ($c) => trim((string) ($c['footer'] ?? '')) !== '');
        // rows typed by the designer after the items (subtotal, discount, tax…), those whose condition holds
        $extra = $table ? array_values(array_filter($table['extraRows'] ?? [], fn ($r) => trim((string) ($r['visibleIf'] ?? '')) === '' || self::condition($r['visibleIf'], $scope))) : [];
        $after = ($footer ? 1 : 0) + count($extra);

        $perPage = $table ? max(1, (int) floor(((float) $table['h'] - (float) $table['headerHeight']) / max(1, (float) $table['rowHeight']))) : max(1, count($lines));
        $chunks = $table ? array_chunk($lines, $perPage) : [$lines];
        if ($chunks === []) {
            $chunks = [[]];
        }
        if ($after > 0 && count(end($chunks)) + $after > $perPage) {
            $chunks[] = []; // the total and extra rows go on a page of their own
        }
        $pages = count($chunks);

        $body = '';
        foreach ($chunks as $i => $rows) {
            $s = ['page' => $i + 1, 'pages' => $pages] + $scope;
            $html = '';
            foreach ($elements as $el) {
                $show = $el['show'] ?? 'all';
                if (($show === 'first' && $i > 0) || ($show === 'last' && $i < $pages - 1) || ($show === 'notlast' && $i === $pages - 1)) {
                    continue;
                }
                if (trim((string) ($el['visibleIf'] ?? '')) !== '' && ! self::condition($el['visibleIf'], $s)) {
                    continue;
                }
                $html .= match ($el['type']) {
                    'text' => self::text($el, $s, $types),
                    'image' => self::image($el, $s),
                    'line' => self::line($el),
                    'rect' => self::rect($el),
                    'barcode' => self::barcode($el, $s, $types),
                    'table' => self::table($el, $rows, $perPage, $s, $types, $footer && $i === $pages - 1, $i === $pages - 1 ? $extra : []),
                    'grid' => self::grid($el, $s, $types),
                    default => '',
                };
            }
            $body .= '<div class="page">'.$html.'</div>';
        }

        $w = (float) $page['width'];
        $h = (float) $page['height'];
        $size = in_array($page['size'], ['A3', 'A4', 'A5'], true) ? $page['size'].' '.$page['orientation'] : self::mm($w).' '.self::mm($h);

        return '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>'.self::e($title).'</title><style>'
            .'@page{size:'.$size.';margin:0}'
            .'*{box-sizing:border-box}html,body{margin:0;padding:0;background:#e5e7eb}'
            .'body{font-family:Arial,Helvetica,sans-serif;color:#111;-webkit-print-color-adjust:exact;print-color-adjust:exact}'
            .'.page{position:relative;width:'.self::mm($w).';height:'.self::mm($h).';margin:8mm auto;background:#fff;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.25)}'
            .'.el{position:absolute;overflow:hidden}.tx{display:flex;white-space:pre-wrap;word-break:break-word;line-height:1.25}'
            .'.err{color:#b91c1c;background:#fee2e2;font-size:7pt;white-space:normal}'
            .'table.it{border-collapse:collapse;table-layout:fixed;width:100%}table.it td,table.it th{padding:0 1mm;overflow:hidden;line-height:1.15}'
            .'table.it .nw{white-space:nowrap;text-overflow:ellipsis}table.it .wr{white-space:normal;word-break:break-word}'
            .'@media print{html,body{background:#fff}.page{margin:0;box-shadow:none;page-break-after:always;break-after:page}.page:last-child{page-break-after:auto;break-after:auto}.err{display:none}}'
            .'</style></head><body>'.$body.'</body></html>';
    }

    // ------------------------------------------------------------------ values

    /** a value as printed: by its field's type when known, else by what it is */
    public static function format(mixed $value, ?string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'date' => ($d = PrintExpression::toDate($value)) ? $d->format('d/m/Y') : (string) $value,
            'datetime' => ($d = PrintExpression::toDate($value)) ? $d->format('d/m/Y H:i') : (string) $value,
            'number' => is_numeric($value) ? PrintExpression::fmtNumber((float) $value, 2) : self::format($value, null),
            'money' => is_numeric($value) ? self::money((float) $value) : self::format($value, null),
            'bool' => PrintExpression::truthy($value) ? 'Ya' : 'Tidak',
            'image' => '',
            default => match (true) {
                $value instanceof CarbonInterface => $value->format('d/m/Y'),
                is_float($value) || is_int($value) => PrintExpression::fmtNumber((float) $value, 2),
                is_array($value) => array_is_list($value) ? implode(', ', array_filter(array_map(fn ($x) => self::format($x, $type), $value), fn ($x) => $x !== '')) : ($value[PrintExpression::PLAIN] ?? ''),
                default => PrintExpression::str($value),
            },
        };
    }

    /** always two decimals: 1.250.000,00 */
    public static function money(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }

    /** "{{formula}}" → its value, as safe HTML (a formula that fails shows its error, never printed on paper) */
    public static function fill(string $text, array $scope, array $types, bool $line = false): string
    {
        $out = '';
        $last = 0;
        preg_match_all('/\{\{(.*?)\}\}/s', $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as $k => [$whole, $at]) {
            $out .= self::e(substr($text, $last, $at - $last));
            $expr = trim($m[1][$k][0]);
            try {
                $out .= self::e(self::format(PrintExpression::evaluate($expr, $scope), self::typeOf($expr, $types, $line)));
            } catch (ExpressionError $e) {
                $out .= '<span class="err">⚠ '.self::e('{{'.$expr.'}} '.$e->getMessage()).'</span>';
            }
            $last = $at + strlen($whole);
        }

        return $out.self::e(substr($text, $last));
    }

    /** the plain text of a template (barcodes) */
    public static function plain(string $text, array $scope, array $types, bool $line = false): string
    {
        return preg_replace_callback('/\{\{(.*?)\}\}/s', function ($m) use ($scope, $types, $line) {
            try {
                return self::format(PrintExpression::evaluate(trim($m[1]), $scope), self::typeOf(trim($m[1]), $types, $line));
            } catch (ExpressionError) {
                return '';
            }
        }, $text) ?? $text;
    }

    private static function typeOf(string $expr, array $types, bool $line): ?string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $expr)) {
            return null;
        }

        return ($line ? ($types['line:'.$expr] ?? null) : null) ?? $types[$expr] ?? (str_starts_with($expr, 'doc.') ? ($types[substr($expr, 4)] ?? null) : null);
    }

    private static function condition(string $expr, array $scope): bool
    {
        try {
            return PrintExpression::truthy(PrintExpression::evaluate($expr, $scope));
        } catch (ExpressionError) {
            return true; // a broken condition never hides what was meant to print
        }
    }

    /** the scope of one item line: its own fields first, then the document's; the document itself as doc */
    private static function lineScope(array $line, array $scope): array
    {
        $doc = $scope;
        unset($doc['lines']);

        return $line + ['doc' => $doc, 'lines' => $scope['lines'] ?? []] + $doc;
    }

    /** the item lines the table prints: filtered, sorted, numbered again when either changed them */
    private static function rows(array $table, array $scope): array
    {
        $rows = array_values(array_filter($scope['lines'] ?? [], fn ($l) => empty($l['_skip'])));
        $filter = trim((string) ($table['rowFilter'] ?? ''));
        $sort = trim((string) ($table['sortBy'] ?? ''));
        if ($sort !== '') {
            $rows = array_values(array_filter($rows, fn ($l) => empty($l['_row']))); // sorted, no item is under its subsection any more
        }
        if ($filter !== '') {
            $rows = array_values(array_filter($rows, fn ($l) => ! empty($l['_row']) || self::condition($filter, self::lineScope($l, $scope))));
        }
        if ($sort !== '') {
            $keyed = array_map(function ($l) use ($sort, $scope) {
                try {
                    return [PrintExpression::evaluate($sort, self::lineScope($l, $scope)), $l];
                } catch (ExpressionError) {
                    return [null, $l];
                }
            }, $rows);
            usort($keyed, function ($a, $b) use ($table) {
                [$x] = $a;
                [$y] = $b;
                $c = is_numeric($x) && is_numeric($y) ? ((float) $x <=> (float) $y) : strnatcasecmp(PrintExpression::str($x), PrintExpression::str($y));

                return ($table['sortDir'] ?? 'asc') === 'desc' ? -$c : $c;
            });
            $rows = array_column($keyed, 1);
        }
        if ($filter !== '' || $sort !== '') {
            $no = 0;
            foreach ($rows as &$r) {
                $r['no'] = empty($r['_row']) ? ++$no : null;
            }
            unset($r);
        }

        return $rows;
    }

    // ------------------------------------------------------------------ elements

    private static function box(array $el, string $extra = ''): string
    {
        return 'left:'.self::mm($el['x']).';top:'.self::mm($el['y']).';width:'.self::mm($el['w']).';height:'.self::mm($el['h']).';'.$extra;
    }

    private static function font(array $el): string
    {
        return 'font-family:'.(PrintLayout::FONTS[$el['font'] ?? 'Arial'] ?? PrintLayout::FONTS['Arial']).';font-size:'.((float) ($el['size'] ?? 9)).'pt;'
            .(! empty($el['bold']) ? 'font-weight:700;' : '').(! empty($el['italic']) ? 'font-style:italic;' : '')
            .(! empty($el['underline']) ? 'text-decoration:underline;' : '').'color:'.self::color($el['color'] ?? '#111111').';'
            .(! empty($el['spacing']) ? 'letter-spacing:'.((float) $el['spacing']).'pt;' : '');
    }

    private static function text(array $el, array $scope, array $types): string
    {
        $align = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end', 'justify' => 'stretch'][$el['align'] ?? 'left'] ?? 'flex-start';
        $valign = ['top' => 'flex-start', 'middle' => 'center', 'bottom' => 'flex-end'][$el['valign'] ?? 'top'] ?? 'flex-start';
        $style = self::box($el, 'justify-content:'.$align.';align-items:'.$valign.';text-align:'.($el['align'] ?? 'left').';'.self::font($el)
            .(! empty($el['border']) ? 'border:'.self::mm(max(0.1, (float) ($el['borderWidth'] ?? 0.25))).' solid '.self::color($el['borderColor'] ?? '#111111').';padding:0.5mm 1mm;' : '')
            .(! empty($el['fill']) ? 'background:'.self::color($el['fill']).';' : '')
            .(! empty($el['rotate']) ? 'transform:rotate('.((int) $el['rotate']).'deg);transform-origin:center;' : '')
            .(! empty($el['nowrap']) ? 'white-space:nowrap;' : ''));

        return '<div class="el tx" style="'.$style.'"><span style="width:100%">'.self::fill((string) ($el['text'] ?? ''), $scope, $types).'</span></div>';
    }

    private static function image(array $el, array $scope): string
    {
        $src = (string) ($el['src'] ?? 'logo');
        if ($src === 'logo') {
            $src = self::logoUri() ?? '';
        } elseif (str_starts_with($src, 'field:')) {
            try {
                $v = PrintExpression::evaluate(substr($src, 6), $scope);
                $src = is_string($v) ? $v : '';
            } catch (ExpressionError) {
                $src = '';
            }
        }
        if ($src === '' || ! PrintLayout::validImage($src, true)) {
            return '';
        }
        $fit = ($el['fit'] ?? 'contain') === 'stretch' ? 'fill' : 'contain';
        $pos = ['left' => 'left', 'center' => 'center', 'right' => 'right'][$el['align'] ?? 'left'] ?? 'left';

        return '<div class="el" style="'.self::box($el).'"><img src="'.self::e($src).'" alt="" style="width:100%;height:100%;object-fit:'.$fit.';object-position:'.$pos.' center"></div>';
    }

    private static function dash(array $el): string
    {
        return in_array($el['dash'] ?? 'solid', ['dashed', 'dotted'], true) ? $el['dash'] : 'solid';
    }

    private static function line(array $el): string
    {
        $t = max(0.1, (float) ($el['thickness'] ?? 0.3));
        $c = self::color($el['color'] ?? '#111111');
        $horizontal = (float) $el['w'] >= (float) $el['h'];
        $css = $horizontal
            ? 'left:'.self::mm($el['x']).';top:'.self::mm($el['y']).';width:'.self::mm($el['w']).';height:0;border-top:'.self::mm($t).' '.self::dash($el).' '.$c.';'
            : 'left:'.self::mm($el['x']).';top:'.self::mm($el['y']).';width:0;height:'.self::mm($el['h']).';border-left:'.self::mm($t).' '.self::dash($el).' '.$c.';';

        return '<div class="el" style="'.$css.'"></div>';
    }

    private static function rect(array $el): string
    {
        $t = max(0, (float) ($el['thickness'] ?? 0.3));

        return '<div class="el" style="'.self::box($el, ($t > 0 ? 'border:'.self::mm($t).' '.self::dash($el).' '.self::color($el['color'] ?? '#111111').';' : '')
            .(! empty($el['fill']) ? 'background:'.self::color($el['fill']).';' : '').'border-radius:'.self::mm((float) ($el['radius'] ?? 0)).';').'"></div>';
    }

    private static function barcode(array $el, array $scope, array $types): string
    {
        $value = trim(self::plain((string) ($el['value'] ?? ''), $scope, $types));
        if ($value === '') {
            return '';
        }
        $qr = ($el['kind'] ?? 'code128') === 'qr';
        try {
            $svg = $qr ? Barcode::qrSvg($value) : Barcode::code128Svg($value);
        } catch (\Throwable $e) {
            return '<div class="el err" style="'.self::box($el).'">⚠ '.self::e($e->getMessage()).'</div>';
        }
        $text = ! empty($el['showText']);

        return '<div class="el" style="'.self::box($el, 'display:flex;flex-direction:column;align-items:center;').'">'
            .'<div style="flex:1;width:100%;min-height:0;display:flex;justify-content:center">'.$svg.'</div>'
            .($text ? '<div style="font-family:'.PrintLayout::FONTS['Courier New'].';font-size:'.((float) ($el['size'] ?? 7)).'pt;line-height:1.1;max-width:100%;overflow:hidden;white-space:nowrap">'.self::e($value).'</div>' : '')
            .'</div>';
    }

    private static function table(array $el, array $rows, int $perPage, array $scope, array $types, bool $footer, array $extra = []): string
    {
        $cols = $el['columns'];
        $total = array_sum(array_map(fn ($c) => (float) $c['w'], $cols)) ?: 1;
        $border = $el['border'] ?? 'grid';
        $line = self::mm(max(0.1, (float) ($el['lineWidth'] ?? 0.25))).' solid '.self::color($el['lineColor'] ?? '#111111');
        $cell = fn (bool $head) => match ($border) {
            'grid' => 'border:'.$line.';',
            'rows' => 'border-bottom:'.$line.';'.($head ? 'border-top:'.$line.';' : ''),
            'outer' => $head ? 'border-bottom:'.$line.';' : '',
            default => '',
        };
        $wrap = ! empty($el['wrap']) ? 'wr' : 'nw';
        $html = '<table class="it" style="'.self::font($el + ['bold' => false]).($border === 'outer' ? 'border:'.$line.';' : '').'"><colgroup>';
        foreach ($cols as $c) {
            $html .= '<col style="width:'.round((float) $c['w'] / $total * 100, 4).'%">';
        }
        $html .= '</colgroup><thead><tr style="height:'.self::mm($el['headerHeight']).'">';
        foreach ($cols as $c) {
            $html .= '<th class="nw" style="'.$cell(true).'text-align:'.($c['align'] ?? 'left').';font-weight:700;'
                .(! empty($el['headerFill']) ? 'background:'.self::color($el['headerFill']).';' : '')
                .(! empty($el['headerColor']) ? 'color:'.self::color($el['headerColor']).';' : '').'">'.self::e((string) ($c['header'] ?? '')).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        $count = ! empty($el['fillEmpty']) ? max(count($rows), $perPage - ($footer ? 1 : 0) - count($extra)) : count($rows);
        for ($r = 0; $r < $count; $r++) {
            $row = $rows[$r] ?? null;
            $zebra = ! empty($el['zebra']) && $r % 2 === 1 ? 'background:'.self::color($el['zebra']).';' : '';
            $html .= '<tr style="height:'.self::mm($el['rowHeight']).';'.$zebra.'">';
            if (! empty($row['_row'])) {
                $html .= self::headingRow($row, $cols, $cell(false), $el['valign'] ?? 'middle').'</tr>';

                continue;
            }
            // what the document leaves out of this line is blank, also inside a formula
            $ls = $row ? self::lineScope(array_fill_keys($row['_hide'] ?? [], null) + $row, $scope) : null;
            foreach ($cols as $c) {
                $v = '';
                if ($ls) {
                    $v = trim((string) ($c['expr'] ?? '')) !== '' ? self::fill((string) $c['expr'], $ls, $types, true) : self::fill('{{'.$c['field'].'}}', $ls, $types, true);
                }
                $html .= '<td class="'.$wrap.'" style="'.$cell(false).'text-align:'.($c['align'] ?? 'left').';vertical-align:'.($el['valign'] ?? 'middle').'">'.$v.'</td>';
            }
            $html .= '</tr>';
        }
        if ($footer) {
            $html .= '<tr style="height:'.self::mm($el['rowHeight']).';font-weight:700;'.(! empty($el['footerFill']) ? 'background:'.self::color($el['footerFill']).';' : '').'">';
            foreach ($cols as $c) {
                $html .= '<td class="nw" style="'.$cell(false).'border-top:'.$line.';text-align:'.($c['align'] ?? 'left').'">'.self::fill((string) ($c['footer'] ?? ''), $scope, $types).'</td>';
            }
            $html .= '</tr>';
        }
        foreach ($extra as $k => $row) {
            $html .= self::cellRow($row, (float) $el['rowHeight'], $scope, $types, fn () => $cell(false).($k === 0 && ! $footer ? 'border-top:'.$line.';' : ''), $wrap, $el['valign'] ?? 'middle');
        }

        return '<div class="el" style="'.self::box($el, 'overflow:hidden;').'">'.$html.'</tbody></table></div>';
    }

    /** a section or subsection (its title, and its total under the amount column) or a note, across the table */
    private static function headingRow(array $row, array $cols, string $border, string $valign): string
    {
        $group = $row['_row'] !== SalesRows::NOTE;
        $fill = $row['_row'] === SalesRows::SECTION ? 'background:#eeeeee;' : '';
        $at = $group && ($row['group_amount'] ?? null) !== null ? array_search('amount', array_column($cols, 'field'), true) : false;
        $span = $at ?: count($cols);
        $td = fn (int $n, string $css, string $text) => '<td class="wr" colspan="'.$n.'" style="'.$border.'vertical-align:'.$valign.';'.$fill.$css.'">'.self::e($text).'</td>';
        $html = $td($span, $group ? 'font-weight:700' : 'font-style:italic', (string) $row['description']);
        if ($at) {
            $html .= $td(1, 'font-weight:700;text-align:'.($cols[$at]['align'] ?? 'right'), self::money((float) $row['group_amount']));
            $html .= $at < count($cols) - 1 ? $td(count($cols) - 1 - $at, '', '') : '';
        }

        return $html;
    }

    /** a row typed by the designer: cells spanning columns, text with {{ }} */
    private static function cellRow(array $row, float $height, array $scope, array $types, \Closure $border, string $wrap, string $valign): string
    {
        $html = '<tr style="height:'.self::mm($height).';'.(! empty($row['bold']) ? 'font-weight:700;' : '').(! empty($row['fill']) ? 'background:'.self::color($row['fill']).';' : '').'">';
        $cells = $row['cells'] ?? [];
        for ($c = 0; $c < count($cells); $c++) {
            $x = $cells[$c];
            $span = max(1, (int) ($x['span'] ?? 1));
            $html .= '<td class="'.$wrap.'"'.($span > 1 ? ' colspan="'.$span.'"' : '').' style="'.$border().'text-align:'.($x['align'] ?? 'left').';vertical-align:'.$valign.';'
                .(! empty($x['bold']) ? 'font-weight:700;' : '').(! empty($x['fill']) ? 'background:'.self::color($x['fill']).';' : '').'">'
                .self::fill((string) ($x['text'] ?? ''), $scope, $types).'</td>';
            $c += $span - 1;
        }

        return $html.'</tr>';
    }

    /** a free table: the designer's rows and columns, each cell a text with {{ }} */
    private static function grid(array $el, array $scope, array $types): string
    {
        $total = array_sum(array_map('floatval', $el['cols'])) ?: 1;
        $border = $el['border'] ?? 'grid';
        $line = self::mm(max(0.1, (float) ($el['lineWidth'] ?? 0.25))).' solid '.self::color($el['lineColor'] ?? '#111111');
        $cell = fn () => match ($border) {
            'grid' => 'border:'.$line.';',
            'rows' => 'border-bottom:'.$line.';',
            default => '',
        };
        $html = '<table class="it" style="'.self::font($el + ['bold' => false]).($border === 'outer' ? 'border:'.$line.';' : '').'"><colgroup>';
        foreach ($el['cols'] as $w) {
            $html .= '<col style="width:'.round((float) $w / $total * 100, 4).'%">';
        }
        $html .= '</colgroup><tbody>';
        foreach ($el['rows'] as $row) {
            if (trim((string) ($row['visibleIf'] ?? '')) !== '' && ! self::condition($row['visibleIf'], $scope)) {
                continue;
            }
            $html .= self::cellRow($row, (float) ($row['h'] ?? 6), $scope, $types, $cell, ($el['wrap'] ?? true) ? 'wr' : 'nw', $el['valign'] ?? 'middle');
        }

        return '<div class="el" style="'.self::box($el, 'overflow:hidden;').'">'.$html.'</tbody></table></div>';
    }

    public static function logoUri(): ?string
    {
        $path = public_path('logo.png');

        return is_file($path) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($path)) : null;
    }

    private static function color(mixed $c): string
    {
        return is_string($c) && preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', $c) ? $c : '#111111';
    }

    private static function mm(mixed $v): string
    {
        return round((float) $v, 2).'mm';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
