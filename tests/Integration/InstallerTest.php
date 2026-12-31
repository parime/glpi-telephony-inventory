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

use GlpiPlugin\Telephonyinventory\Import;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\ScheduledImport;

/**
 * Issue #50 : la désinstallation retire les tables, les actions automatiques et les notifications ;
 * l'installation les recrée, sans doublon quand elle est relancée. Les instructions de schéma
 * valident la transaction du test : il est sauté si le plugin contient des données.
 */
final class InstallerTest extends IntegrationTestCase
{
    public function testUninstallThenInstallTwice(): void
    {
        global $DB;

        if (countElementsInTable(Installer::PHONES) + countElementsInTable(Installer::IMPORTS)
            + countElementsInTable(Installer::LINES) > 0) {
            $this->markTestSkipped('This instance holds plugin data: it is not uninstalled.');
        }
        // GLPI refuse le DDL dans une transaction : celle du test, vide, est close puis rouverte.
        $DB->commit();
        $migration = static fn (): \Migration => new \Migration(PLUGIN_TELEPHONYINVENTORY_VERSION);
        try {
            Installer::uninstall();
            $DB->clearSchemaCache();
            $this->assertFalse($DB->tableExists(Installer::IMPORTS));
            $this->assertFalse($DB->tableExists(Installer::FIRMWARES));
            $this->assertFalse($DB->tableExists(Installer::LINES));
            $this->assertSame([0, 0, 0], self::declared());

            Installer::install($migration());
            $DB->clearSchemaCache();
            Installer::install($migration());
        } finally {
            $DB->clearSchemaCache();
            Installer::install($migration());
            $DB->beginTransaction();
        }

        $this->assertTrue($DB->tableExists(Installer::PHONES));
        $this->assertTrue($DB->tableExists(Installer::FIRMWARES));
        $this->assertTrue($DB->tableExists(Installer::LINES));
        foreach (['automatic', 'pending', 'error'] as $field) {
            $this->assertTrue($DB->fieldExists(Installer::IMPORTS, $field), $field);
        }
        foreach (['user_agent', 'written_ip', 'items_devicefirmwares_id'] as $field) {
            $this->assertTrue($DB->fieldExists(Installer::PHONES, $field), $field);
        }
        $this->assertSame([count(ScheduledImport::TASKS), 3, 2], self::declared());
        foreach (array_keys(ScheduledImport::TASKS) as $source) {
            $this->assertFalse(ScheduledImport::isEnabled($source));
        }
    }

    /** @return array{0: int, 1: int, 2: int} actions automatiques, notifications, gabarits */
    private static function declared(): array
    {
        return [
            countElementsInTable('glpi_crontasks', ['itemtype' => Import::class]),
            countElementsInTable('glpi_notifications', ['itemtype' => Import::class]),
            countElementsInTable('glpi_notificationtemplates', ['itemtype' => Import::class]),
        ];
    }
}
