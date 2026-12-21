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
            'unknown_key'   => 'ignored',
        ]);
        $config = Config::load();

        $this->assertSame('365', $config['absent_days'], 'Capped at one year');
        $this->assertSame('0', $config['version_check']);
        $this->assertSame(array_keys(Config::DEFAULTS), array_keys($config));
    }

    public function testUninstallRemovesTheSavedValues(): void
    {
        Config::save(['absent_days' => '0', 'version_check' => '0']);
        $this->assertSame('1', Config::load()['absent_days'], 'At least one day');
        Config::uninstall();

        $this->assertSame(Config::DEFAULTS, Config::load());
    }
}
