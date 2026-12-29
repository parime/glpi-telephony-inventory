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

use GlpiPlugin\Telephonyinventory\FirmwareExport;
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\NetworkView;

// Export CSV de la vue « Hors réseaux connus », avec les mêmes filtres et les mêmes droits que l'écran.
Session::checkRight(Menu::RIGHTNAME, READ);

$rows = NetworkView::apply(NetworkView::rows(), NetworkView::filters($_GET));

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="phones-networks.csv"');
header('X-Content-Type-Options: nosniff');
echo FirmwareExport::csv(NetworkView::lines($rows));
