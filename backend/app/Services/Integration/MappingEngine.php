<?php

namespace App\Services\Integration;

use App\Models\Integration\IntegrationFieldMapping;
use App\Models\Unit;
use App\Services\UomConverter;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Turns a record of one system into a record of the other, field by field: take the value (JSON path or a fixed
 * value), change it with functions of a fixed list, give it its type, check it. No code of the administrator runs.
 */
class MappingEngine
{
    public const TYPES = ['string', 'integer', 'decimal', 'boolean', 'date', 'datetime', 'json'];

    /** function => [what it does, its arguments] */
    public const FUNCTIONS = [
        'trim' => ['Remove spaces around', []],
        'upper' => ['Upper case', []],
        'lower' => ['Lower case', []],
        'title' => ['Capitalize words', []],
        'prefix' => ['Add before', ['text']],
        'suffix' => ['Add after', ['text']],
        'replace' => ['Replace text', ['search', 'text']],
        'substring' => ['Take a part', ['start', 'length']],
        'pad_left' => ['Fill up on the left', ['length', 'text']],
        'split' => ['Take the n-th part', ['separator', 'index']],
        'join' => ['Join a list', ['separator']],
        'concat' => ['Add another field', ['path', 'separator']],
        'multiply' => ['Multiply by', ['number']],
        'divide' => ['Divide by', ['number']],
        'add' => ['Add a number', ['number']],
        'round' => ['Round to decimals', ['number']],
        'absolute' => ['Without minus', []],
        'date_format' => ['Read a date written as', ['from']],
        'date_output' => ['Write a date as', ['to']],
        'convert_unit' => ['Convert unit (UOM master)', ['from', 'to']],
        'code_map' => ['Translate codes', ['map', 'otherwise']],
    ];

    public const OPERATORS = ['equals', 'not_equals', 'contains', 'greater', 'less', 'filled', 'empty', 'in'];

    /**
     * @param  iterable<IntegrationFieldMapping>  $fields
     * @return array{record: array<string, mixed>, errors: array<string, string>}
     */
    public function map(iterable $fields, array $source): array
    {
        $record = $errors = [];
        foreach ($fields as $f) {
            if ($f->condition && ! $this->holds($f->condition, $source)) {
                continue;
            }
            try {
                $value = filled($f->source_path) ? JsonPath::get($source, $f->source_path) : $f->static_value;
                foreach ($f->transforms ?? [] as $t) {
                    $value = $this->apply($t, $value, $source);
                }
                if ($value === null || $value === '' || $value === []) {
                    $value = $f->default_value;
                }
                if ($value === null || $value === '') {
                    if ($f->is_required) {
                        $errors[$f->target_field] = 'Required, but empty in the source'.($f->source_path ? " ({$f->source_path})" : '').'.';
                    } elseif (filled($f->source_path)) {
                        JsonPath::set($record, $f->target_field, null);
                    }

                    continue;
                }
                JsonPath::set($record, $f->target_field, $this->cast($value, $f->data_type));
            } catch (InvalidArgumentException $e) {
                $errors[$f->target_field] = $e->getMessage();
            }
        }

        return ['record' => $record, 'errors' => $errors];
    }

    private function holds(array $c, array $source): bool
    {
        $v = JsonPath::get($source, $c['path'] ?? '');
        $w = $c['value'] ?? '';
        $s = is_array($v) ? (string) json_encode($v) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);

