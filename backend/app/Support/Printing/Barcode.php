<?php

namespace App\Support\Printing;

use InvalidArgumentException;

/**
 * Barcodes for print designs, drawn as SVG (no library): Code 128 (set B, printable ASCII) and QR Code
 * (byte mode, error correction M, the smallest version that holds the text, the mask with the lowest penalty).
 * The QR encoder follows ISO/IEC 18004 the way Project Nayuki's reference does.
 */
final class Barcode
{
    // ------------------------------------------------------------------ Code 128

    private const C128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222',
        '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321',
        '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
        '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224',
        '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
        '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /** @return list<int> the bar / space widths in modules, starting with a bar */
    public static function code128(string $text): array
    {
        if ($text === '' || strlen($text) > 80 || preg_match('/[^\x20-\x7E]/', $text)) {
            throw new InvalidArgumentException('Barcode 128: hanya huruf, angka dan tanda baca biasa, maks 80.');
        }
        $codes = [104];
        foreach (str_split($text) as $c) {
            $codes[] = ord($c) - 32;
        }
        $sum = 104;
        foreach (array_slice($codes, 1) as $i => $v) {
            $sum += ($i + 1) * $v;
        }
        $codes[] = $sum % 103;
        $codes[] = 106;
        $widths = [];
        foreach ($codes as $v) {
            foreach (str_split(self::C128[$v]) as $w) {
                $widths[] = (int) $w;
            }
        }

        return $widths;
    }

    public static function code128Svg(string $text): string
    {
        $widths = self::code128($text);
        $quiet = 10;
        $total = array_sum($widths) + 2 * $quiet;
        $x = $quiet;
        $rects = '';
        foreach ($widths as $i => $w) {
            if ($i % 2 === 0) {
                $rects .= 'M'.$x.' 0h'.$w.'v1h-'.$w.'z';
            }
            $x += $w;
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' 1" preserveAspectRatio="none" shape-rendering="crispEdges" style="width:100%;height:100%;display:block">'
            .'<path d="'.$rects.'" fill="#000"/></svg>';
    }

    // ------------------------------------------------------------------ QR Code

    /** error correction M, by version (index 0 unused) */
    private const ECC_PER_BLOCK = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];

