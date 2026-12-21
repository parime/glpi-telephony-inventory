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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\ImportJournal;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;

// Page d'usage, seule entrée de menu du plugin (Parc > Inventaire téléphonie) : droit de lecture du
// plugin. Onglets : postes connus, import (droit de modification du plugin), journal des imports.
Session::checkRight(Menu::RIGHTNAME, READ);

global $CFG_GLPI;

$canImport = (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE);
$tab = in_array($_GET['tab'] ?? '', ['import', 'journal'], true) ? (string) $_GET['tab'] : 'phones';
if ($tab === 'import' && !$canImport) {
    $tab = 'phones';
}
$url = Menu::getSearchURL();
$tabs = [
    ['key' => 'phones', 'label' => __('Phones', 'telephonyinventory'), 'icon' => 'ti ti-phone'],
    ['key' => 'import', 'label' => __('Import', 'telephonyinventory'), 'icon' => 'ti ti-file-import'],
    ['key' => 'journal', 'label' => __('Import log', 'telephonyinventory'), 'icon' => 'ti ti-history'],
];
$tabs = array_values(array_filter($tabs, static fn (array $t): bool => $t['key'] !== 'import' || $canImport));
foreach ($tabs as &$entry) {
    $entry['url'] = $url . '?tab=' . $entry['key'];
    $entry['active'] = $entry['key'] === $tab;
}
unset($entry);

$absentDays = Config::absentDays(Config::load()['absent_days']);
$data = [
    'tab'         => $tab,
    'tabs'        => $tabs,
    'fields'      => Labels::fields(),
    'presences'   => Labels::presences(),
    'absent_days' => $absentDays,
    'import_url'  => $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/import.php',
];
if ($tab === 'phones') {
    $data['phones'] = PhoneInventory::overview($absentDays);
    $data['can_import'] = $canImport;
    $data['import_tab_url'] = $url . '?tab=import';
} elseif ($tab === 'journal') {
    $data['imports'] = ImportJournal::latest();
    $data['reasons'] = Labels::reasons();
} else {
    $data['entity'] = (int) Session::getActiveEntity();
    $data['columns'] = array_keys(CsvReader::COLUMNS);
    $data['reasons'] = Labels::reasons();
    $data['actions'] = Labels::actions();
    $data['action_badges'] = Labels::actionBadges();
    // Aperçu d'un fichier déposé : relu depuis la session, rien n'est encore écrit.
    $token = (string) ($_GET['preview'] ?? '');
    $stored = $token !== '' ? ImportUpload::get($token) : null;
    if ($stored !== null && Session::haveAccessToEntity($stored['entities_id'])) {
        $read = CsvReader::read($stored['content']);
        $data['preview'] = [
            'token'    => $token,
            'filename' => $stored['filename'],
            'entity'   => Dropdown::getDropdownName('glpi_entities', $stored['entities_id']),
            'error'    => $read['error'] !== null ? Labels::fileErrors()[$read['error']] : '',
            'rejected' => $read['rejected'],
            'plans'    => (new PhoneImporter($stored['entities_id']))->plan($read['records']),
        ];
    } elseif ($token !== '') {
        Session::addMessageAfterRedirect(
            htmlescape(Labels::fileErrors()[ImportUpload::ERROR_EXPIRED]),
            false,
            WARNING
        );
    }
}

Html::header(Menu::getTypeName(), '', 'assets', Menu::class);
TemplateRenderer::getInstance()->display('@telephonyinventory/menu.html.twig', $data);
Html::footer();
