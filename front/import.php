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

use GlpiPlugin\Telephonyinventory\AmiClient;
use GlpiPlugin\Telephonyinventory\AmiError;
use GlpiPlugin\Telephonyinventory\FreePbxClient;
use GlpiPlugin\Telephonyinventory\FreePbxError;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\ThreeCxClient;
use GlpiPlugin\Telephonyinventory\ThreeCxError;
use GlpiPlugin\Telephonyinventory\WazoClient;
use GlpiPlugin\Telephonyinventory\WazoError;

// Import en deux temps : dépôt d'un fichier CSV ou lecture de FreePBX, d'Asterisk, de Wazo ou de
// 3CX, puis aperçu (rien n'est écrit), puis confirmation, qui importe exactement ce que l'aperçu a montré.
// POST seulement, CSRF contrôlé par GLPI (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site
// sous GLPI 12) ; droit de modification du plugin ;
// entité choisie vérifiée ; chaque téléphone est ensuite contrôlé par PhoneImporter (droits du cœur).
Session::checkRight(Menu::RIGHTNAME, UPDATE);

$back = Menu::getSearchURL() . '?tab=import';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Html::redirect($back);
}

if (isset($_POST['preview']) || isset($_POST['freepbx']) || isset($_POST['asterisk']) || isset($_POST['wazo'])
    || isset($_POST['threecx'])) {
    $entityId = (int) ($_POST['entities_id'] ?? -1);
    if (!Session::haveAccessToEntity($entityId)) {
        Session::addMessageAfterRedirect(
            htmlescape(__('Choose an entity you have access to.', 'telephonyinventory')),
            false,
            ERROR
        );
        Html::redirect($back);
    }
    if (isset($_POST['threecx'])) {
        // Lecture de 3CX sur demande (jeton du client d'API, puis GET de l'API de configuration).
        $client = ThreeCxClient::fromConfig();
        $inventory = null;
        try {
            $inventory = $client->inventory();
        } catch (ThreeCxError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::sourceErrors()[$e->reason]), false, ERROR);
        }
        if ($inventory === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store(
            (string) json_encode($inventory),
            '3CX ' . $client->host(),
            $entityId,
            PhoneImporter::SOURCE_3CX
        );
        Html::redirect($back . '&preview=' . $token);
    }
    if (isset($_POST['wazo'])) {
        // Lecture de Wazo sur demande (jeton wazo-auth, puis GET de wazo-confd), réglages du plugin.
        $client = WazoClient::fromConfig();
        $inventory = null;
        try {
            $inventory = $client->inventory();
        } catch (WazoError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::sourceErrors()[$e->reason]), false, ERROR);
        }
        if ($inventory === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store(
            (string) json_encode($inventory),
            'Wazo ' . $client->host(),
            $entityId,
            PhoneImporter::SOURCE_WAZO
        );
        Html::redirect($back . '&preview=' . $token);
    }
    if (isset($_POST['asterisk'])) {
        // Lecture d'Asterisk sur demande (AMI : Login, PJSIPShowContacts, Logoff), réglages du plugin.
        $client = AmiClient::fromConfig();
        $contacts = null;
        try {
            $contacts = $client->contacts();
        } catch (AmiError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::sourceErrors()[$e->reason]), false, ERROR);
        }
        if ($contacts === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store(
            (string) json_encode(['read_at' => Session::getCurrentTime(), 'contacts' => $contacts]),
            'Asterisk ' . $client->host(),
            $entityId,
            PhoneImporter::SOURCE_ASTERISK
        );
        Html::redirect($back . '&preview=' . $token);
    }
    if (isset($_POST['freepbx'])) {
        // Lecture de FreePBX sur demande : réglages et secret de la page du plugin, jamais du formulaire.
        $client = FreePbxClient::fromConfig();
        $extensions = null;
        try {
            $extensions = $client->extensions();
        } catch (FreePbxError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::sourceErrors()[$e->reason]), false, ERROR);
        }
        if ($extensions === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store(
            (string) json_encode($extensions),
            'FreePBX ' . $client->host(),
            $entityId,
            PhoneImporter::SOURCE_FREEPBX
        );
        Html::redirect($back . '&preview=' . $token);
    }
    $received = ImportUpload::receive(is_array($_FILES['csv_file'] ?? null) ? $_FILES['csv_file'] : []);
    if (is_string($received)) {
        Session::addMessageAfterRedirect(htmlescape(Labels::fileErrors()[$received]), false, ERROR);
        Html::redirect($back);
    }
    $token = ImportUpload::store($received['content'], $received['filename'], $entityId);
    Html::redirect($back . '&preview=' . $token);
}

$token = (string) ($_POST['token'] ?? '');
$stored = ImportUpload::get($token);
if (isset($_POST['cancel']) || $stored === null) {
    if ($stored === null && !isset($_POST['cancel'])) {
        Session::addMessageAfterRedirect(
            htmlescape(Labels::fileErrors()[ImportUpload::ERROR_EXPIRED]),
            false,
            WARNING
        );
    }
    ImportUpload::forget();
    Html::redirect($back);
}

if (isset($_POST['confirm']) && Session::haveAccessToEntity($stored['entities_id'])) {
    $read = ImportUpload::records($stored);
    ImportUpload::forget();
    if ($read['error'] !== null) {
        Session::addMessageAfterRedirect(htmlescape(Labels::fileErrors()[$read['error']]), false, ERROR);
        Html::redirect($back);
    }
    $result = (new PhoneImporter($stored['entities_id']))->apply(
        $read['records'],
        $stored['source'],
        $stored['filename'],
        $read['rejected']
    );
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Import done: %1$d created, %2$d updated, %3$d unchanged, %4$d refused.', 'telephonyinventory'),
        $result['created'],
        $result['updated'],
        $result['unchanged'],
        $result['rejected']
    )));
    Html::redirect(Menu::getSearchURL() . '?tab=journal');
}

Html::redirect($back);
