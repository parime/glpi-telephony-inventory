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

use GlpiPlugin\Telephonyinventory\FirmwareTicket;
use GlpiPlugin\Telephonyinventory\Labels;
use GlpiPlugin\Telephonyinventory\Menu;

// Création, sur clic seulement, du ticket de mise à jour d'un modèle. POST seulement, CSRF contrôlé
// par GLPI ; droit de lecture du plugin et droit de créer un ticket (vérifié par FirmwareTicket).
Session::checkRight(Menu::RIGHTNAME, READ);
Session::checkRight('ticket', CREATE);

$back = Menu::getSearchURL() . '?tab=firmware';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Html::redirect($back);
}

$outcome = FirmwareTicket::create((int) ($_POST['phonemodels_id'] ?? 0));
Session::addMessageAfterRedirect(
    htmlescape(Labels::firmwareTicketResults()[$outcome['result']]),
    false,
    $outcome['result'] === FirmwareTicket::CREATED ? INFO : WARNING
);
Html::redirect($back);
