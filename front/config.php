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
use GlpiPlugin\Telephonyinventory\FirmwareReference;
use GlpiPlugin\Telephonyinventory\FormErrors;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\PhoneMakers;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\ScheduledImport;

// Page de configuration du plugin (Configuration > Plugins > Inventaire téléphonie) : le seul endroit où le
// plugin se règle (charte section 9). Réservée au droit de configuration de GLPI.
Session::checkRight('config', UPDATE);

if (isset($_POST['update'])) {
    // CSRF contrôlé par GLPI avant cette page : jeton _glpi_csrf_token sous GLPI 11, en-têtes
    // Origin et Sec-Fetch-Site sous GLPI 12. Valeurs validées par Config::save().
    foreach (Config::unreadable($_POST) as $field => $source) {
        $message = Labels::unreadableConnection($field, $source);
        FormErrors::add($field, $message);
        Session::addMessageAfterRedirect(htmlescape($message), false, ERROR);
    }
    foreach (Config::save($_POST) as $source) {
        FormErrors::add(Config::secretField($source), Labels::secretRequired($source));
        Session::addMessageAfterRedirect(htmlescape(Labels::secretRequired($source)), false, ERROR);
    }
    ScheduledImport::saveSettings($_POST);
    if (Config::ranges($_POST['remote_ranges'] ?? '')['refused'] > 0) {
        $message = __('Some remote work ranges are not valid and were not saved.', 'telephonyinventory');
        FormErrors::add('remote_ranges', $message);
        Session::addMessageAfterRedirect(htmlescape($message), false, WARNING);
    }
    if (PhoneMakers::custom((string) ($_POST['phone_prefixes'] ?? ''))['refused'] > 0) {
        $message = __('Some MAC prefixes are not valid and were not saved.', 'telephonyinventory');
        FormErrors::add('phone_prefixes', $message);
        Session::addMessageAfterRedirect(htmlescape($message), false, WARNING);
    }
    $refused = FirmwareReference::save(is_array($_POST['firmware'] ?? null) ? $_POST['firmware'] : []);
    foreach (array_filter($refused) as $reason => $count) {
        Session::addMessageAfterRedirect(htmlescape(Labels::firmwareRefusals()[$reason]), false, WARNING);
    }
    // Retour sur l'onglet où l'on travaillait. Un refus est déjà annoncé : le reste est enregistré.
    Session::addMessageAfterRedirect(htmlescape(FormErrors::any() || array_filter($refused) !== []
        ? __('The other settings are saved.', 'telephonyinventory')
        : __('Settings saved.', 'telephonyinventory')));
    Html::redirect(Menu::configUrl(Config::tab($_POST['tab'] ?? '')));
}

// Le secret FreePBX n'est jamais renvoyé au navigateur : seule sa présence est indiquée.
$values = Config::forDisplay();
// Encadré « Version du plugin » (charte section 9 bis) : clé du plugin et dépôt GitHub en paramètres.
$pluginVersion = (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))
    ->status($values['version_check'] === '1');

$title = __('Setup') . ' - ' . Menu::getTypeName();
Html::header($title, '', 'config', 'plugin');
TemplateRenderer::getInstance()->display('@telephonyinventory/config.html.twig', [
    'page_title'     => $title,
    'form_errors'    => FormErrors::take(),
    'active_tab'     => Config::tab($_GET['tab'] ?? ''),
    'values'         => $values,
    'scheduled'      => ScheduledImport::forDisplay(),
    'phone_makers'   => PhoneMakers::registry(),
    'phone_makers_off' => Config::items($values['phone_makers_off']),
    'unmanaged_entities' => array_map('intval', Config::items($values['unmanaged_entities'])),
    'firmware_models' => FirmwareReference::forSettings(),
    'version'        => PLUGIN_TELEPHONYINVENTORY_VERSION,
    'plugin_version' => $pluginVersion,
]);
Html::footer();
