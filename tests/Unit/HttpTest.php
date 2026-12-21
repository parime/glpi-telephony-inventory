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

use Glpi\Toolbox\HttpClient;
use GlpiPlugin\Telephonyinventory\Compat\Http;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeHttpException;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeResponse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Compat/Http.php';
require_once __DIR__ . '/Fixtures/GlpiHttpClientStub.php';

/**
 * Outgoing HTTP calls (src/Compat/Http.php) through the GLPI 12 core client, replaced by a test
 * double: no GLPI, no network. Checks the options that make the call safe (no redirect, bounded
 * duration, GLPI 12 context of the plugin), that HTTP error codes are returned and never thrown,
 * that a network failure is thrown, and the URL normalization used against the GLPI 11 allowlist.
 * The GLPI 11 path (Toolbox::getGuzzleClient(), Toolbox::isUrlSafe()) is covered by
 * tests/Integration/VersionCacheHttpTest.php in a real GLPI 11.
 */
final class HttpTest extends TestCase
{
    protected function setUp(): void
    {
        HttpClient::$calls = [];
        HttpClient::$handler = null;
    }

    public function testGetSendsASafeRequestThroughTheGlpi12Client(): void
    {
        HttpClient::$handler = static fn (): FakeResponse => new FakeResponse(
            200,
            '{"ok":true}',
            ['Content-Type' => ['application/json', 'ignored'], 'ETag' => ['"abc"']]
        );

        $result = Http::get('https://api.example.test/version.json', ['Accept' => 'application/json'], 7);

        $this->assertSame(
            ['status' => 200, 'body' => '{"ok":true}', 'headers' => ['content-type' => 'application/json', 'etag' => '"abc"']],
            $result
        );
        $this->assertCount(1, HttpClient::$calls);
        $call = HttpClient::$calls[0];
        $this->assertSame(Menu::class, $call['context']);
        $this->assertSame(Http::CONTEXT, $call['context']);
        $this->assertSame('GET', $call['method']);
        $this->assertSame('https://api.example.test/version.json', $call['url']);
        $this->assertSame(['Accept' => 'application/json'], $call['options']['headers']);
        $this->assertSame(0, $call['options']['max_redirects'], 'Redirections must never be followed.');
        $this->assertSame(7, $call['options']['timeout']);
        $this->assertSame(7, $call['options']['max_duration'], 'The total duration must be bounded.');
    }

    public function testTimeoutIsNeverBelowOneSecond(): void
    {
        HttpClient::$handler = static fn (): FakeResponse => new FakeResponse(204);

        Http::get('https://api.example.test/', [], 0);
        Http::get('https://api.example.test/', [], -30);

        foreach (HttpClient::$calls as $call) {
            $this->assertSame(1, $call['options']['timeout']);
            $this->assertSame(1, $call['options']['max_duration']);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function errorStatusProvider(): iterable
    {
        yield 'redirect not followed' => [302];
        yield 'not modified (ETag)' => [304];
        yield 'not found' => [404];
        yield 'rate limited' => [429];
        yield 'server error' => [503];
    }

    /**
     * The core client throws for any 3xx, 4xx or 5xx response: the status must be returned to the
     * caller (cache, ETag, rate limit), with the body and headers of the response.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('errorStatusProvider')]
    public function testHttpErrorStatusIsReturnedNotThrown(int $status): void
    {
        HttpClient::$handler = static function () use ($status): never {
            throw new FakeHttpException(new FakeResponse($status, 'error body', ['Location' => ['https://elsewhere.example.test/']]));
        };

        $result = Http::get('https://api.example.test/missing', [], 5);

        $this->assertSame($status, $result['status']);
        $this->assertSame('error body', $result['body']);
        $this->assertSame(['location' => 'https://elsewhere.example.test/'], $result['headers']);
        $this->assertCount(1, HttpClient::$calls, 'A redirection must not lead to a second request.');
    }

    public function testNetworkFailureIsThrown(): void
    {
        $failure = new \RuntimeException('Could not resolve host');
        HttpClient::$handler = static function () use ($failure): never {
            throw $failure;
        };

        try {
            Http::get('https://unknown.example.test/', [], 2);
            $this->fail('A network failure must be thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testExceptionWithoutUsableResponseIsThrown(): void
    {
        $failure = new class ('broken') extends \RuntimeException {
            public function getResponse(): ?object
            {
                return null;
            }
        };
        HttpClient::$handler = static function () use ($failure): never {
            throw $failure;
        };

        $this->expectExceptionObject($failure);
        Http::get('https://api.example.test/', [], 2);
    }

    public function testEveryUrlIsAllowedWithoutTheGlpi11Allowlist(): void
    {
        // GLPI 12 (no Toolbox::isUrlSafe()): its HttpClient applies its own policy.
        $this->assertFalse(method_exists('Toolbox', 'isUrlSafe'));
        $this->assertTrue(Http::isAllowedByGlpi('https://api.example.test/'));
        $this->assertTrue(Http::isAllowedByGlpi('not an url', ['#^https://only\.example\.test/#']));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function normalizationProvider(): iterable
    {
        yield 'port and credentials removed' => [
            'https://user:secret@api.example.test:8443/version.json?a=1&b=2',
            'https://api.example.test/version.json?a=1&b=2',
        ];
        yield 'scheme lowercased, spaces trimmed' => ['  HTTPS://api.example.test/path  ', 'https://api.example.test/path'];
        yield 'fragment dropped' => ['https://api.example.test/p#frag', 'https://api.example.test/p'];
        yield 'host only' => ['http://api.example.test', 'http://api.example.test'];
        yield 'IPv6 kept in brackets' => ['http://[2001:db8::1]:8080/api', 'http://[2001:db8::1]/api'];
        yield 'no scheme' => ['api.example.test/version.json', null];
        yield 'no host' => ['file:///etc/passwd', null];
        yield 'unparsable' => ['http://:80', null];
        yield 'empty' => ['', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('normalizationProvider')]
    public function testUrlIsNormalizedWithoutPortNorCredentials(string $url, ?string $expected): void
    {
        $this->assertSame($expected, Http::withoutPortAndCredentials($url));
    }
}
