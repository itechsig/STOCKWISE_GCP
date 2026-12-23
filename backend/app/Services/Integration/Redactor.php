<?php

namespace App\Services\Integration;

/** Takes passwords, keys and tokens out of whatever is written to a log. */
final class Redactor
{
    public const MASK = '***';

    private const NAMES = '/(pass(word|wd|phrase)?|secret|token|api[-_ ]?key|apikey|authorization|auth[-_]?key|credential|private[-_]?key|signature|cookie|session|client[-_]?secret|bearer|otp|\bpin\b|cvv)/i';

    public static function isSecret(string $name): bool
    {
        return preg_match(self::NAMES, $name) === 1;
    }

    public static function data(mixed $data): mixed
    {
        if (is_object($data)) {
            $data = (array) $data;
        }
        if (! is_array($data)) {
            return is_string($data) ? self::text($data) : $data;
        }
        foreach ($data as $k => $v) {
            $data[$k] = is_string($k) && self::isSecret($k) && $v !== null && $v !== '' ? self::MASK : self::data($v);
        }

        return $data;
    }

    /** Free text: JSON is redacted by field, otherwise anything that looks like a credential. */
    public static function text(string $text): string
    {
        $text = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{6,}/i', '$1 '.self::MASK, $text) ?? '';
        $text = preg_replace('/\bswk_[A-Za-z0-9]+_[A-Za-z0-9]+/', self::MASK, $text) ?? '';

        return preg_replace('/((?:password|passwd|secret|token|api[-_]?key|apikey|signature)["\']?\s*[=:]\s*["\']?)([^\s"\'&,;}<]+)/i', '$1'.self::MASK, $text) ?? '';
    }

    /** A request / response body as it may be kept: redacted, then cut to the configured size. */
    public static function body(mixed $body): ?string
    {
        if ($body === null || $body === '' || $body === []) {
            return null;
        }
        if (is_string($body)) {
            if (! mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
                return '[binary, '.strlen($body).' bytes]';
            }
            $json = json_decode($body, true);
            $body = is_array($json) ? $json : self::text($body);
        }
        $text = is_string($body) ? $body : (string) json_encode(self::data($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $max = (int) config('integration.log_body_bytes');

        return strlen($text) > $max ? mb_strcut($text, 0, $max, 'UTF-8').'… [cut]' : $text;
    }

    /** A URL with the values of secret-looking query fields masked. */
    public static function url(string $url): string
    {
        return mb_strcut(preg_replace_callback('/([?&])([^=&#]+)=([^&#]*)/', fn ($m) => $m[1].$m[2].'='.(self::isSecret(urldecode($m[2])) ? self::MASK : $m[3]), $url) ?? '', 0, 500, 'UTF-8');
    }
}
