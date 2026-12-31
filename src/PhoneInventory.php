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
use Session;

/**
 * Ce que les sources disent de chaque téléphone de GLPI : adresse MAC, adresse IP, firmware,
 * extension et dernier enregistrement SIP (table du plugin, une ligne par téléphone). La fiche du
 * téléphone reste celle de GLPI ; ces valeurs s'affichent dans son onglet « IPBX ».
 */
final class PhoneInventory
{
    /** Postes affichés par l'onglet « Téléphones » ; la liste de GLPI les contient tous. */
    public const DISPLAY_LIMIT = 500;

    /** @return array<string, mixed>|null */
    public static function forPhone(int $phonesId): ?array
    {
        global $DB;

        $criteria = ['FROM' => Installer::PHONES, 'WHERE' => ['phones_id' => $phonesId], 'LIMIT' => 1];
        foreach ($DB->request($criteria) as $row) {
            return $row;
        }

        return null;
    }

    /** Téléphone déjà rapproché d'une adresse MAC lors d'un import précédent, 0 sinon. */
    public static function phoneForMac(string $mac): int
    {
        global $DB;

        $criteria = ['SELECT' => ['phones_id'], 'FROM' => Installer::PHONES, 'WHERE' => ['mac' => $mac], 'LIMIT' => 1];
        foreach ($DB->request($criteria) as $row) {
            return (int) $row['phones_id'];
        }

        return 0;
    }

    /**
     * Téléphones de GLPI qui ont déjà l'une de ces adresses MAC : rapprochés par un import, ou par un
     * de leurs ports réseau. Sans contrôle de droits : à faire sur le résultat.
     *
     * @param list<string> $macs
     * @return list<int>
     */
    public static function phonesForMacs(array $macs): array
    {
        global $DB;

        if ($macs === []) {
            return [];
        }
        $ids = [];
        $links = [
            Installer::PHONES   => ['phones_id', ['mac' => $macs]],
            'glpi_networkports' => ['items_id', ['mac' => $macs, 'itemtype' => Phone::class, 'is_deleted' => 0]],
        ];
        foreach ($links as $table => [$key, $where]) {
            $criteria = ['glpi_phones.is_template' => 0];
            foreach ($where as $field => $value) {
                $criteria[$table . '.' . $field] = $value;
            }
            $iterator = $DB->request([
                'SELECT'     => ['glpi_phones.id'],
                'DISTINCT'   => true,
                'FROM'       => $table,
                'INNER JOIN' => ['glpi_phones' => ['ON' => [$table => $key, 'glpi_phones' => 'id']]],
                'WHERE'      => $criteria,
            ]);
            foreach ($iterator as $row) {
                $ids[] = (int) $row['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /** Téléphone déjà rapproché de cette clé de source (par exemple « freepbx:1001 »), 0 sinon. */
    public static function phoneForSourceKey(string $key): int
    {
        global $DB;

        $criteria = [
            'SELECT' => ['phones_id'], 'FROM' => Installer::PHONES, 'WHERE' => ['source_key' => $key], 'LIMIT' => 1,
        ];
        foreach ($DB->request($criteria) as $row) {
            return (int) $row['phones_id'];
        }

        return 0;
    }

    /**
     * Seul téléphone connu du plugin avec cette extension (import CSV précédent, par exemple) ;
     * 0 si aucun ou plusieurs : jamais de rapprochement ambigu.
     */
    public static function phoneForExtension(string $extension): int
    {
        global $DB;

        $criteria = [
            'SELECT' => ['phones_id'],
            'FROM'   => Installer::PHONES,
            'WHERE'  => ['extension' => $extension],
            'LIMIT'  => 2,
        ];
        $found = [];
        foreach ($DB->request($criteria) as $row) {
            $found[] = (int) $row['phones_id'];
        }

        return count($found) === 1 ? $found[0] : 0;
    }

    /**
     * Enregistre ce que la source dit du téléphone. Une valeur inconnue de la source (chaîne vide,
     * null) ne remplace pas la valeur connue.
     */
    public static function save(
        int $phonesId,
        PhoneRecord $record,
        string $source,
        int $importId,
        bool $automatic = false
    ): void {
        global $DB;

        $values = array_filter([
            'mac'               => (string) $record->mac,
            'ip'                => (string) $record->ip,
            'firmware'          => $record->firmware,
            'user_agent'        => $record->userAgent,
            'extension'         => $record->extension,
            'last_registration' => (string) $record->lastRegistration,
        ], static fn (string $value): bool => $value !== '');
        $known = self::forPhone($phonesId);
        // Import planifié : l'adresse MAC et l'extension déjà connues ne changent pas.
        if ($automatic && $known !== null) {
            foreach (['mac', 'extension'] as $field) {
                if ((string) $known[$field] !== '') {
                    unset($values[$field]);
                }
            }
        }
        $values += [
            'source'                               => $source,
            'source_key'                           => $record->key(),
            'plugin_telephonyinventory_imports_id' => $importId,
            'date_mod'                             => Session::getCurrentTime(),
        ];
        if ($known === null) {
            $DB->insert(Installer::PHONES, ['phones_id' => $phonesId] + $values);

            return;
        }
        $DB->update(Installer::PHONES, $values, ['phones_id' => $phonesId]);
    }

    /** Hooks::ITEM_PURGE : un téléphone supprimé définitivement emporte sa ligne. */
    public static function onPhonePurge(\CommonDBTM $item): void
    {
        global $DB;

        if ($item instanceof Phone) {
            $DB->delete(Installer::PHONES, ['phones_id' => (int) $item->getID()]);
        }
    }

    /**
     * Postes connus du plugin, lisibles par la personne et dans les entités de la session, des plus
     * anciennement enregistrés aux plus récents (les absents d'abord).
     *
     * @return list<array<string, mixed>>
     */
    public static function overview(int $absentDays, int $limit = self::DISPLAY_LIMIT): array
    {
        global $DB;

        if (!Phone::canView()) {
            return [];
        }
        $now = (string) Session::getCurrentTime();
        $failing = ScheduledImport::failingSince();
        $rows = [];
        $iterator = $DB->request([
            'SELECT'    => [
                'glpi_phones.id AS phones_id', 'glpi_phones.name', 'glpi_phones.users_id',
                Installer::PHONES . '.mac', Installer::PHONES . '.ip', Installer::PHONES . '.extension',
                Installer::PHONES . '.firmware', Installer::PHONES . '.last_registration',
                Installer::PHONES . '.source',
            ],
            'FROM'      => Installer::PHONES,
            'INNER JOIN' => [
                'glpi_phones' => ['ON' => [Installer::PHONES => 'phones_id', 'glpi_phones' => 'id']],
            ],
            'WHERE'     => ['glpi_phones.is_deleted' => 0, 'glpi_phones.is_template' => 0]
                + getEntitiesRestrictCriteria('glpi_phones'),
            'ORDER'     => [Installer::PHONES . '.last_registration ASC', 'glpi_phones.name ASC'],
            'LIMIT'     => $limit,
        ]);
        $phone = new Phone();
        foreach ($iterator as $row) {
            if (!$phone->can((int) $row['phones_id'], READ)) {
                continue;
            }
            $presence = Presence::of($row['last_registration'], $failing[$row['source']] ?? $now, $absentDays);
            $rows[] = $row + [
                'url'      => Phone::getFormURLWithID((int) $row['phones_id']),
                'user'     => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : '',
                'presence' => $presence,
                'badge'    => Presence::badge($presence),
            ];
        }

        return $rows;
    }
}
