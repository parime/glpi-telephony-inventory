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

/**
 * Inventaire téléphonie : objets Téléphone natifs de GLPI tenus à jour depuis les IPBX (import CSV,
 * FreePBX, Asterisk, Wazo, 3CX, Yeastar, Cisco CUCM), en lecture seule vers les IPBX. Charte commune :
 * https://github.com/parime/glpi-plugin-template/blob/main/CHARTE.md
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\FirmwareReference;
use GlpiPlugin\Telephonyinventory\Import;
use GlpiPlugin\Telephonyinventory\LineInventory;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneTab;
use GlpiPlugin\Telephonyinventory\Profile;

define('PLUGIN_TELEPHONYINVENTORY_VERSION', '1.11.0');
define('PLUGIN_TELEPHONYINVENTORY_MIN_GLPI', '11.0.0');
define('PLUGIN_TELEPHONYINVENTORY_MAX_GLPI', '12.99.99');

/** @return array<string, mixed> */
function plugin_version_telephonyinventory(): array
{
    return [
        'name'         => 'Telephony inventory',
        'version'      => PLUGIN_TELEPHONYINVENTORY_VERSION,
        'author'       => 'Vincent GUILLOTTE',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/parime/glpi-telephony-inventory',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_TELEPHONYINVENTORY_MIN_GLPI, 'max' => PLUGIN_TELEPHONYINVENTORY_MAX_GLPI],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_telephonyinventory_check_prerequisites(): bool
{
    return true;
}

/** @param bool $verbose */
function plugin_telephonyinventory_check_config($verbose = false): bool
{
    return true;
}

function plugin_init_telephonyinventory(): void
{
    global $PLUGIN_HOOKS;

    // Onglet des profils : attribuer les droits du plugin depuis l'interface.
    Plugin::registerClass(Profile::class, ['addtabon' => ['Profile']]);
    // Onglet « IPBX » des téléphones : ce que les sources disent du poste.
    Plugin::registerClass(PhoneTab::class, ['addtabon' => ['Phone']]);
    // Notifications de l'import planifié (échec, postes à confirmer) dans Configuration > Notifications.
    Plugin::registerClass(Import::class, ['notificationtemplates_types' => true]);
    // Un téléphone supprimé définitivement emporte sa ligne dans la table du plugin.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['telephonyinventory'] = [
        'Phone'      => [PhoneInventory::class, 'onPhonePurge'],
        // Un modèle supprimé emporte sa version de firmware de référence.
        'PhoneModel' => [FirmwareReference::class, 'onModelPurge'],
        // Une ligne supprimée emporte ce que les sources disent de ce trunk ou de ce numéro.
        'Line'       => [LineInventory::class, 'onLinePurge'],
    ];

    // Charte, section 9 : tous les réglages dans la page du plugin (Configuration > Plugins)...
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['telephonyinventory'] = 'front/config.php';
    // Secrets des sources chiffrés par GLPI (GLPIKey) et masqués dans l'historique des réglages ;
    // rechiffrés par « bin/console security:change_key ».
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['telephonyinventory'] = Config::SECURED;
    // ... et une seule entrée de menu d'usage, dans le secteur natif qui convient.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['telephonyinventory'] = ['assets' => Menu::class];

    // Charte, section 8 : classes bg-X-subtle / text-X-emphasis / border-X-subtle des couleurs
    // nommées de Tabler (orange, blue, green...), absentes de GLPI et de Tabler. Chargée sur toutes
    // les pages, car les badges du plugin peuvent aussi apparaître dans les onglets des fiches du cœur.
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['telephonyinventory'] = ['css/telephonyinventory.css'];
    // Contraste des textes (palettes sombres comprises) : écrans et onglets du plugin seulement.
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['telephonyinventory'][] = 'css/telephonyinventory-screens.css';
    if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/telephonyinventory/front/')) {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['telephonyinventory'][] = 'css/telephonyinventory-page.css';
        // Accessibilité (#97) : aides et erreurs reliées aux champs, tableaux larges au clavier.
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['telephonyinventory'] = ['js/telephonyinventory-a11y.js'];
    }
}
