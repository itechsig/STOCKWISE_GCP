<?php

namespace App\Support\Printing;

/** Numbers in Indonesian words: 1250000 → "satu juta dua ratus lima puluh ribu rupiah". */
final class Terbilang
{
    private const ONES = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

    public static function rupiah(float $n): string
    {
        $whole = (int) floor(abs(round($n, 2)));
        $cents = (int) round((abs($n) - $whole) * 100);
        $s = ($n < 0 ? 'minus ' : '').self::words((float) $whole).' rupiah';
        if ($cents > 0) {
            $s .= ' '.self::words((float) $cents).' sen';
        }

        return ucfirst(trim((string) preg_replace('/\s+/', ' ', $s)));
    }

    public static function words(float $n): string
    {
        $neg = $n < 0;
        $n = abs($n);
        $whole = (int) floor($n);
        $s = $whole === 0 ? 'nol' : trim((string) preg_replace('/\s+/', ' ', self::spell($whole)));
        $frac = round($n - $whole, 2);
        if ($frac > 0) {
            $digits = rtrim(substr(number_format($frac, 2, '.', ''), 2), '0');
            $s .= ' koma '.implode(' ', array_map(fn ($d) => $d === '0' ? 'nol' : self::ONES[(int) $d], str_split($digits)));
        }

        return ($neg ? 'minus ' : '').$s;
    }

    private static function spell(int $n): string
    {
        return match (true) {
            $n < 12 => self::ONES[$n],
            $n < 20 => self::spell($n - 10).' belas',
            $n < 100 => self::spell(intdiv($n, 10)).' puluh '.self::spell($n % 10),
            $n < 200 => 'seratus '.self::spell($n - 100),
            $n < 1000 => self::spell(intdiv($n, 100)).' ratus '.self::spell($n % 100),
            $n < 2000 => 'seribu '.self::spell($n - 1000),
            $n < 1_000_000 => self::spell(intdiv($n, 1000)).' ribu '.self::spell($n % 1000),
            $n < 1_000_000_000 => self::spell(intdiv($n, 1_000_000)).' juta '.self::spell($n % 1_000_000),
            $n < 1_000_000_000_000 => self::spell(intdiv($n, 1_000_000_000)).' miliar '.self::spell($n % 1_000_000_000),
            default => self::spell(intdiv($n, 1_000_000_000_000)).' triliun '.self::spell($n % 1_000_000_000_000),
        };
    }
}
