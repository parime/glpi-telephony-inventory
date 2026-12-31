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

use GlpiPlugin\Telephonyinventory\FormErrors;
use GlpiPlugin\Telephonyinventory\ImportBusy;
use GlpiPlugin\Telephonyinventory\ImportUndo;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\IpbxError;
use GlpiPlugin\Telephonyinventory\IpbxSource;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\LineImporter;
use GlpiPlugin\Telephonyinventory\LineSource;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\NetworkPhones;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\ScheduledImport;
use GlpiPlugin\Telephonyinventory\UnmanagedConverter;

// Import en deux temps : dépôt d'un fichier CSV ou lecture de FreePBX, d'Asterisk, de Wazo, de
// 3CX, de Yeastar ou de Cisco CUCM, puis aperçu (rien n'est écrit), puis confirmation, qui importe exactement ce que
// l'aperçu a montré.
// POST seulement, CSRF contrôlé par GLPI (jeton sous GLPI 11, en-têtes Origin et Sec-Fetch-Site
// sous GLPI 12) ; droit de modification du plugin ;
// entité choisie vérifiée ; chaque téléphone est ensuite contrôlé par PhoneImporter (droits du cœur).
Session::checkRight(Menu::RIGHTNAME, UPDATE);

$back = Menu::getSearchURL() . '?tab=import';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Html::redirect($back);
}

// Annulation d'un import, après son aperçu dans le journal : ImportUndo revérifie l'import et les droits.
if (isset($_POST['undo_import'])) {
    $journal = Menu::getSearchURL() . '?tab=journal';
    $importId = (int) ($_POST['id'] ?? 0);
    try {
        $counts = ImportUndo::undo($importId);
    } catch (ImportBusy) {
        Session::addMessageAfterRedirect(
            htmlescape(__('Another import is running. Confirm again in a moment.', 'telephonyinventory')),
            false,
            WARNING
        );
        Html::redirect($journal . '&undo=' . $importId);
    }
    if ($counts === null) {
        Session::addMessageAfterRedirect(
            htmlescape(__('This import can no longer be undone.', 'telephonyinventory')),
            false,
            WARNING
        );
        Html::redirect($journal);
    }
    $kept = $counts[ImportUndo::KEEP_MODIFIED] + $counts[ImportUndo::KEEP_DENIED];
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Import undone. Phones deleted: %1$d; back to their previous values: %2$d; kept: %3$d.', 'telephonyinventory'),
        $counts[ImportUndo::DELETE],
        $counts[ImportUndo::RESTORE],
        $kept
    )), false, $kept > 0 ? WARNING : INFO);
    Html::redirect($journal);
}

// Conversion confirmée des actifs non gérés choisis (#49) : « devices » donne, par équipement, ce que
// l'aperçu a annoncé. Droits vérifiés un par un par NetworkPhones, juste avant l'écriture.
if (isset($_POST['network_convert'])) {
    try {
        $result = (new UnmanagedConverter(NetworkPhones::fromConfig()))->apply(
            is_array($_POST['devices'] ?? null) ? $_POST['devices'] : []
        );
    } catch (ImportBusy) {
        Session::addMessageAfterRedirect(
            htmlescape(__('Another import is running. Confirm again in a moment.', 'telephonyinventory')),
            false,
            WARNING
        );
        Html::redirect($back);
    }
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Conversion done: %1$d new phones, %2$d known phones completed, %3$d refused.', 'telephonyinventory'),
        $result['converted'],
        $result['completed'],
        $result['rejected']
    )), false, $result['rejected'] > 0 ? WARNING : INFO);
    Html::redirect(Menu::getSearchURL() . '?tab=journal');
}

// Lecture des trunks et des numéros publics (#55) : seulement si l'option de la source est activée.
$lineSource = '';
foreach (LineSource::ALL as $source) {
    if (isset($_POST[IpbxSource::prefix($source) . '_numbers']) && LineSource::isEnabled($source)) {
        $lineSource = $source;
    }
}

$requested = array_intersect_key($_POST, array_flip(['preview', ...array_map(IpbxSource::prefix(...), IpbxSource::ALL)]));

if ($lineSource !== '' || $requested !== []) {
    $entityId = (int) ($_POST['entities_id'] ?? -1);
    if (!Session::haveAccessToEntity($entityId)) {
        Session::addMessageAfterRedirect(
            htmlescape(__('Choose an entity you have access to.', 'telephonyinventory')),
            false,
            ERROR
        );
        Html::redirect($back);
    }
    if ($lineSource !== '') {
        $read = null;
        try {
            $read = LineSource::read($lineSource);
        } catch (IpbxError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::lineSourceErrors()[$e->reason]), false, ERROR);
        }
        if ($read === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store($read['content'], $read['filename'], $entityId, $read['source']);
        Html::redirect($back . '&preview=' . $token);
    }
    // Lecture d'un IPBX sur demande : réglages et secrets de la page du plugin, jamais du formulaire.
    foreach (IpbxSource::ALL as $source) {
        if (!isset($_POST[IpbxSource::prefix($source)])) {
            continue;
        }
        $read = null;
        try {
            $read = IpbxSource::read($source);
        } catch (IpbxError $e) {
            Session::addMessageAfterRedirect(htmlescape(Labels::sourceErrors()[$e->reason]), false, ERROR);
        }
        if ($read === null) {
            Html::redirect($back);
        }
        $token = ImportUpload::store($read['content'], $read['filename'], $entityId, $source);
        Html::redirect($back . '&preview=' . $token);
    }
    $received = ImportUpload::receive(is_array($_FILES['csv_file'] ?? null) ? $_FILES['csv_file'] : []);
    if (is_string($received)) {
        FormErrors::add('csv_file', Labels::fileErrors()[$received]);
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
    $lineSource = LineSource::of($stored['source']);
    $read = $lineSource !== '' ? LineSource::records($stored) : ImportUpload::records($stored);
    if ($read['error'] !== null) {
        ImportUpload::forget();
        Session::addMessageAfterRedirect(htmlescape(Labels::fileErrors()[$read['error']]), false, ERROR);
        Html::redirect($back);
    }
    try {
        $result = $lineSource !== ''
            ? (new LineImporter($stored['entities_id']))->apply($read['records'], $lineSource, $stored['filename'], $read['rejected'])
            : (new PhoneImporter($stored['entities_id']))->apply(
                $read['records'],
                $stored['source'],
                $stored['filename'],
                $read['rejected']
            );
    } catch (ImportBusy) {
        // L'aperçu reste en session : il suffit de confirmer à nouveau.
        Session::addMessageAfterRedirect(
            htmlescape(__('Another import is running. Confirm again in a moment.', 'telephonyinventory')),
            false,
            WARNING
        );
        Html::redirect($back . '&preview=' . $token);
    }
    ImportUpload::forget();
    if ($lineSource === '') {
        ScheduledImport::succeeded($stored['source']);
    }
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Import done: %1$d created, %2$d updated, %3$d unchanged, %4$d refused.', 'telephonyinventory'),
        $result['created'],
        $result['updated'],
        $result['unchanged'],
        $result['rejected']
    )));
    if (($result['gone'] ?? 0) > 0) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('No longer given by the source: %d. These lines are kept in GLPI and reported in the Numbers tab.', 'telephonyinventory'),
            $result['gone']
        )), false, WARNING);
    }
    Html::redirect(Menu::getSearchURL() . '?tab=' . ($lineSource !== '' ? 'numbers' : 'journal'));
}

Html::redirect($back);
