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
use GlpiPlugin\Telephonyinventory\Menu;
use GlpiPlugin\Telephonyinventory\MenuPage;

// Page d'usage, seule entrée de menu du plugin (Parc > Inventaire téléphonie) : droit de lecture du
// plugin. Onglets : postes connus, firmware,
// import (droit de modification du plugin), journal des imports.
Session::checkRight(Menu::RIGHTNAME, READ);

$tab = MenuPage::tab((string) ($_GET['tab'] ?? ''));
$data = MenuPage::data($tab, $tab === MenuPage::TAB_IMPORT ? (string) ($_GET['preview'] ?? '') : '', $_GET);

Html::header($data['page_title'] . ' - ' . $data['menu_title'], '', 'assets', Menu::class);
TemplateRenderer::getInstance()->display('@telephonyinventory/menu.html.twig', $data);
Html::footer();
