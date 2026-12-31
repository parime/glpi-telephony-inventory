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

use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\Labels;

/**
 * Plugin settings stored in the GLPI configuration (context plugin:telephonyinventory): defaults, input
 * normalization on save, removal on uninstall.
 */
final class ConfigTest extends IntegrationTestCase
{
    public function testDefaultsWhenNothingIsSaved(): void
    {
        Config::uninstall();

        $this->assertSame(Config::DEFAULTS, Config::load());
    }

    public function testSaveNormalizesTheInput(): void
    {
        Config::save([
            'absent_days'   => '9999',
            'version_check' => '',
            'native_details' => 'on',
            'unknown_key'   => 'ignored',
        ]);
        $config = Config::load();

        $this->assertSame('365', $config['absent_days'], 'Capped at one year');
        $this->assertSame('0', $config['version_check']);
        $this->assertSame('1', $config['native_details']);
        $this->assertSame(array_keys(Config::DEFAULTS), array_keys($config));
    }

    /**
     * The saved secret of each source stays with its server.
     */
    public function testSavedSecretStaysWithItsServer(): void
    {
        $url = static fn (string $key): array => [
            [$key => 'https://pbx.example.org'],
            [[$key => 'https://other.example.org'], [$key => 'https://pbx.example.org:8443'], [$key => 'http://pbx.example.org']],
        ];
        $asterisk = ['asterisk_host' => '2001:db8::10', 'asterisk_port' => '5039', 'asterisk_tls' => '1'];
        $sources = [
            'freepbx'  => ['freepbx_client_secret', ...$url('freepbx_url')],
            'wazo'     => ['wazo_password', ...$url('wazo_url')],
            '3cx'      => ['threecx_client_secret', ...$url('threecx_url')],
            'yeastar'  => ['yeastar_client_secret', ...$url('yeastar_url')],
            // Port 8443 ajouté à une adresse saisie sans port : c'est le même serveur.
            'cucm'     => ['cucm_password', ['cucm_url' => 'https://pbx.example.org:8443'], [
                ['cucm_url' => 'https://other.example.org:8443'], ['cucm_url' => 'https://pbx.example.org:9443'],
            ]],
            'asterisk' => ['asterisk_secret', $asterisk, [
                ['asterisk_host' => '192.0.2.10'] + $asterisk,
                ['asterisk_port' => '5038'] + $asterisk,
                ['asterisk_tls' => ''] + $asterisk,
            ]],
        ];
        foreach ($sources as $source => [$field, $saved, $others]) {
            $source = (string) $source;
            $this->assertSame([], Config::save($saved + [$field => 'fictive-one']), $source);
            $before = Config::load();
            $this->assertSame([], Config::save($saved), $source . ': same server');
            $this->assertSame($before, Config::load(), $source);

            foreach ($others as $other) {
                $this->assertSame([$source], Config::save($other + ['absent_days' => '45']), $source);
                $this->assertSame(['absent_days' => '45'] + $before, Config::load(), $source . ': connection kept');
            }

            $this->assertSame([], Config::save($others[0] + [$field => 'fictive-two']), $source);
            $address = (string) array_key_first($others[0]);
            $this->assertSame($others[0][$address], Config::load()[$address], $source);
            $this->assertNotSame('', Config::load()[$field], $source);

            // Address removed: the secret goes with it.
            $this->assertSame([], Config::save([]), $source);
            $this->assertSame('', Config::load()[$field], $source);
        }
        $this->assertStringContainsString('3CX', Labels::secretRequired('3cx'));
        $this->assertSame('threecx_client_secret', Config::secretField('3cx'));
    }

    public function testUninstallRemovesTheSavedValues(): void
    {
        Config::save(['absent_days' => '0', 'version_check' => '0']);
        $this->assertSame('1', Config::load()['absent_days'], 'At least one day');
        Config::uninstall();

        $this->assertSame(Config::DEFAULTS, Config::load());
    }
}