        return match ($c['op'] ?? '') {
            'equals' => mb_strtolower($s) === mb_strtolower((string) $w),
            'not_equals' => mb_strtolower($s) !== mb_strtolower((string) $w),
            'contains' => $w !== '' && mb_stripos($s, (string) $w) !== false,
            'greater' => is_numeric($s) && is_numeric($w) && (float) $s > (float) $w,
            'less' => is_numeric($s) && is_numeric($w) && (float) $s < (float) $w,
            'filled' => $v !== null && $v !== '' && $v !== [],
            'empty' => $v === null || $v === '' || $v === [],
            'in' => in_array(mb_strtolower($s), array_map(fn ($x) => mb_strtolower(trim($x)), explode(',', (string) $w)), true),
            default => false,
        };
    }

    private function apply(array $t, mixed $v, array $source): mixed
    {
        $fn = $t['fn'] ?? '';
        if (! isset(self::FUNCTIONS[$fn])) {
            throw new InvalidArgumentException("Unknown function {$fn}.");
        }
        if ($fn === 'join') {
            return is_array($v) ? implode($t['separator'] ?? ', ', array_map(self::str(...), $v)) : $v;
        }
        if ($fn === 'code_map') {
            $map = array_change_key_case((array) ($t['map'] ?? []), CASE_LOWER);
            $key = mb_strtolower(trim(self::str($v)));
            if (array_key_exists($key, $map)) {
                return $map[$key];
            }

            return filled($t['otherwise'] ?? null) ? $t['otherwise'] : ($v === null || $v === '' ? $v : throw new InvalidArgumentException('Code "'.mb_strimwidth(self::str($v), 0, 60, '…').'" has no translation.'));
        }
        if ($fn === 'concat') {
            return trim(self::str($v).($t['separator'] ?? ' ').self::str(JsonPath::get($source, $t['path'] ?? '')), $t['separator'] ?? ' ');
        }
        if ($v === null || $v === '') {
            return $v;
        }
        $number = fn () => is_numeric($n = self::number($v)) ? (float) $n : throw new InvalidArgumentException('"'.mb_strimwidth(self::str($v), 0, 60, '…').'" is not a number.');
        $arg = fn (string $k) => is_numeric($t[$k] ?? null) ? (float) $t[$k] : throw new InvalidArgumentException("{$fn}: {$k} must be a number.");

        return match ($fn) {
            'trim' => trim(self::str($v)),
            'upper' => mb_strtoupper(self::str($v)),
            'lower' => mb_strtolower(self::str($v)),
            'title' => mb_convert_case(self::str($v), MB_CASE_TITLE),
            'prefix' => ($t['text'] ?? '').self::str($v),
            'suffix' => self::str($v).($t['text'] ?? ''),
            'replace' => ($t['search'] ?? '') === '' ? $v : str_replace($t['search'], $t['text'] ?? '', self::str($v)),
            'substring' => mb_substr(self::str($v), (int) ($t['start'] ?? 0), filled($t['length'] ?? null) ? (int) $t['length'] : null),
            'pad_left' => str_pad(self::str($v), min(100, (int) ($t['length'] ?? 0)), ($t['text'] ?? '') === '' ? '0' : $t['text'], STR_PAD_LEFT),
            'split' => trim((($t['separator'] ?? '') === '' ? [self::str($v)] : explode($t['separator'], self::str($v)))[max(0, (int) ($t['index'] ?? 1) - 1)] ?? ''),
            'multiply' => $number() * $arg('number'),
            'divide' => $arg('number') == 0.0 ? throw new InvalidArgumentException('Cannot divide by 0.') : $number() / $arg('number'),
            'add' => $number() + $arg('number'),
            'round' => round($number(), max(0, min(8, (int) ($t['number'] ?? 0)))),
            'absolute' => abs($number()),
            'date_format' => $this->date(self::str($v), $t['from'] ?? null)->toIso8601String(),
            'date_output' => $this->date(self::str($v), null)->format(filled($t['to'] ?? null) ? $t['to'] : 'Y-m-d'),
            'convert_unit' => round($number() * $this->ratio($t['from'] ?? '', $t['to'] ?? ''), 6),
        };
    }

    private function ratio(string $from, string $to): float
    {
        $units = Unit::whereIn('code', [$from, $to])->get()->keyBy('code');
        if (! isset($units[$from], $units[$to])) {
            throw new InvalidArgumentException("Unit {$from} or {$to} is not in the UOM master.");
        }
        try {
            return (float) app(UomConverter::class)->factor($units[$from], $units[$to]);
        } catch (\Throwable) {
            throw new InvalidArgumentException("There is no fixed conversion from {$from} to {$to}.");
        }
    }

    private function cast(mixed $v, string $type): mixed
    {
        if ($type === 'json') {
            return $v;
        }
        if (is_array($v)) {
            throw new InvalidArgumentException('Is a list or an object, a single value was expected.');
        }
        $bad = fn (string $what) => throw new InvalidArgumentException('"'.mb_strimwidth(self::str($v), 0, 60, '…')."\" is not {$what}.");

        return match ($type) {
            'integer' => is_numeric($n = self::number($v)) && (float) $n == floor((float) $n) ? (int) $n : $bad('a whole number'),
            'decimal' => is_numeric($n = self::number($v)) ? (float) $n : $bad('a number'),
            'boolean' => is_bool($v) ? $v : match (mb_strtolower(trim(self::str($v)))) {
                '1', 'true', 'yes', 'y', 'ya', 'active', 'aktif' => true,
                '0', 'false', 'no', 'n', 'tidak', 'inactive', 'nonaktif' => false,
                default => $bad('yes or no'),
            },
            'date' => $this->date(self::str($v), null)->toDateString(),
            'datetime' => $this->date(self::str($v), null)->toIso8601String(),
            default => self::str($v),
        };
    }

    private function date(string $v, ?string $format): Carbon
    {
        try {
            if (filled($format)) {
                // the format decides alone: 03/04/2027 is never guessed
                $d = Carbon::createFromFormat('!'.$format, $v, 'Asia/Jakarta');
                if (! $d || (\DateTime::getLastErrors()['warning_count'] ?? 0) > 0) { // 31/02 is no date
                    throw new InvalidArgumentException;
                }

                return $d;
            }

            return Carbon::parse($v, 'Asia/Jakarta');
        } catch (InvalidFormatException|InvalidArgumentException) {
            throw new InvalidArgumentException('"'.mb_strimwidth($v, 0, 60, '…').'" is not a date'.($format ? " written as {$format}" : '').'.');
        }
    }

    private static function number(mixed $v): mixed
    {
        return is_string($v) ? str_replace([' ', "\u{a0}"], '', $v) : $v;
    }

    private static function str(mixed $v): string
    {
        return is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
    }
}
