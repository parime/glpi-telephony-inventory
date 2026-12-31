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
use GlpiPlugin\Telephonyinventory\ScheduledImport;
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

    /** Firmware de référence par modèle de téléphone (#51) et dernier ticket de mise à jour. */
    public const FIRMWARES = 'glpi_plugin_telephonyinventory_firmwares';

    /** Ce que les sources disent de chaque trunk et numéro public (#55), une ligne par ligne de GLPI. */
    public const LINES = 'glpi_plugin_telephonyinventory_lines';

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
                `written_ip` varchar(64) NOT NULL DEFAULT '',
                `items_devicefirmwares_id` int {$sign} NOT NULL DEFAULT 0,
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
                `automatic` tinyint NOT NULL DEFAULT '0',
                `filename` varchar(255) NOT NULL DEFAULT '',
                `created` int NOT NULL DEFAULT 0,
                `updated` int NOT NULL DEFAULT 0,
                `unchanged` int NOT NULL DEFAULT 0,
                `rejected` int NOT NULL DEFAULT 0,
                `pending` int NOT NULL DEFAULT '0',
                `error` varchar(64) NOT NULL DEFAULT '',
                `details` mediumtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                `undo_data` longtext,
                `undo_date` timestamp NULL DEFAULT NULL,
                `undo_users_id` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
        if (!$DB->tableExists(self::FIRMWARES)) {
            $DB->doQuery("CREATE TABLE `" . self::FIRMWARES . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `phonemodels_id` int {$sign} NOT NULL DEFAULT 0,
                `version` varchar(64) NOT NULL DEFAULT '',
                `release_date` date DEFAULT NULL,
                `url` varchar(255) NOT NULL DEFAULT '',
                `tickets_id` int {$sign} NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `phonemodels_id` (`phonemodels_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
        if (!$DB->tableExists(self::LINES)) {
            $DB->doQuery("CREATE TABLE `" . self::LINES . "` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `lines_id` int {$sign} NOT NULL DEFAULT 0,
                `source` varchar(32) NOT NULL DEFAULT '',
                `source_key` varchar(255) NOT NULL DEFAULT '',
                `kind` varchar(16) NOT NULL DEFAULT '',
                `trunk_key` varchar(255) NOT NULL DEFAULT '',
                `host` varchar(255) NOT NULL DEFAULT '',
                `channels` int NOT NULL DEFAULT 0,
                `registration` varchar(16) NOT NULL DEFAULT '',
                `dest_type` varchar(16) NOT NULL DEFAULT '',
                `dest_number` varchar(64) NOT NULL DEFAULT '',
                `dest_name` varchar(255) NOT NULL DEFAULT '',
                `dest_unknown` tinyint NOT NULL DEFAULT 0,
                `written_operators_id` int {$sign} NOT NULL DEFAULT 0,
                `written_users_id` int {$sign} NOT NULL DEFAULT 0,
                `is_gone` tinyint NOT NULL DEFAULT 0,
                `last_seen` timestamp NULL DEFAULT NULL,
                `plugin_telephonyinventory_imports_id` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `lines_id` (`lines_id`),
                KEY `source_key` (`source_key`),
                KEY `source` (`source`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
        // Lot Asterisk (#24) : User-Agent SIP du poste, pour une table créée par une version antérieure.
        $migration->addField(self::PHONES, 'user_agent', "varchar(255) NOT NULL DEFAULT ''", ['after' => 'firmware']);
        // Fiche native tenue à jour (#92) : adresse IP et composant « Firmware » écrits par le plugin.
        $migration->addField(self::PHONES, 'written_ip', "varchar(64) NOT NULL DEFAULT ''", [
            'after' => 'last_registration',
        ]);
        $migration->addField(self::PHONES, 'items_devicefirmwares_id', "int {$sign} NOT NULL DEFAULT 0", [
            'after' => 'written_ip',
        ]);
        // Import planifié (#50) : import automatique ou manuel, postes à confirmer, échec de lecture.
        $migration->addField(self::IMPORTS, 'automatic', "tinyint NOT NULL DEFAULT '0'", ['after' => 'source']);
        $migration->addField(self::IMPORTS, 'pending', "int NOT NULL DEFAULT '0'", ['after' => 'rejected']);
        $migration->addField(self::IMPORTS, 'error', "varchar(64) NOT NULL DEFAULT ''", ['after' => 'pending']);
        // Annulation d'un import manuel : ce qu'il a écrit, puis qui l'a annulé et quand.
        $migration->addField(self::IMPORTS, 'undo_data', 'longtext', ['after' => 'date_creation']);
        $migration->addField(self::IMPORTS, 'undo_date', 'timestamp NULL DEFAULT NULL', ['after' => 'undo_data']);
        $migration->addField(self::IMPORTS, 'undo_users_id', "int {$sign} NOT NULL DEFAULT 0", ['after' => 'undo_date']);
        $migration->executeMigration();
        ScheduledImport::register();
        Notifications::install();
    }

    public static function uninstall(): void
    {
        global $DB;

        \CronTask::unregister('telephonyinventory');
        Notifications::uninstall();
        foreach ([self::PHONES, self::IMPORTS, self::FIRMWARES, self::LINES] as $table) {
            if ($DB->tableExists($table)) {
                $DB->doQuery("DROP TABLE `" . $table . "`");
            }
        }
    }
}
