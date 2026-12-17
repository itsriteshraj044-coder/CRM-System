<?php
declare(strict_types=1);

namespace App\Core;

/** cURL HTTP client used for Meta Graph API, WhatsApp, SMS gateways and outgoing webhooks. */
final class Http
{
    /** Optional fake transport for tests: fn(string $method, string $url, array $opts): array{status:int, body:string} */
    public static ?\Closure $fake = null;

    /** @return array{status:int, body:string, json:?array, error:?string} */
    public static function request(string $method, string $url, array $opts = []): array
    {
        $method = strtoupper($method);
        $pin = !empty($opts['public_only']) ? self::publicTarget($url) : null;
        if (self::$fake) {
            $r = (self::$fake)($method, $url, $opts);
            return ['status' => $r['status'], 'body' => $r['body'], 'json' => json_decode($r['body'], true), 'error' => null];
        }
        $headers = $opts['headers'] ?? [];
        $ch = curl_init();
        $query = $opts['query'] ?? [];
        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $curl = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_TIMEOUT        => $opts['timeout'] ?? 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'NexaCRM/1.0 (+https)',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($pin) {
            // Connect to the exact address that was validated (defeats DNS rebinding between check and use).
            $ip = str_contains($pin['ip'], ':') ? '[' . $pin['ip'] . ']' : $pin['ip'];
            $curl[CURLOPT_RESOLVE] = [$pin['host'] . ':' . $pin['port'] . ':' . $ip];
        }
        if (isset($opts['json'])) {
            $curl[CURLOPT_POSTFIELDS] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif (isset($opts['form'])) {
            $curl[CURLOPT_POSTFIELDS] = http_build_query($opts['form']);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif (isset($opts['body'])) {
            $curl[CURLOPT_POSTFIELDS] = $opts['body'];
        }
        if (isset($opts['basic'])) {
            $curl[CURLOPT_USERPWD] = $opts['basic'][0] . ':' . $opts['basic'][1];
        }
        $headers[] = 'Accept: application/json';
        $curl[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $curl);
        $body = curl_exec($ch);
        $error = $body === false ? curl_error($ch) : null;
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $body = $body === false ? '' : (string) $body;
        return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true), 'error' => $error];
    }

    /**
     * SSRF guard for user-supplied URLs: http(s) only, and every IPv4 *and* IPv6 address the host resolves to
     * must be public. Returns the address to pin the connection to.
     * @return array{host:string, port:int, ip:string}
     */
    public static function publicTarget(string $url): array
    {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');
        if (!$p || !in_array($scheme, ['http', 'https'], true) || empty($p['host'])) {
            throw new \RuntimeException('URL must be a valid http(s) URL');
        }
        $host = trim(strtolower($p['host']), '[]');
        $port = (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if (!$ips) {
            throw new \RuntimeException('Host does not resolve');
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new \RuntimeException('URL must point to a public internet address');
            }
        }
        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        $bin = (string) inet_pton($ip);
        if (strlen($bin) === 4) {
            // 100.64.0.0/10 (carrier-grade NAT) and 0.0.0.0/8 are not flagged by PHP.
            $n = unpack('N', $bin)[1];
            return !(($n & 0xFFC00000) === 0x64400000 || ($n >> 24) === 0);
        }
        $hex = bin2hex($bin);
        // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::/96) embed an IPv4 address: check that one.
        if (str_starts_with($hex, '00000000000000000000ffff') || str_starts_with($hex, '0064ff9b0000000000000000')) {
            return self::isPublicIp((string) inet_ntop(substr($bin, 12)));
        }
        $first = hexdec(substr($hex, 0, 4));
        // fc00::/7 unique-local and fe80::/10 link-local.
        return !(($first & 0xFE00) === 0xFC00 || ($first & 0xFFC0) === 0xFE80);
    }

    public static function get(string $url, array $query = [], array $opts = []): array
    {
        return self::request('GET', $url, $opts + ['query' => $query]);
    }

    public static function post(string $url, array $opts = []): array
    {
        return self::request('POST', $url, $opts);
    }
}
