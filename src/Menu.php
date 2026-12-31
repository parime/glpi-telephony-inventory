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

namespace GlpiPlugin\Telephonyinventory;

use CommonGLPI;

/**
 * Seule entrée de menu d'usage du plugin (Parc > Inventaire téléphonie, charte section 9) : postes,
 * import et journal sont ses onglets (templates/_section_nav.html.twig). Elle n'apparaît qu'avec le
 * droit de lecture du plugin. Page : front/menu.php.
 */
class Menu extends CommonGLPI
{
    public const RIGHTNAME = 'plugin_telephonyinventory';

    /*
     * Pas de redéclaration de $rightname : CommonGLPI la déclare sans type en GLPI 11 et typée
     * « string » en GLPI 12, et une sous-classe ne peut pas satisfaire les deux (erreur fatale
     * « Type of ...::$rightname must be string » en GLPI 12). Le droit est vérifié ici.
     */
    public static function canView(): bool
    {
        return (bool) \Session::haveRight(self::RIGHTNAME, READ);
    }

    public static function getTypeName($nb = 0)
    {
        return __('Telephony inventory', 'telephonyinventory');
    }

    /** Page de configuration du plugin, sur un onglet donné (Config::tab()). */
    public static function configUrl(string $tab): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/telephonyinventory/front/config.php?tab=' . $tab;
    }

    public static function getIcon(): string
    {
        return 'ti ti-phone';
    }
}
