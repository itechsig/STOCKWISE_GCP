<?php

namespace App\Support\Printing;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The formula language of a print design (like Accurate's script variables), safe: parsed and evaluated here,
 * never run as PHP. Written inside {{ }} in a text, alone as a condition ("Show when") or a table column.
 *
 *   vendor.name                     a field; a dot goes into a related record ("feature" then "column")
 *   lines.qty                       over the item lines: the list of their values (sum(lines.qty), join(lines.item_code))
 *   qty * price, total - tax        + - * / %  (+ joins text when either side is text)
 *   status == "APPROVED" ? "SAH" : "DRAFT"     == != < <= > >=  and or not  ( && || ! )  cond ? a : b
 *   upper(customer), total | money, date | date("d F Y"), total | terbilang      a | f(x) is f(a, x)
 *
 * Errors are ExpressionError; Render shows them in the print so a designer sees what to fix.
 */
final class PrintExpression
{
    /** name => [arguments, description, example]: the designer's function list */
    public const FUNCTIONS = [
        'upper' => ['teks', 'HURUF BESAR', 'upper(customer)'],
        'lower' => ['teks', 'huruf kecil', 'lower(vendor.email)'],
        'title' => ['teks', 'Huruf Awal Besar', 'title(customer)'],
        'trim' => ['teks', 'buang spasi di awal / akhir', 'trim(notes)'],
        'len' => ['teks atau daftar', 'panjang teks / jumlah isi daftar', 'len(notes)'],
        'left' => ['teks, n', 'n huruf pertama', 'left(description, 20)'],
        'right' => ['teks, n', 'n huruf terakhir', 'right(number, 3)'],
        'substr' => ['teks, mulai, panjang', 'potongan teks (mulai dari 0)', 'substr(number, 0, 3)'],
        'replace' => ['teks, cari, ganti', 'ganti teks', 'replace(notes, "\n", " ")'],
        'contains' => ['teks, cari', 'ya bila teks memuat yang dicari', 'contains(status, "APPROV")'],
        'concat' => ['nilai, nilai, …', 'gabung teks', 'concat(vendor.name, " (", vendor.code, ")")'],
        'default' => ['nilai, pengganti', 'pengganti bila kosong', 'notes | default("-")'],
        'if' => ['kondisi, bila ya, bila tidak', 'pilih nilai', 'if(total > 0, total, "-")'],
        'empty' => ['nilai', 'ya bila kosong', 'empty(notes)'],
        'number' => ['angka, desimal?', 'format angka 1.234,5', 'number(qty, 2)'],
        'money' => ['angka', 'format uang 1.234.567,00', 'total | money'],
        'rupiah' => ['angka', 'Rp 1.234.567,00', 'total | rupiah'],
        'terbilang' => ['angka', 'angka dalam kata (rupiah)', 'total | terbilang'],
        'words' => ['angka', 'angka dalam kata, tanpa "rupiah"', 'qty | words'],
        'round' => ['angka, desimal?', 'pembulatan', 'round(total / 1000, 0)'],
        'floor' => ['angka', 'bulat ke bawah', 'floor(qty)'],
        'ceil' => ['angka', 'bulat ke atas', 'ceil(qty)'],
        'abs' => ['angka', 'nilai mutlak', 'abs(difference)'],
        'percent' => ['angka, desimal?', '11 → 11%', 'ppn_rate | percent'],
        'roman' => ['angka', 'angka Romawi', 'roman(month(date))'],
        'sum' => ['daftar', 'jumlah', 'sum(lines.qty)'],
        'avg' => ['daftar', 'rata-rata', 'avg(lines.price)'],
        'min' => ['daftar / angka…', 'terkecil', 'min(lines.qty)'],
        'max' => ['daftar / angka…', 'terbesar', 'max(lines.qty)'],
        'count' => ['daftar', 'banyaknya', 'count(lines)'],
        'first' => ['daftar', 'isi pertama', 'first(lines.item_code)'],
        'last' => ['daftar', 'isi terakhir', 'last(lines.item_code)'],
        'join' => ['daftar, pemisah?', 'gabung isi daftar', 'join(lines.serials, ", ")'],
        'unique' => ['daftar', 'tanpa yang dobel', 'join(unique(lines.unit))'],
        'date' => ['tanggal, format?', 'format tanggal (d/m/Y, d F Y, l, …)', 'date | date("d F Y")'],
        'time' => ['tanggal', 'jam:menit', 'time(printed_at)'],
        'year' => ['tanggal', 'tahun', 'year(date)'],
        'month' => ['tanggal', 'bulan (angka)', 'month(date)'],
        'day' => ['tanggal', 'tanggal (angka)', 'day(date)'],
        'monthname' => ['tanggal', 'nama bulan', 'monthname(date)'],
        'dayname' => ['tanggal', 'nama hari', 'dayname(date)'],
        'adddays' => ['tanggal, hari', 'tambah hari', 'adddays(date, 30)'],
        'daysbetween' => ['tanggal, tanggal', 'selisih hari', 'daysbetween(date, valid_until)'],
        'today' => ['', 'tanggal hari ini', 'today()'],
        'now' => ['', 'sekarang', 'now()'],
    ];

    private array $tokens = [];

    private int $pos = 0;

    /** parse once, evaluate against many scopes */
    private static array $cache = [];

    public static function evaluate(string $expr, array $scope): mixed
    {
        $ast = self::$cache[$expr] ??= (new self)->parse($expr);
        if (count(self::$cache) > 2000) {
            self::$cache = [];
        }

        return self::run($ast, $scope);
    }

    /** throws ExpressionError when it does not parse */
    public static function check(string $expr): void
    {
        self::$cache[$expr] ??= (new self)->parse($expr);
    }

    /** the {{ … }} of a text */
    public static function parts(string $text): array
    {
        preg_match_all('/\{\{(.*?)\}\}/s', $text, $m);

        return $m[1];
    }

    // ------------------------------------------------------------------ tokens

    private function parse(string $expr): array
    {
        if (mb_strlen($expr) > 1000) {
            throw new ExpressionError('Rumus terlalu panjang.');
        }
        $this->tokens = $this->tokenize($expr);
        $this->pos = 0;
        if ($this->tokens === []) {
            return ['lit', null];
        }
        $ast = $this->pipe();
        if ($this->pos < count($this->tokens)) {
            throw new ExpressionError('Tidak terduga: "'.$this->tokens[$this->pos][1].'"');
        }

        return $ast;
    }

    private function tokenize(string $s): array
    {
        $out = [];
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            $c = $s[$i];
            if (ctype_space($c)) {
                $i++;

                continue;
            }
            if (ctype_digit($c) || ($c === '.' && $i + 1 < $n && ctype_digit($s[$i + 1]))) {
                preg_match('/\G\d*\.?\d+/', $s, $m, 0, $i);
                $out[] = ['num', (float) $m[0]];
                $i += strlen($m[0]);

                continue;
            }
            if ($c === '"' || $c === "'") {
                $j = $i + 1;
                $str = '';
                while ($j < $n && $s[$j] !== $c) {
                    if ($s[$j] === '\\' && $j + 1 < $n) {
                        $str .= ['n' => "\n", 't' => "\t"][$s[$j + 1]] ?? $s[$j + 1];
                        $j += 2;

                        continue;
                    }
                    $str .= $s[$j++];
                }
                if ($j >= $n) {
                    throw new ExpressionError('Tanda kutip belum ditutup.');
                }
                $out[] = ['str', $str];
                $i = $j + 1;

                continue;
            }
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*/', $s, $m, 0, $i)) {
                $w = $m[0];
                $lw = strtolower($w);
                $out[] = match ($lw) {
                    'and' => ['op', '&&'], 'or' => ['op', '||'], 'not' => ['op', '!'],
                    'true' => ['lit', true], 'false' => ['lit', false], 'null' => ['lit', null],
                    default => ['id', $w],
                };
                $i += strlen($w);

                continue;
            }
            foreach (['==', '!=', '<=', '>=', '&&', '||', '<>'] as $two) {
                if (substr($s, $i, 2) === $two) {
                    $out[] = ['op', $two === '<>' ? '!=' : $two];
                    $i += 2;

                    continue 2;
                }
            }
            if (str_contains('+-*/%<>!?:(),|=', $c)) {
                $out[] = ['op', $c === '=' ? '==' : $c];
                $i++;

                continue;
            }
            throw new ExpressionError("Karakter tidak dikenal: \"{$c}\"");
        }

        return $out;
    }

    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function isOp(string ...$ops): bool
    {
        $t = $this->peek();

        return $t && $t[0] === 'op' && in_array($t[1], $ops, true);
    }

    private function expect(string $op): void
    {
        if (! $this->isOp($op)) {
            $t = $this->peek();
            throw new ExpressionError("Kurang \"{$op}\"".($t ? ' sebelum "'.$t[1].'"' : ' di akhir'));
        }
        $this->pos++;
    }

    // ------------------------------------------------------------------ grammar (lowest first)

    private function pipe(): array
    {
        $left = $this->ternary();
        while ($this->isOp('|')) {
            $this->pos++;
            $t = $this->peek();
            if (! $t || $t[0] !== 'id') {
                throw new ExpressionError('Setelah "|" tulis nama fungsi, mis. | money');
            }
            $this->pos++;
            $args = [$left];
            if ($this->isOp('(')) {
                $args = array_merge($args, $this->args());
            }
            $left = ['call', strtolower($t[1]), $args];
        }

        return $left;
    }

    private function ternary(): array
    {
        $cond = $this->binary(0);
        if ($this->isOp('?')) {
            $this->pos++;
            $a = $this->ternary();
            $this->expect(':');
            $b = $this->ternary();

            return ['if', $cond, $a, $b];
        }

        return $cond;
    }

    private const LEVELS = [['||'], ['&&'], ['==', '!='], ['<', '<=', '>', '>='], ['+', '-'], ['*', '/', '%']];

    private function binary(int $level): array
    {
        if ($level >= count(self::LEVELS)) {
            return $this->unary();
        }
        $left = $this->binary($level + 1);
        while ($this->isOp(...self::LEVELS[$level])) {
            $op = $this->tokens[$this->pos++][1];
            $left = ['bin', $op, $left, $this->binary($level + 1)];
        }

        return $left;
    }

    private function unary(): array
    {
        if ($this->isOp('-', '!')) {
            $op = $this->tokens[$this->pos++][1];

            return ['un', $op, $this->unary()];
        }

        return $this->primary();
    }

    private function primary(): array
    {
        $t = $this->peek();
        if (! $t) {
            throw new ExpressionError('Rumus belum selesai.');
        }
        $this->pos++;
        if ($t[0] === 'num' || $t[0] === 'str' || $t[0] === 'lit') {
            return ['lit', $t[1]];
        }
        if ($t[0] === 'op' && $t[1] === '(') {
            $e = $this->pipe();
            $this->expect(')');

            return $e;
        }
        if ($t[0] === 'id') {
            if ($this->isOp('(')) {
                $name = strtolower($t[1]);
                if (! isset(self::FUNCTIONS[$name])) {
                    throw new ExpressionError("Fungsi tidak dikenal: {$t[1]}()");
                }

                return ['call', $name, $this->args()];
            }

            return ['path', explode('.', $t[1])];
        }
        throw new ExpressionError('Tidak terduga: "'.$t[1].'"');
    }

    private function args(): array
    {
        $this->expect('(');
        $args = [];
        if (! $this->isOp(')')) {
            do {
                $args[] = $this->pipe();
            } while ($this->isOp(',') && ++$this->pos);
        }
        $this->expect(')');

        return $args;
    }

    // ------------------------------------------------------------------ evaluation

    private static function run(array $n, array $scope): mixed
    {
        switch ($n[0]) {
            case 'lit':
                return $n[1];
            case 'path':
                return self::path($scope, $n[1]);
            case 'if':
                return self::truthy(self::run($n[1], $scope)) ? self::run($n[2], $scope) : self::run($n[3], $scope);
            case 'un':
                $v = self::run($n[2], $scope);

                return $n[1] === '!' ? ! self::truthy($v) : -self::num($v);
            case 'bin':
                if ($n[1] === '&&') {
                    return self::truthy(self::run($n[2], $scope)) && self::truthy(self::run($n[3], $scope));
                }
                if ($n[1] === '||') {
                    return self::truthy(self::run($n[2], $scope)) || self::truthy(self::run($n[3], $scope));
                }

                return self::binop($n[1], self::run($n[2], $scope), self::run($n[3], $scope));
            case 'call':
                $fn = $n[1];
                if ($fn === 'if') {
                    $a = $n[2];

                    return self::truthy(isset($a[0]) ? self::run($a[0], $scope) : null) ? (isset($a[1]) ? self::run($a[1], $scope) : null) : (isset($a[2]) ? self::run($a[2], $scope) : null);
                }

                return self::call($fn, array_map(fn ($a) => self::run($a, $scope), $n[2]));
        }

        return null;
    }

    /** a dotted path; through a list it maps the rest over its items */
    private static function path(mixed $v, array $parts): mixed
    {
        foreach ($parts as $i => $p) {
            if (is_array($v) && array_is_list($v)) {
                $rest = array_slice($parts, $i);

                return array_map(fn ($x) => self::path($x, $rest), $v);
            }
            if (! is_array($v) || ! array_key_exists($p, $v)) {
                return null;
            }
            $v = $v[$p];
        }

        return $v;
    }

    public static function truthy(mixed $v): bool
    {
        if (is_array($v)) {
            return $v !== [];
        }
        if (is_string($v)) {
            return trim($v) !== '' && $v !== '0';
        }

        return (bool) $v;
    }

    private static function num(mixed $v): float
    {
        if (is_array($v)) {
            return array_sum(array_map(fn ($x) => self::num($x), $v));
        }
        if ($v instanceof CarbonInterface) {
            return (float) $v->timestamp;
        }

        return is_numeric($v) ? (float) $v : (is_bool($v) ? (float) $v : 0.0);
    }

    private static function binop(string $op, mixed $a, mixed $b): mixed
    {
        $numeric = fn ($x) => $x === null || is_numeric($x) || is_bool($x);
        if ($op === '+' && (! $numeric($a) || ! $numeric($b))) {
            return self::str($a).self::str($b);
        }
        if (in_array($op, ['==', '!='], true)) {
            $eq = ($numeric($a) && $numeric($b) && $a !== null && $b !== null) ? abs(self::num($a) - self::num($b)) < 1e-9
                : mb_strtolower(trim(self::str($a))) === mb_strtolower(trim(self::str($b)));

            return $op === '==' ? $eq : ! $eq;
        }
        if (in_array($op, ['<', '<=', '>', '>='], true)) {
            $c = ($numeric($a) && $numeric($b)) || $a instanceof CarbonInterface || $b instanceof CarbonInterface
                ? self::num(self::dateOrSelf($a)) <=> self::num(self::dateOrSelf($b)) : strcmp(self::str($a), self::str($b));

            return match ($op) { '<' => $c < 0, '<=' => $c <= 0, '>' => $c > 0, default => $c >= 0 };
        }
        $x = self::num($a);
        $y = self::num($b);

        return match ($op) {
            '+' => $x + $y, '-' => $x - $y, '*' => $x * $y,
            '/' => $y == 0.0 ? null : $x / $y,
            '%' => $y == 0.0 ? null : fmod($x, $y),
        };
    }

    private static function dateOrSelf(mixed $v): mixed
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) ? self::toDate($v) : $v;
    }

    public static function toDate(mixed $v): ?CarbonInterface
    {
        if ($v instanceof CarbonInterface) {
            return $v->copy()->setTimezone('Asia/Jakarta');
        }
        if ($v === null || $v === '' || is_array($v)) {
            return null;
        }
        try {
            return Carbon::parse((string) $v)->setTimezone('Asia/Jakarta');
        } catch (\Throwable) {
            return null;
        }
    }

    /** the key of a record's own plain text */
    public const PLAIN = '_text';

    /** a value as plain text (no format by type) */
    public static function str(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'Ya' : 'Tidak',
            is_float($v) => self::fmtNumber($v, 2),
            is_array($v) && isset($v[self::PLAIN]) => $v[self::PLAIN],
            is_array($v) => implode(', ', array_filter(array_map(fn ($x) => self::str($x), $v), fn ($s) => $s !== '')),
            $v instanceof CarbonInterface => $v->format('d/m/Y'),
            default => (string) $v,
        };
    }

    public static function fmtNumber(float $v, int $decimals = 2, bool $fixed = false): string
    {
        $s = number_format($v, $decimals, ',', '.');

        return ! $fixed && str_contains($s, ',') ? rtrim(rtrim($s, '0'), ',') : $s;
    }

    private static function flat(array $args): array
    {
        $out = [];
        array_walk_recursive($args, function ($x) use (&$out) {
            $out[] = $x;
        });

        return $out;
    }

    private static function call(string $fn, array $a): mixed
    {
        $s = fn (int $i) => self::str($a[$i] ?? null);
        $n = fn (int $i) => self::num($a[$i] ?? null);
        $list = fn () => is_array($a[0] ?? null) ? array_values($a[0]) : (isset($a[0]) ? [$a[0]] : []);
        $nums = fn () => array_map(fn ($x) => self::num($x), array_filter(self::flat($a), fn ($x) => $x !== null && $x !== ''));

        return match ($fn) {
            'upper' => mb_strtoupper($s(0)),
            'lower' => mb_strtolower($s(0)),
            'title' => mb_convert_case($s(0), MB_CASE_TITLE),
            'trim' => trim($s(0)),
            'len' => is_array($a[0] ?? null) ? count($a[0]) : mb_strlen($s(0)),
            'left' => mb_substr($s(0), 0, max(0, (int) $n(1))),
            'right' => (int) $n(1) > 0 ? mb_substr($s(0), -(int) $n(1)) : '',
            'substr' => mb_substr($s(0), (int) $n(1), isset($a[2]) ? (int) $n(2) : null),
            'replace' => str_replace($s(1), $s(2), $s(0)),
            'contains' => $s(1) !== '' && mb_stripos($s(0), $s(1)) !== false,
            'concat' => implode('', array_map(fn ($x) => self::str($x), $a)),
            'default' => self::truthy($a[0] ?? null) || (is_numeric($a[0] ?? null)) ? $a[0] : ($a[1] ?? ''),
            'empty' => ! self::truthy($a[0] ?? null) && ! is_numeric($a[0] ?? null),
            'number' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : self::fmtNumber($n(0), isset($a[1]) ? (int) $n(1) : 2, isset($a[1])),
            'money' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : self::fmtNumber($n(0), 2, true),
            'rupiah' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : 'Rp '.self::fmtNumber($n(0), 2, true),
            'terbilang' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : Terbilang::rupiah($n(0)),
            'words' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : Terbilang::words($n(0)),
            'round' => round($n(0), (int) ($a[1] ?? 0)),
            'floor' => floor($n(0)),
            'ceil' => ceil($n(0)),
            'abs' => abs($n(0)),
            'percent' => ($a[0] ?? null) === null || ($a[0] ?? '') === '' ? '' : self::fmtNumber($n(0), isset($a[1]) ? (int) $n(1) : 2).'%',
            'roman' => self::roman((int) $n(0)),
            'sum' => array_sum($nums()),
            'avg' => ($v = $nums()) ? array_sum($v) / count($v) : null,
            'min' => ($v = $nums()) ? min($v) : null,
            'max' => ($v = $nums()) ? max($v) : null,
            'count' => is_array($a[0] ?? null) ? count(array_filter($a[0], fn ($x) => $x !== null && $x !== '')) : (int) (($a[0] ?? null) !== null),
            'first' => $list()[0] ?? null,
            'last' => ($l = $list()) ? $l[count($l) - 1] : null,
            'join' => implode(isset($a[1]) ? $s(1) : ', ', array_filter(array_map(fn ($x) => self::str($x), $list()), fn ($x) => $x !== '')),
            'unique' => array_values(array_unique(array_map(fn ($x) => self::str($x), $list()))),
            'date' => ($d = self::toDate($a[0] ?? null)) ? $d->locale('id')->translatedFormat(isset($a[1]) ? $s(1) : 'd/m/Y') : '',
            'time' => ($d = self::toDate($a[0] ?? null)) ? $d->format('H:i') : '',
            'year' => ($d = self::toDate($a[0] ?? null)) ? $d->year : null,
            'month' => ($d = self::toDate($a[0] ?? null)) ? $d->month : null,
            'day' => ($d = self::toDate($a[0] ?? null)) ? $d->day : null,
            'monthname' => ($d = self::toDate($a[0] ?? null)) ? $d->locale('id')->translatedFormat('F') : '',
            'dayname' => ($d = self::toDate($a[0] ?? null)) ? $d->locale('id')->translatedFormat('l') : '',
            'adddays' => ($d = self::toDate($a[0] ?? null)) ? $d->addDays((int) $n(1)) : null,
            'daysbetween' => ($d = self::toDate($a[0] ?? null)) && ($e = self::toDate($a[1] ?? null)) ? (int) $d->startOfDay()->diffInDays($e->startOfDay(), false) : null,
            'today' => now('Asia/Jakarta')->startOfDay(),
            'now' => now('Asia/Jakarta'),
            default => throw new ExpressionError("Fungsi tidak dikenal: {$fn}()"),
        };
    }

    private static function roman(int $n): string
    {
        if ($n <= 0 || $n > 3999) {
            return (string) $n;
        }
        $out = '';
        foreach (['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $r => $v) {
            while ($n >= $v) {
                $out .= $r;
                $n -= $v;
            }
        }

        return $out;
    }
}
