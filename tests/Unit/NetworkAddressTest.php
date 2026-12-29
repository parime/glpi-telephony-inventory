<?php

/**
 * -------------------------------------------------------------------------
 * Telephony inventory for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-telephony-inventory
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Telephonyinventory\Tests\Unit;

use GlpiPlugin\Telephonyinventory\NetworkAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/NetworkAddress.php';

/** Issue #56 : classement des adresses IPv4 et IPv6. Plages de documentation (RFC 5737, RFC 3849). */
final class NetworkAddressTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        $cases = [
            NetworkAddress::LOCAL => [
                '10.1.2.3', '172.16.0.1', '172.31.255.254', '192.168.1.1', '100.64.0.1', '100.127.255.254',
                '169.254.10.10', '127.0.0.1', '::1', 'fe80::1', 'febf::1', 'fe80::1%eth0', 'fc00::1',
                'fd12:3456::1', 'fec0::1', '::ffff:192.168.1.1', '::ffff:100.64.0.1',
            ],
            NetworkAddress::PUBLIC => [
                '192.0.2.10', '198.51.100.7', '203.0.113.99', '172.15.255.255', '172.32.0.1',
                '100.63.255.255', '100.128.0.1', '169.253.0.1', '2001:db8::1', '::ffff:203.0.113.5',
            ],
            NetworkAddress::UNKNOWN => [
                '', '   ', 'pbx.example.org', '192.0.2.300', '192.0.2.1:5060', '[2001:db8::1]', '0.0.0.0',
                '224.0.0.1', '255.255.255.255', '::', 'ff02::1', '100::1', '::ffff:0.0.0.0', '10.0.0.0/8',
            ],
        ];
        foreach ($cases as $class => $values) {
            foreach ($values as $value) {
                yield $class . ' ' . $value => [$value, $class];
            }
        }
    }

    #[DataProvider('addresses')]
    public function testClassWithoutAnyKnownNetwork(string $address, string $expected): void
    {
        $this->assertSame($expected, NetworkAddress::classify($address, [])['class']);
    }

    public function testDeclaredNetworksAndRemoteRanges(): void
    {
        $declared = [
            7  => NetworkAddress::range('192.168.0.0', '255.255.0.0'),
            8  => NetworkAddress::range('192.168.10.0', '255.255.255.0'),
            9  => NetworkAddress::range('2001:db8:1::', 'ffff:ffff:ffff::'),
            10 => NetworkAddress::range('198.51.100.128', '25'),
        ];
        $remote = [NetworkAddress::cidr('203.0.113.0/28'), NetworkAddress::cidr('2001:db8:2::/48')];
        $classify = static fn (string $ip): array => NetworkAddress::classify($ip, $declared, $remote);

        $this->assertSame(['class' => NetworkAddress::DECLARED, 'network' => 8], $classify('192.168.10.20'));
        $this->assertSame(7, $classify('192.168.11.20')['network']);
        $this->assertSame(7, $classify('::ffff:192.168.11.20')['network']);
        $this->assertSame(9, $classify('2001:db8:1:5::1')['network']);
        $this->assertSame(10, $classify('198.51.100.200')['network']);
        $this->assertSame(NetworkAddress::PUBLIC, $classify('198.51.100.100')['class']);
        $this->assertSame(NetworkAddress::REMOTE, $classify('203.0.113.15')['class']);
        $this->assertSame(NetworkAddress::PUBLIC, $classify('203.0.113.16')['class']);
        $this->assertSame(NetworkAddress::REMOTE, $classify('2001:db8:2::9')['class']);
        $this->assertSame(NetworkAddress::PUBLIC, $classify('2001:db8:3::9')['class']);
        $this->assertSame(NetworkAddress::UNKNOWN, $classify('')['class']);
    }

    public function testInvalidRanges(): void
    {
        foreach (['', 'abc', '192.0.2.0/33', '192.0.2.0/0', '::/0', '2001:db8::/129', '192.0.2.0/24/1', '192.0.2.0/x'] as $value) {
            $this->assertNull(NetworkAddress::cidr($value), $value);
        }
        $this->assertNull(NetworkAddress::range('192.0.2.0', '255.0.255.0'));
        $this->assertNull(NetworkAddress::range('192.0.2.0', 'ffff:ffff::'));
        $this->assertNull(NetworkAddress::range('2001:db8::', '255.255.0.0'));
        $this->assertSame(32, NetworkAddress::cidr('192.0.2.1')['prefix'] ?? null);
        $this->assertSame(24, NetworkAddress::cidr('::ffff:192.0.2.0/120')['prefix'] ?? null);
        $this->assertSame(128, NetworkAddress::cidr('2001:db8::1')['prefix'] ?? null);
    }
}
