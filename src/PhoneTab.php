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
use Glpi\Application\View\TemplateRenderer;
use Phone;
use Session;

/**
 * Onglet « IPBX » des téléphones de GLPI : adresse MAC, adresse IP, firmware, extension et dernier
 * enregistrement SIP lus dans les sources, avec la présence du poste. Lecture seule.
 */
class PhoneTab extends CommonGLPI
{
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::canSee($item)) {
            return '';
        }

        return self::createTabEntry(__('IPBX', 'telephonyinventory'), 0, static::class, 'ti ti-phone-call');
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem() : droits vérifiés ici.
        if (!$item instanceof Phone || !self::canSee($item)) {
            return false;
        }
        TemplateRenderer::getInstance()->display(
            '@telephonyinventory/phone_tab.html.twig',
            self::data((int) $item->getID())
        );

        return true;
    }

    /** @return array<string, mixed> */
    public static function data(int $phonesId): array
    {
        $row = PhoneInventory::forPhone($phonesId);
        $presence = Presence::of(
            $row['last_registration'] ?? null,
            ScheduledImport::referenceTime((string) ($row['source'] ?? '')),
            Config::absentDays(Config::load()['absent_days'])
        );

        return [
            'row'            => $row,
            'network'        => KnownNetworks::forSession()->describe((string) ($row['ip'] ?? '')),
            'fields'         => Labels::fields(),
            'presence'       => $presence,
            'presence_label' => Labels::presences()[$presence],
            'presence_badge' => Presence::badge($presence),
            'absent_days'    => Config::absentDays(Config::load()['absent_days']),
            'import_url'     => Menu::getSearchURL() . '?tab=import',
            'can_import'     => (bool) Session::haveRight(Menu::RIGHTNAME, UPDATE),
        ];
    }

    /** Droit de lecture du plugin et du téléphone lui-même (son entité). */
    private static function canSee(CommonGLPI $item): bool
    {
        return $item instanceof Phone && !$item->isNewItem() && Menu::canView() && $item->can($item->getID(), READ);
    }
}
