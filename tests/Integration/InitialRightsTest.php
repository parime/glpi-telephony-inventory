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

use GlpiPlugin\Telephonyinventory\Install\InitialRights;
use GlpiPlugin\Telephonyinventory\Menu;

/**
 * Issue #32: on first install, the plugin rights go to the Super-Admin profile and to the
 * installer's active profile only; an update never overwrites rights already set. Assertions on
 * rights values only.
 */
final class InitialRightsTest extends IntegrationTestCase
{
    private const ADMIN_PROFILE    = 3;
    private const OBSERVER_PROFILE = 2;

    /** @return array<int, int> profiles_id => rights */
    private static function pluginRights(): array
    {
        global $DB;
        $rights = [];
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => Menu::RIGHTNAME]]) as $row) {
            $rights[(int) $row['profiles_id']] = (int) $row['rights'];
        }
        return $rights;
    }

    /** State of a database where the plugin was never installed (rolled back after the test). */
    private static function forgetPluginRights(): void
    {
        global $DB;
        $DB->delete('glpi_profilerights', ['name' => Menu::RIGHTNAME]);
    }

    public function testFirstInstallGrantsEverythingToSuperAdminAndTheInstallerOnly(): void
    {
        self::forgetPluginRights();
        $_SESSION['glpiactiveprofile']['id'] = self::ADMIN_PROFILE;

        InitialRights::install();

        $rights = self::pluginRights();
        $this->assertSame(InitialRights::ALL_RIGHTS, $rights[InitialRights::SUPER_ADMIN_PROFILE]);
        $this->assertSame(InitialRights::ALL_RIGHTS, $rights[self::ADMIN_PROFILE]);
        $this->assertSame(0, $rights[self::OBSERVER_PROFILE], 'Other profiles are left without the right.');
        $granted = array_keys(array_filter($rights));
        sort($granted);
        $this->assertSame([self::ADMIN_PROFILE, InitialRights::SUPER_ADMIN_PROFILE], $granted, 'No other profile gets the right.');
        $this->assertSame(InitialRights::ALL_RIGHTS, $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME]);
        $this->assertTrue(Menu::canView(), 'The menu is visible right away, without logging in again.');
    }

    public function testCommandLineInstallWithoutSessionGrantsSuperAdmin(): void
    {
        self::forgetPluginRights();
        unset($_SESSION['glpiactiveprofile']['id']);

        InitialRights::install();

        $rights = self::pluginRights();
        $this->assertSame(InitialRights::ALL_RIGHTS, $rights[InitialRights::SUPER_ADMIN_PROFILE]);
        $this->assertSame(0, $rights[self::ADMIN_PROFILE]);
    }

    public function testAnUpdateFromAnInstallWhereNoProfileHasTheRightGrantsIt(): void
    {
        global $DB;
        // State left by version 1.0.0: the right exists for every profile, at 0 everywhere.
        $DB->update('glpi_profilerights', ['rights' => 0], ['name' => Menu::RIGHTNAME]);
        $count = count(self::pluginRights());
        $_SESSION['glpiactiveprofile']['id'] = self::ADMIN_PROFILE;

        InitialRights::install();

        $rights = self::pluginRights();
        $this->assertCount($count, $rights, 'No duplicate row.');
        $this->assertSame(InitialRights::ALL_RIGHTS, $rights[InitialRights::SUPER_ADMIN_PROFILE]);
        $this->assertSame(InitialRights::ALL_RIGHTS, $rights[self::ADMIN_PROFILE]);
        $this->assertSame(0, $rights[self::OBSERVER_PROFILE]);
    }

    public function testAnUpdateKeepsTheRightsAlreadySet(): void
    {
        global $DB;
        $this->assertNotEmpty(self::pluginRights(), 'The plugin is installed in the test database.');
        $DB->update('glpi_profilerights', ['rights' => READ], ['name' => Menu::RIGHTNAME, 'profiles_id' => InitialRights::SUPER_ADMIN_PROFILE]);
        $DB->update('glpi_profilerights', ['rights' => UPDATE], ['name' => Menu::RIGHTNAME, 'profiles_id' => self::OBSERVER_PROFILE]);
        $before = self::pluginRights();
        $_SESSION['glpiactiveprofile']['id'] = self::ADMIN_PROFILE;

        InitialRights::install();

        $this->assertSame($before, self::pluginRights());
        $this->assertSame(READ, self::pluginRights()[InitialRights::SUPER_ADMIN_PROFILE]);
    }
}
