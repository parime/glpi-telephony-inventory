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

namespace GlpiPlugin\Telephonyinventory\Tests\Integration;

use GlpiPlugin\Telephonyinventory\Compat\Http;
use GlpiPlugin\Telephonyinventory\PluginVersion;

/**
 * "Plugin version" component with the real GLPI cache (storage and removal on uninstall), and the
 * outgoing HTTP calls through the GLPI core client, against the test GLPI itself (localhost): a
 * status code is returned, never thrown; a network failure throws.
 */
final class VersionCacheHttpTest extends IntegrationTestCase
{
    public function testStateIsStoredInTheGlpiCacheAndRemovedOnUninstall(): void
    {
        global $GLPI_CACHE;

        $calls = 0;
        $fetch = static function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'headers' => [], 'body' => (string) json_encode([
                'tag_name' => 'v99.0.0',
                'html_url' => 'https://github.com/parime/glpi-plugin-template/releases/tag/v99.0.0',
                'assets'   => [],
            ])];
        };
        PluginVersion::uninstall('telephonyinventory');

        $status = (new PluginVersion('telephonyinventory', 'parime/glpi-plugin-template', '0.1.0', $fetch))->status();
        $this->assertSame(PluginVersion::STATE_UPDATE_AVAILABLE, $status['state']);
        $this->assertIsArray($GLPI_CACHE->get(PluginVersion::cacheKey('telephonyinventory')));

        // Second display within 12 hours: read from the cache, GitHub is not called again.
        (new PluginVersion('telephonyinventory', 'parime/glpi-plugin-template', '0.1.0', $fetch))->status();
        $this->assertSame(1, $calls);

        PluginVersion::uninstall('telephonyinventory');
        $this->assertNull($GLPI_CACHE->get(PluginVersion::cacheKey('telephonyinventory')));
    }

    public function testHttpReturnsStatusCodesAndThrowsOnNetworkFailure(): void
    {
        if (class_exists(\Glpi\Toolbox\HttpClient::class)) {
            $this->markTestSkipped('GLPI 12: the core client refuses localhost (private network) by design.');
        }

        $missing = Http::get('http://localhost/plugins/telephonyinventory/front/does-not-exist.php', [], 5);
        $this->assertSame(404, $missing['status']);
        $this->assertIsString($missing['body']);
        $this->assertIsArray($missing['headers']);

        $this->expectException(\Throwable::class);
        Http::get('http://telephonyinventory-test.invalid/', [], 2);
    }

    public function testUrlRefusedByGlpiAllowlistIsNeverFetched(): void
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            $this->markTestSkipped('GLPI 12: no GLPI_SERVERSIDE_URL_ALLOWLIST, the core HttpClient applies its own policy.');
        }

        // Le port n'est pas contrôlé : un connecteur sur un port explicite reste joignable.
        $this->assertTrue(Http::isAllowedByGlpi('https://allowlist.example.test:8443/version.json'));
        $this->assertTrue(Http::isAllowedByGlpi('https://user:secret@allowlist.example.test/version.json'));
        $this->assertSame(
            'https://allowlist.example.test/version.json?a=1',
            Http::withoutPortAndCredentials('https://user:secret@allowlist.example.test:8443/version.json?a=1')
        );

        // Liste restreinte par l'administrateur : un autre hôte est refusé, avec ou sans port.
        $allowlist = ['#^https://only\.example\.test/#'];
        $this->assertTrue(Http::isAllowedByGlpi('https://only.example.test:9443/api', $allowlist));
        $this->assertFalse(Http::isAllowedByGlpi('https://other.example.test/api', $allowlist));
        $this->assertFalse(Http::isAllowedByGlpi('https://other.example.test:9443/api', $allowlist));
        $this->assertFalse(Http::isAllowedByGlpi('http://only.example.test/api', $allowlist));

        // Protocole refusé par la liste par défaut : exception, avant tout accès réseau.
        $url = 'ftp://allowlist.example.test/version.json';
        $this->assertFalse(Http::isAllowedByGlpi($url));
        try {
            Http::get($url, [], 2);
            $this->fail('An URL refused by GLPI_SERVERSIDE_URL_ALLOWLIST must not be fetched.');
        } catch (\RuntimeException $e) {
            $this->assertSame(Http::ERROR_URL_NOT_ALLOWED, $e->getCode());
        }
    }
}
