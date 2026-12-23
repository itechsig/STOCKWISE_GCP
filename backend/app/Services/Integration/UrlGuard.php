<?php

namespace App\Services\Integration;

use Closure;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Where STOCKWISE may send a request (SSRF protection). The host is resolved once, every address it has is
 * checked, and the request is pinned to the checked address, so a DNS answer that changes afterwards does not
 * help. Internal addresses pass only when the server's own configuration lists them; loopback, link-local and
 * cloud metadata addresses never.
 */
final class UrlGuard
{
    /** never, whatever the configuration says */
    private const NEVER = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4', '100.100.100.200/32', '192.0.0.192/32',
        '::/128', '::1/128', 'fe80::/10', 'ff00::/8', 'fd00:ec2::254/128',
    ];

    /** @var (Closure(string): list<string>)|null for the tests */
    public static ?Closure $resolver = null;

    /**
     * @return array{url:string, host:string, port:int, ip:string, internal:bool}
     */
    public static function check(string $url, string $field = 'url'): array
    {
        $url = trim($url);
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if ($p === false || $host === '' || ! in_array($scheme, ['https', 'http'], true) || preg_match('/[\s\x00-\x1f\\\\]/', $url)) {
            self::refuse($field, 'Alamat harus berupa URL lengkap, misalnya https://api.contoh.com.');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            self::refuse($field, 'Jangan menulis username atau password di URL. Isi di bagian Authentication.');
        }
        $ips = self::resolve($host);
        if ($ips === []) {
            self::refuse($field, "Alamat {$host} tidak ditemukan (DNS).");
        }
        $internal = false;
        foreach ($ips as $ip) {
            if (IpUtils::checkIp($ip, self::NEVER)) {
                self::refuse($field, "Alamat {$host} menunjuk ke server ini atau alamat yang dilarang.");
            }
            if (! self::isPublic($ip)) {
                if (! self::isInternal($ip)) {
                    self::refuse($field, "Alamat {$host} berada di jaringan internal yang belum didaftarkan di konfigurasi server (INTEGRATION_INTERNAL_NETWORKS).");
                }
                $internal = true;
            }
        }
        if ($scheme === 'http' && config('integration.require_https') && ! $internal) {
            self::refuse($field, 'Alamat internet harus memakai https.');
        }

        return ['url' => $url, 'host' => $host, 'port' => (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80)), 'ip' => $ips[0], 'internal' => $internal];
    }

    /** An address the server's configuration lists as internal. */
    public static function isInternal(?string $ip): bool
    {
        $networks = (array) config('integration.internal_networks');

        return $ip !== null && $networks !== [] && IpUtils::checkIp($ip, $networks);
    }

    private static function isPublic(string $ip): bool
    {
        // IPv4 addresses written inside IPv6 (NAT64, 6to4) could hide an internal one
        if (IpUtils::checkIp($ip, ['64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '2001::/32'])) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } elseif (self::$resolver) {
            $ips = (self::$resolver)($host);
        } else {
            $ips = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                $ips[] = $r['ipv6'] ?? '';
            }
        }

        return array_values(array_unique(array_filter(array_map(self::unwrap(...), $ips), fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
    }

    /** ::ffff:10.0.0.1 is 10.0.0.1 */
    private static function unwrap(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }

        return $ip;
    }

    private static function refuse(string $field, string $why): never
    {
        throw ValidationException::withMessages([$field => $why]);
    }
}
