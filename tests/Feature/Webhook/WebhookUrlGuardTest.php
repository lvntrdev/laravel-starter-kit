<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Outgoing webhooks — which addresses may be reached
|--------------------------------------------------------------------------
|
| The DNS lookup is replaced, so nothing here touches the network. The default
| double fails when it is asked: a refusal must not depend on what a resolver
| makes of an odd host.
|
*/

use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookHostNotFound;
use Lvntr\StarterKit\Domain\Webhook\Exceptions\WebhookUrlRefused;
use Lvntr\StarterKit\Domain\Webhook\WebhookUrlGuard;
use Lvntr\StarterKit\Tests\TestCase;

uses(TestCase::class);

/** @param  list<string>|null  $ips  null when the guard must decide without a lookup */
function whgGuard(?array $ips = null): WebhookUrlGuard
{
    return new class($ips) extends WebhookUrlGuard
    {
        /** @param  list<string>|null  $ips */
        public function __construct(private readonly ?array $ips) {}

        protected function lookup(string $host): array
        {
            return $this->ips ?? throw new LogicException("Unexpected lookup of [{$host}].");
        }
    };
}

it('returns the host, the port and every address', function (string $url, array $ips, array $expected): void {
    expect(whgGuard($ips)->resolve($url))->toBe($expected);
})->with([
    'name' => ['https://Hooks.Example.com/in?a=1', ['93.184.216.34', '2606:4700::1111', '93.184.216.34'], ['host' => 'hooks.example.com', 'port' => 443, 'ips' => ['93.184.216.34', '2606:4700::1111']]],
    'port' => ['https://hooks.example.com:8443', ['93.184.216.34'], ['host' => 'hooks.example.com', 'port' => 8443, 'ips' => ['93.184.216.34']]],
    'upper case scheme' => ['HTTPS://hooks.example.com', ['93.184.216.34'], ['host' => 'hooks.example.com', 'port' => 443, 'ips' => ['93.184.216.34']]],
    'xn-- and digits' => ['https://xn--rnek-5qa.1und1.example', ['93.184.216.34'], ['host' => 'xn--rnek-5qa.1und1.example', 'port' => 443, 'ips' => ['93.184.216.34']]],
]);

it('takes a public IP without a lookup', function (string $url, string $ip): void {
    expect(whgGuard()->resolve($url))->toBe(['host' => $ip, 'port' => 443, 'ips' => [$ip]]);
})->with([
    'IPv4' => ['https://93.184.216.34/in', '93.184.216.34'],
    'IPv6' => ['https://[2606:4700::1111]/in', '2606:4700::1111'],
]);

it('refuses an address that is not a plain https URL', function (string $url, string $reason): void {
    expect(fn () => whgGuard()->resolve($url))->toThrow(WebhookUrlRefused::class, __("sk-webhooks.errors.{$reason}"));
})->with([
    'http' => ['http://hooks.example.com', 'url_scheme'],
    'ftp' => ['ftp://hooks.example.com', 'url_scheme'],
    'file' => ['file:///etc/passwd', 'url_invalid'],
    'no scheme' => ['hooks.example.com/in', 'url_invalid'],
    'empty' => ['', 'url_invalid'],
    'port zero' => ['https://hooks.example.com:0', 'url_invalid'],
    'line break' => ["https://hooks.example.com/\r\nX: 1", 'url_invalid'],
    'control character in the host' => ["https://hooks\x01.example.com", 'url_invalid'],
    'user' => ['https://user@hooks.example.com', 'url_credentials'],
    'user and password' => ['https://user:pass@hooks.example.com', 'url_credentials'],
    'empty user' => ['https://@hooks.example.com', 'url_credentials'],
    'trailing dot' => ['https://hooks.example.com.', 'host_invalid'],
    'trailing dot on an IP' => ['https://127.0.0.1.', 'host_invalid'],
    'percent-encoded' => ['https://127%2E0%2E0%2E1', 'host_invalid'],
    'not ASCII' => ['https://örnek.example', 'host_invalid'],
    'full-width digits' => ['https://１２７.0.0.1', 'host_invalid'],
    'backslash' => ['https://hooks.example.com\\.evil.example', 'host_invalid'],
    'decimal' => ['https://2130706433', 'host_invalid'],
    'hexadecimal' => ['https://0x7f000001', 'host_invalid'],
    'mixed' => ['https://0x7f.0.0.0x1', 'host_invalid'],
    'octal' => ['https://0177.0.0.1', 'host_invalid'],
    'short' => ['https://127.1', 'host_invalid'],
    'zone id' => ['https://[fe80::1%25eth0]', 'host_invalid'],
    'open bracket' => ['https://[::1', 'host_invalid'],
]);

