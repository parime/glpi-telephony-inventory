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

use GlpiPlugin\Telephonyinventory\Menu;
use PHPUnit\Framework\TestCase;

/**
 * Base of the integration tests: each test runs in a database transaction rolled back afterwards,
 * with the rights of the Super-Admin profile in session (plus the plugin right, given by
 * withPluginRight()). The session is restored after each test.
 */
abstract class IntegrationTestCase extends TestCase
{
    private const SUPER_ADMIN_PROFILE = 4;

    /** @var array<string, mixed> */
    private array $session = [];

    protected function setUp(): void
    {
        parent::setUp();
        global $DB;

        $this->session = $_SESSION ?? [];
        $DB->beginTransaction();

        $rights = ['interface' => 'central'];
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['profiles_id' => self::SUPER_ADMIN_PROFILE]]) as $row) {
            $rights[$row['name']] = (int) $row['rights'];
        }
        $_SESSION['glpiactiveprofile'] = ['id' => self::SUPER_ADMIN_PROFILE] + $rights;
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiactiveentities_string'] = '0';
        $this->withPluginRight(0);
    }

    protected function tearDown(): void
    {
        global $DB;

        $DB->rollBack();
        $_SESSION = $this->session;
        parent::tearDown();
    }

    /** Plugin right (READ, UPDATE... or 0) of the profile in session. */
    protected function withPluginRight(int $right): void
    {
        $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = $right;
    }
}
