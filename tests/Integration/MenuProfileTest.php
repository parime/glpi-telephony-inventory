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
use GlpiPlugin\Telephonyinventory\Profile;

/**
 * Menu entry and rights tab of the profiles: shown only with the plugin right (and, for the tab,
 * the core "profile" right), on an existing profile. Assertions on rights and field names, never
 * on translated texts.
 */
final class MenuProfileTest extends IntegrationTestCase
{
    public function testMenuNeedsThePluginReadRight(): void
    {
        $this->assertFalse(Menu::canView());

        $this->withPluginRight(READ);
        $this->assertTrue(Menu::canView());
        $this->assertNotSame('', Menu::getTypeName());
        $this->assertSame('ti ti-puzzle', Menu::getIcon());
    }

    public function testRightsTabOnlyOnAnExistingProfileWithThePluginRight(): void
    {
        $profile = new \Profile();
        $this->assertTrue($profile->getFromDB(4));
        $tab = new Profile();

        $this->assertSame('', $tab->getTabNameForItem($profile));
        $this->assertFalse(Profile::displayTabContentForItem($profile));

        $this->withPluginRight(READ);
        $this->assertSame('', $tab->getTabNameForItem(new \Profile()));
        $this->assertNotSame('', $tab->getTabNameForItem($profile));
    }

    public function testRightsTabShowsThePluginRight(): void
    {
        $profile = new \Profile();
        $this->assertTrue($profile->getFromDB(4));
        $this->withPluginRight(READ);

        ob_start();
        try {
            $shown = Profile::displayTabContentForItem($profile);
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertTrue($shown);
        $this->assertStringContainsString(Menu::RIGHTNAME, $html);
    }
}
