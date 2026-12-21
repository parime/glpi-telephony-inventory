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
 * autres profils restent à 0. Lors d'une mise à jour (droit déjà présent), rien n'est modifié :
 * les réglages faits dans Administration > Profils sont conservés.
 */
final class InitialRights
{
    /** Profil Super-Admin livré par GLPI. */
    public const SUPER_ADMIN_PROFILE = 4;

    /** Tous les droits proposés dans l'onglet du plugin des profils (cf. Profile). */
    public const ALL_RIGHTS = READ | UPDATE | CREATE | PURGE;

    public static function install(): void
    {
        if (countElementsInTable(ProfileRight::getTable(), ['name' => Menu::RIGHTNAME]) > 0) {
            return;
        }
        ProfileRight::addProfileRights([Menu::RIGHTNAME]);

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
