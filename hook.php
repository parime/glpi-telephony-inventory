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

use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\Install\InitialRights;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\PhoneSearch;
use GlpiPlugin\Telephonyinventory\PluginVersion;

/**
 * Installation et désinstallation. Règles communes (vérifiées par le contrôle de sécurité) :
 * - DDL via $DB->doQuery() seul (jamais « or die() ») ou via Migration ; pas de SQL brut ailleurs ;
 * - la désinstallation retire tout ce que le plugin a écrit dans les tables du cœur (droits,
 *   configuration, notifications, liens de documents, suivis, notes, journaux, règles…), par la
 *   classe du cœur quand elle existe.
 */

function plugin_telephonyinventory_install(): bool
{
    // Droits créés à la première installation seulement, et accordés au Super-Admin et au profil
    // de la personne qui installe (#32) ; une mise à jour garde les réglages des profils.
    InitialRights::install();
    Installer::install(new Migration(PLUGIN_TELEPHONYINVENTORY_VERSION));

    return true;
}

function plugin_telephonyinventory_uninstall(): bool
{
    ProfileRight::deleteProfileRights(['plugin_telephonyinventory']);
    Installer::uninstall();
    Config::uninstall();
    PluginVersion::uninstall('telephonyinventory');

    return true;
}

/**
 * Colonnes et critères de recherche ajoutés à la liste des téléphones de GLPI (#91).
 *
 * @param string $itemtype
 * @return list<array<string, mixed>>
 */
function plugin_telephonyinventory_getAddSearchOptionsNew($itemtype): array
{
    return $itemtype === 'Phone' ? PhoneSearch::options() : [];
}
