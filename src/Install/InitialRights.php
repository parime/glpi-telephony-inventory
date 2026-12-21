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

namespace GlpiPlugin\Telephonyinventory\Install;

use GlpiPlugin\Telephonyinventory\Menu;
use ProfileRight;

/**
 * Droits du plugin à la première installation (#32) : sans eux, même le Super-Admin ne voit ni le
 * menu ni les pages juste après l'activation. Le droit est créé à 0 pour tous les profils, puis
 * accordé en entier au profil Super-Admin et au profil actif de la personne qui installe ; les
 * autres profils restent à 0. Lors d'une mise à jour, rien n'est modifié dès qu'un profil a le
 * droit : les réglages faits dans Administration > Profils sont conservés. Seule exception, un
 * droit accordé à aucun profil (installation faite en 1.0.0) est traité comme une première
 * installation.
 */
final class InitialRights
{
    /** Profil Super-Admin livré par GLPI. */
    public const SUPER_ADMIN_PROFILE = 4;

    /** Tous les droits proposés dans l'onglet du plugin des profils (cf. Profile). */
    public const ALL_RIGHTS = READ | UPDATE | CREATE | PURGE;

    public static function install(): void
    {
        $table = ProfileRight::getTable();
        if (countElementsInTable($table, ['name' => Menu::RIGHTNAME]) === 0) {
            ProfileRight::addProfileRights([Menu::RIGHTNAME]);
        } elseif (countElementsInTable($table, ['name' => Menu::RIGHTNAME, 'rights' => ['>', 0]]) > 0) {
            // Mise à jour : au moins un profil a reçu le droit, les réglages sont conservés.
            return;
        }
        // Droit présent mais accordé à aucun profil : état laissé par la version 1.0.0, où personne
        // ne pouvait se servir du plugin. Il est traité comme une première installation.

        $activeProfile = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        foreach (array_unique([self::SUPER_ADMIN_PROFILE, $activeProfile]) as $profileId) {
            // Seulement un profil existant (le Super-Admin a pu être supprimé).
            if ($profileId > 0 && countElementsInTable(ProfileRight::getTable(), ['profiles_id' => $profileId, 'name' => Menu::RIGHTNAME]) > 0) {
                ProfileRight::updateProfileRights($profileId, [Menu::RIGHTNAME => self::ALL_RIGHTS]);
            }
        }
        // Menu visible tout de suite, sans se reconnecter.
        if ($activeProfile > 0) {
            $_SESSION['glpiactiveprofile'][Menu::RIGHTNAME] = self::ALL_RIGHTS;
        }
    }
}
