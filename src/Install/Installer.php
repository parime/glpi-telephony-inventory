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

namespace GlpiPlugin\Telephonyinventory\Install;

use DBConnection;
use Migration;

/**
 * Tables du plugin, créées à l'installation et supprimées à la désinstallation (charte, section 4).
 * Seul endroit du plugin où du SQL est écrit (DDL).
 */
final class Installer
{
    /** Ce que les sources disent de chaque téléphone de GLPI (une ligne par téléphone). */
    public const PHONES = 'glpi_plugin_telephonyinventory_phones';

    /** Journal des imports. */
    public const IMPORTS = 'glpi_plugin_telephonyinventory_imports';

    public static function install(Migration $migration): void
    {
        global $DB;

        $charset = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();
        $sign = DBConnection::getDefaultPrimaryKeySignOption();

        if (!$DB->tableExists(self::PHONES)) {
            $DB->doQuery("CREATE TABLE `" . self::PHONES . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `phones_id` int {$sign} NOT NULL DEFAULT 0,
                `source` varchar(32) NOT NULL DEFAULT '',
                `source_key` varchar(255) NOT NULL DEFAULT '',
                `mac` varchar(17) NOT NULL DEFAULT '',
                `firmware` varchar(255) NOT NULL DEFAULT '',
                `user_agent` varchar(255) NOT NULL DEFAULT '',
                `ip` varchar(64) NOT NULL DEFAULT '',
                `extension` varchar(64) NOT NULL DEFAULT '',
                `last_registration` timestamp NULL DEFAULT NULL,
                `plugin_telephonyinventory_imports_id` int {$sign} NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `phones_id` (`phones_id`),
                KEY `source_key` (`source_key`),
                KEY `mac` (`mac`),
                KEY `last_registration` (`last_registration`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
        if (!$DB->tableExists(self::IMPORTS)) {
            $DB->doQuery("CREATE TABLE `" . self::IMPORTS . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `users_id` int {$sign} NOT NULL DEFAULT 0,
                `source` varchar(32) NOT NULL DEFAULT '',
                `filename` varchar(255) NOT NULL DEFAULT '',
                `created` int NOT NULL DEFAULT 0,
                `updated` int NOT NULL DEFAULT 0,
                `unchanged` int NOT NULL DEFAULT 0,
                `rejected` int NOT NULL DEFAULT 0,
                `details` mediumtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
        // Lot Asterisk (#24) : User-Agent SIP du poste, pour une table créée par une version antérieure.
        $migration->addField(self::PHONES, 'user_agent', "varchar(255) NOT NULL DEFAULT ''", ['after' => 'firmware']);
        $migration->executeMigration();
    }

    public static function uninstall(): void
    {
        global $DB;

        foreach ([self::PHONES, self::IMPORTS] as $table) {
            if ($DB->tableExists($table)) {
                $DB->doQuery("DROP TABLE `" . $table . "`");
            }
        }
    }
}
