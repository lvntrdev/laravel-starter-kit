<?php

declare(strict_types=1);

namespace Lvntr\StarterKit\Domain\Webhook;

use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookHostNotFound;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookUrlRefused;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Keeps webhooks away from the internal network.
 *
 * A name can be pointed at another address at any time, so the check is only
 * worth something when the request then connects to the returned IPs.
 */
class WebhookUrlGuard
{
    /**
     * Ranges FILTER_FLAG_GLOBAL_RANGE accepts. Listed here because the content of
     * IpUtils::PRIVATE_SUBNETS depends on the installed Symfony version.
     */
    private const REFUSED_RANGES = [
        '224.0.0.0/4',     // multicast
        'ff00::/8',        // multicast
        '64:ff9b::/96',    // NAT64: carries an IPv4 address, a private one too
        '64:ff9b:1::/48',  // NAT64, local use
        '192.88.99.0/24',  // 6to4 relay
        'fec0::/10',       // site-local
        '168.63.129.16',   // public by number, but the host agent of every Azure machine
    ];

    /**
     * @return array{host: string, port: int, ips: list<string>} the host in lower case, an IPv6 one without brackets
     *
     * @throws WebhookUrlRefused
     * @throws WebhookHostNotFound
     */
    public function resolve(string $url): array
    {
        $allowPrivate = filter_var(config('starter-kit.webhooks.allow_private_hosts', false), FILTER_VALIDATE_BOOLEAN);

        // parse_url() would replace a control character instead of failing.
        $parts = preg_match('/[\x00-\x20\x7F]/', $url) === 1 ? false : parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || ($parts['port'] ?? null) === 0) {
            throw new WebhookUrlRefused(__('sk-webhooks.errors.url_invalid'));
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'https' && ! ($allowPrivate && $scheme === 'http')) {
            throw new WebhookUrlRefused(__('sk-webhooks.errors.url_scheme'));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookUrlRefused(__('sk-webhooks.errors.url_credentials'));
        }

        $host = $this->host($parts['host']);
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $isIp ? [$host] : array_values(array_unique($this->lookup($host)));

        if ($ips === []) {
            throw new WebhookHostNotFound(__('sk-webhooks.errors.host_not_found', ['host' => $host]));
        }

        foreach ($ips as $ip) {
            if (! $allowPrivate && ! $this->isPublic($ip)) {
                throw new WebhookUrlRefused(__('sk-webhooks.errors.host_private', ['host' => $host]));
            }
        }

        return ['host' => $host, 'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80), 'ips' => $ips];
    }

    /**
     * Only spellings curl reads the same way as this class. It would turn
     * `2130706433`, `0x7f.1` or `127%2E1` into an address nobody has checked.
     */
    private function host(string $host): string
    {
        $host = strtolower($host);

        if (str_starts_with($host, '[')) {
            $ip = substr($host, 1, -1);

            if (str_ends_with($host, ']') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                return $ip;
            }
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        } elseif (
            strlen($host) <= 253
            && preg_match('/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/D', $host) === 1
            // A last label that is a number makes the whole name an IPv4 address.
            && preg_match('/(^|\.)([0-9]+|0x[0-9a-f]*)$/D', $host) !== 1
        ) {
            return $host;
        }

        throw new WebhookUrlRefused(__('sk-webhooks.errors.host_invalid'));
    }

    private function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($ip, [...self::REFUSED_RANGES, ...IpUtils::PRIVATE_SUBNETS]);
    }

    /**
     * The only method that touches the network; tests replace it.
     *
     * @return list<string> every A and AAAA address, empty when the name is unknown
     */
    protected function lookup(string $host): array
    {
        return [
            // The system resolver, so that a name from the hosts file works too.
            ...(gethostbynamel($host) ?: []),
            // A warning is all a failing name server leaves behind.
            ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ];
    }
}