    private const BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];

    private int $size = 0;

    /** @var array<int, array<int, bool>> [y][x] */
    private array $mod = [];

    /** @var array<int, array<int, bool>> */
    private array $fn = [];

    /** @return array<int, array<int, bool>> the modules, [row][column], true = dark */
    public static function qr(string $text): array
    {
        $data = array_values(unpack('C*', $text) ?: []);
        for ($ver = 1; $ver <= 40; $ver++) {
            $cap = self::dataCodewords($ver) * 8;
            $bits = 4 + ($ver < 10 ? 8 : 16) + 8 * count($data);
            if ($bits <= $cap) {
                return (new self)->encode($data, $ver);
            }
        }
        throw new InvalidArgumentException('QR: teks terlalu panjang.');
    }

    public static function qrSvg(string $text): string
    {
        $m = self::qr($text);
        $n = count($m);
        $q = 4;
        $d = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $d .= 'M'.($x + $q).' '.($y + $q).'h1v1h-1z';
                }
            }
        }
        $s = $n + 2 * $q;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$s.' '.$s.'" shape-rendering="crispEdges" style="height:100%;max-width:100%;display:block">'
            .'<rect width="'.$s.'" height="'.$s.'" fill="#fff"/><path d="'.$d.'" fill="#000"/></svg>';
    }

    private static function rawModules(int $ver): int
    {
        $r = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $na = intdiv($ver, 7) + 2;
            $r -= (25 * $na - 10) * $na - 55;
            if ($ver >= 7) {
                $r -= 36;
            }
        }

        return $r;
    }

    private static function dataCodewords(int $ver): int
    {
        return intdiv(self::rawModules($ver), 8) - self::ECC_PER_BLOCK[$ver] * self::BLOCKS[$ver];
    }

    private function encode(array $data, int $ver): array
    {
        // the bit stream: byte mode, count, data, terminator, padding
        $bits = [];
        $put = function (int $v, int $len) use (&$bits) {
            for ($i = $len - 1; $i >= 0; $i--) {
                $bits[] = ($v >> $i) & 1;
            }
        };
        $put(4, 4);
        $put(count($data), $ver < 10 ? 8 : 16);
        foreach ($data as $b) {
            $put($b, 8);
        }
        $cap = self::dataCodewords($ver) * 8;
        $put(0, min(4, $cap - count($bits)));
        $put(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) {
            $put($pad, 8);
        }
        $codewords = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $codewords[] = array_reduce($byte, fn ($a, $b) => ($a << 1) | $b, 0);
        }
        $all = $this->withEcc($codewords, $ver);

        $this->size = $ver * 4 + 17;
        $this->mod = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fn = $this->mod;
        $this->functionPatterns($ver);
        $this->place($all);

        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->mask($mask);
            $this->formatBits($mask);
            $p = $this->penalty();
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $best = $mask;
            }
            $this->mask($mask); // undo (xor)
        }
        $this->mask($best);
        $this->formatBits($best);

        return $this->mod;
    }

    private function withEcc(array $data, int $ver): array
    {
        $numBlocks = self::BLOCKS[$ver];
        $eccLen = self::ECC_PER_BLOCK[$ver];
        $raw = intdiv(self::rawModules($ver), 8);
        $short = $numBlocks - $raw % $numBlocks;
        $shortLen = intdiv($raw, $numBlocks);
        $div = self::rsDivisor($eccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $len = $shortLen - $eccLen + ($i < $short ? 0 : 1);
            $dat = array_slice($data, $k, $len);
            $k += $len;
            $ecc = self::rsRemainder($dat, $div);
            if ($i < $short) {
                $dat[] = 0;
            }
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        for ($i = 0, $n = count($blocks[0]); $i < $n; $i++) {
            foreach ($blocks as $j => $b) {
                if ($i !== $shortLen - $eccLen || $j >= $short) {
                    $out[] = $b[$i];
                }
            }
        }

        return $out;
    }

    private static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z & 0xFF;
    }

    private static function rsDivisor(int $degree): array
    {
        $r = array_fill(0, $degree, 0);
        $r[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $r[$j] = self::gfMul($r[$j], $root);
                if ($j + 1 < $degree) {
                    $r[$j] ^= $r[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }

        return $r;
    }

    private static function rsRemainder(array $data, array $div): array
    {
        $r = array_fill(0, count($div), 0);
        foreach ($data as $b) {
            $f = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($div as $i => $c) {
                $r[$i] ^= self::gfMul($c, $f);
            }
        }

        return $r;
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->mod[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function functionPatterns(int $ver): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $pos = $this->alignment($ver);
        $na = count($pos);
        for ($i = 0; $i < $na; $i++) {
            for ($j = 0; $j < $na; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->formatBits(0); // reserve the area
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $bit);
                $this->set($b, $a, $bit);
            }
        }
    }

    private function alignment(int $ver): array
    {
        if ($ver === 1) {
            return [];
        }
        $na = intdiv($ver, 7) + 2;
        $step = $ver === 32 ? 26 : (int) ceil(($ver * 4 + 4) / ($na * 2 - 2)) * 2;
        $out = [6];
        for ($p = $this->size - 7; count($out) < $na; $p -= $step) {
            array_splice($out, 1, 0, [$p]);
        }

        return $out;
    }

    private function formatBits(int $mask): void
    {
        $data = (0 << 3) | $mask; // error correction M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn (int $i) => (($bits >> $i) & 1) === 1;
        $n = $this->size;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $n - 15 + $i, $bit($i));
        }
        $this->set(8, $n - 8, true);
    }

    private function place(array $codewords): void
    {
        $n = $this->size;
        $i = 0;
        $total = count($codewords) * 8;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($v = 0; $v < $n; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $up = (($right + 1) & 2) === 0;
                    $y = $up ? $n - 1 - $v : $v;
                    if (! $this->fn[$y][$x] && $i < $total) {
                        $this->mod[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function mask(int $m): void
    {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($this->fn[$y][$x]) {
                    continue;
                }
                $flip = match ($m) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $this->mod[$y][$x] = ! $this->mod[$y][$x];
                }
            }
        }
    }

    /** rules 1 (runs), 2 (2×2 blocks), 3 (finder-like) and 4 (balance) of the standard */
    private function penalty(): int
    {
        $n = $this->size;
        $p = 0;
        $finder = [[1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0], [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]];
        foreach ([false, true] as $col) {
            for ($a = 0; $a < $n; $a++) {
                $run = 1;
                $line = [];
                for ($b = 0; $b < $n; $b++) {
                    $line[] = $col ? $this->mod[$b][$a] : $this->mod[$a][$b];
                }
                for ($b = 1; $b < $n; $b++) {
                    if ($line[$b] === $line[$b - 1]) {
                        $run++;
                        if ($run === 5) {
                            $p += 3;
                        } elseif ($run > 5) {
                            $p++;
                        }
                    } else {
                        $run = 1;
                    }
                }
                $bits = array_map(fn ($v) => $v ? 1 : 0, $line);
                for ($b = 0; $b + 11 <= $n; $b++) {
                    $seg = array_slice($bits, $b, 11);
                    if ($seg === $finder[0] || $seg === $finder[1]) {
                        $p += 40;
                    }
                }
            }
        }
        $dark = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $dark += $this->mod[$y][$x] ? 1 : 0;
                if ($y < $n - 1 && $x < $n - 1) {
                    $c = $this->mod[$y][$x];
                    if ($c === $this->mod[$y][$x + 1] && $c === $this->mod[$y + 1][$x] && $c === $this->mod[$y + 1][$x + 1]) {
                        $p += 3;
                    }
                }
            }
        }
        $k = (int) ceil(abs($dark * 20 - $n * $n * 10) / ($n * $n)) - 1;

        return $p + max(0, $k) * 10;
    }
}
