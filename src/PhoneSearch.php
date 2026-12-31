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

use GlpiPlugin\Telephonyinventory\Install\Installer;
use Phone;

/**
 * Colonnes et critères « Inventaire téléphonie » de la liste native des téléphones (#91) : ce que les
 * sources disent de chaque poste, à afficher, filtrer, trier et exporter dans Parc > Téléphones. Lecture
 * seule, avec le droit de lecture du plugin ; entités et droits des téléphones restent ceux de GLPI.
 */
final class PhoneSearch
{
    /** Identifiants des options de recherche, gardés dans les recherches enregistrées : ne pas changer. */
    public const EXTENSION = 91001;
    public const MAC = 91002;
    public const IP = 91003;
    public const FIRMWARE = 91004;
    public const USER_AGENT = 91005;
    public const SOURCE = 91006;
    public const LAST_REGISTRATION = 91007;

    /** @return list<array<string, mixed>> */
    public static function options(): array
    {
        if (!Menu::canView()) {
            return [];
        }
        $labels = Labels::fields();
        $options = [['id' => 'telephonyinventory', 'name' => Menu::getTypeName()]];
        $columns = [
            self::EXTENSION         => ['extension', $labels['extension'], 'string'],
            self::MAC               => ['mac', $labels['mac'], 'string'],
            self::IP                => ['ip', $labels['ip'], 'string'],
            self::FIRMWARE          => ['firmware', $labels['firmware'], 'string'],
            self::USER_AGENT        => ['user_agent', $labels['user_agent'], 'string'],
            self::SOURCE            => ['source', __('Source', 'telephonyinventory'), 'string'],
            self::LAST_REGISTRATION => ['last_registration', $labels['last_registration'], 'datetime'],
        ];
        foreach ($columns as $id => [$field, $label, $datatype]) {
            $options[] = [
                'id'            => $id,
                'table'         => Installer::PHONES,
                'field'         => $field,
                // GLPI fait précéder le nom de la colonne par celui du groupe : « Inventaire téléphonie - … ».
                'name'          => $label,
                'datatype'      => $datatype,
                // Table sans classe d'élément : GLPI 12 refuse d'afficher une colonne dont il ignore le type.
                'itemtype'      => Phone::class,
                'massiveaction' => false,
                'joinparams'    => ['jointype' => 'child'],
            ];
        }

        return $options;
    }

    /** Liste native des postes absents : dernier enregistrement plus ancien que le délai réglé. */
    public static function absentUrl(int $absentDays): string
    {
        return Phone::getSearchURL() . '?' . http_build_query([
            'reset'    => 'reset',
            'sort'     => [self::LAST_REGISTRATION],
            'order'    => ['ASC'],
            'criteria' => [[
                'link' => 'AND', 'field' => self::LAST_REGISTRATION, 'searchtype' => 'lessthan',
                'value' => '-' . $absentDays . 'DAY',
            ]],
        ]);
    }
}
