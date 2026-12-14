<?php
declare(strict_types=1);

namespace StaticMate;

final class ImageDownloader
{
    private readonly array $allowedHosts;
    private readonly \Closure $resolver;
    private readonly \Closure $transport;

    public function __construct(array $allowedHosts, private readonly int $maxBytes = 5242880,
        ?callable $resolver = null, ?callable $transport = null)
    {
        if ($maxBytes < 1 || $maxBytes > 20971520 || !array_is_list($allowedHosts)) {
            throw new Problem('Invalid image download configuration.');
        }
        $normalized = [];
        foreach ($allowedHosts as $host) {
            if (!is_string($host) || preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D', strtolower($host)) !== 1
                || str_contains($host, '..')) {
                throw new Problem('Configure exact ASCII image download hosts.');
            }
            $normalized[] = strtolower($host);
        }
        $this->allowedHosts = array_values(array_unique($normalized));
        $this->resolver = $resolver === null ? $this->resolve(...) : $resolver(...);
        $this->transport = $transport === null ? $this->curl(...) : $transport(...);
    }

    public function download(string $url): string
    {
        $parts = parse_url($url);
        $raw = [];
        $validAuthority = preg_match('~\Ahttps://([a-z0-9.-]+)(?::([0-9]{1,5}))?(?=[/?#]|\z)~iD', $url, $raw) === 1;
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !is_string($parts['host'] ?? null) || !$validAuthority
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (($parts['port'] ?? 443) !== 443) || (isset($raw[2]) && $raw[2] !== '' && $raw[2] !== '443')
            || strcasecmp($raw[1] ?? '', $parts['host']) !== 0) {
            throw new Problem('Invalid image download URL. Use an allowed HTTPS host.');
        }
        $host = strtolower($parts['host']);
        if (!in_array($host, $this->allowedHosts, true)
            || preg_match('/(?:\A|\.)(?:[0-9]+|0x[0-9a-f]+)\z/', $host) === 1) {
            throw new Problem('Invalid image download URL. Use an allowed HTTPS host.');
        }
        try {
            $addresses = ($this->resolver)($host);
        } catch (\Throwable) {
            throw new Problem('Image download host could not be resolved safely.');
        }
        if (!is_array($addresses) || $addresses === []) {
            throw new Problem('Image download host could not be resolved safely.');
        }
        $public = [];
        foreach (array_values(array_unique($addresses)) as $address) {
            if (!is_string($address) || !$this->publicAddress($address)) {
                throw new Problem('Image download host resolved to an unsafe address.');
            }
            $public[] = $address;
        }
        try {
            $response = ($this->transport)($url, $host, $public[0], $this->maxBytes);
        } catch (Problem $error) {
            throw $error;
        } catch (\Throwable) {
            throw new Problem('Image download failed safely.');
        }
        if (!is_array($response) || !is_int($response['status'] ?? null) || !is_string($response['body'] ?? null)) {
            throw new Problem('Image download failed safely.');
        }
        if ($response['status'] >= 300 && $response['status'] < 400) {
            throw new Problem('Image download redirect is forbidden.');
        }
        if ($response['status'] !== 200) {
            throw new Problem('Image download returned an unsuccessful status.');
        }
        if (strlen($response['body']) > $this->maxBytes) {
            throw new Problem("Image download exceeds the $this->maxBytes bytes limit.");
        }
        return $response['body'];
    }

    private function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (!is_array($records)) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            if (is_string($record['ip'] ?? null)) {
                $addresses[] = $record['ip'];
            }
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }
        return $addresses;
    }

    private function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            // Exclude multicast and the deprecated 6to4 relay block.
            return (ord($packed[0]) & 0xf0) !== 0xe0 && !str_starts_with($packed, "\xc0\x58\x63");
        }
        // IANA allocates global unicast within 2000::/3. Exclude 6to4 and 3fff::/20 too.
        return (ord($packed[0]) & 0xe0) === 0x20
            && !str_starts_with($packed, "\x20\x02")
            && !(str_starts_with($packed, "\x3f\xff") && (ord($packed[2]) & 0xf0) === 0);
    }

    private function curl(string $url, string $host, string $ip, int $maxBytes): array
    {
        if (!extension_loaded('curl')) {
            throw new Problem('Remote image uploads require the PHP cURL extension.');
        }
        $curl = curl_init($url);
        if ($curl === false) {
            throw new Problem('Image download could not start safely.');
        }
        $body = '';
        $overflow = false;
        $pinned = str_contains($ip, ':') ? "[$ip]" : $ip;
        $options = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => ["$host:443:$pinned"],
            CURLOPT_PROXY => '',
            CURLOPT_USERAGENT => 'StaticMate image downloader/1',
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg, image/png, image/webp'],
            CURLOPT_HEADER => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$overflow, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $overflow = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        try {
            if (!curl_setopt_array($curl, $options)) {
                throw new Problem('Image download could not be configured safely.');
            }
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($overflow) {
                throw new Problem("Image download exceeds the $maxBytes bytes limit.");
            }
            if ($ok === false) {
                throw new Problem('Image download failed safely.');
            }
            return ['status' => $status, 'headers' => [], 'body' => $body];
        } finally {
            curl_close($curl);
        }
    }
}