it('refuses a host with an address that is not public', function (string $ip): void {
    $literal = str_contains($ip, ':') ? "[{$ip}]" : $ip;

    expect(fn () => whgGuard()->resolve("https://{$literal}/in"))
        ->toThrow(WebhookUrlRefused::class, __('sk-webhooks.errors.host_private', ['host' => $ip]))
        // One among public ones is enough.
        ->and(fn () => whgGuard(['93.184.216.34', $ip])->resolve('https://hooks.example.com'))
        ->toThrow(WebhookUrlRefused::class, __('sk-webhooks.errors.host_private', ['host' => 'hooks.example.com']));
})->with([
    'loopback' => '127.0.0.1',
    'private 10' => '10.0.0.5',
    'private 172' => '172.16.0.1',
    'private 192' => '192.168.1.1',
    'cloud metadata' => '169.254.169.254',
    'Azure host agent' => '168.63.129.16',
    'carrier NAT' => '100.64.0.1',
    'unspecified' => '0.0.0.0',
    'multicast' => '224.0.0.1',
    'broadcast' => '255.255.255.255',
    '6to4 relay' => '192.88.99.1',
    'IPv6 loopback' => '::1',
    'IPv6 unspecified' => '::',
    'IPv6 unique local' => 'fd00::1',
    'IPv6 link local' => 'fe80::1',
    'IPv6 site local' => 'fec0::1',
    'IPv6 multicast' => 'ff02::1',
    'IPv4-mapped' => '::ffff:127.0.0.1',
    'IPv4-mapped in hex' => '::ffff:7f00:1',
    'IPv4-compatible' => '::127.0.0.1',
    'NAT64' => '64:ff9b::7f00:1',
    'NAT64 local use' => '64:ff9b:1::a00:1',
    '6to4' => '2002:7f00:1::1',
    'Teredo' => '2001::1',
]);

it('tells a name that does not resolve from a refusal', function (): void {
    expect(fn () => whgGuard([])->resolve('https://gone.example.com/in?token=sentinel'))
        ->toThrow(WebhookHostNotFound::class, __('sk-webhooks.errors.host_not_found', ['host' => 'gone.example.com']));
});

it('reaches the internal network only when the app opens it', function (): void {
    config()->set('starter-kit.webhooks.allow_private_hosts', true);

    expect(whgGuard(['10.0.0.5'])->resolve('http://billing.internal/in'))->toBe(['host' => 'billing.internal', 'port' => 80, 'ips' => ['10.0.0.5']])
        ->and(whgGuard()->resolve('https://[::1]:8443'))->toBe(['host' => '::1', 'port' => 8443, 'ips' => ['::1']])
        ->and(fn () => whgGuard()->resolve('ftp://10.0.0.5'))->toThrow(WebhookUrlRefused::class)
        ->and(fn () => whgGuard()->resolve('http://user@10.0.0.5'))->toThrow(WebhookUrlRefused::class);

    // A published config may hold a plain string.
    config()->set('starter-kit.webhooks.allow_private_hosts', 'off');
    expect(fn () => whgGuard(['10.0.0.5'])->resolve('https://billing.internal'))->toThrow(WebhookUrlRefused::class);
});
