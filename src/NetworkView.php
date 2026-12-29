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
 * Vue « Hors réseaux connus » (Parc > Inventaire téléphonie, #56) : chaque poste connu du plugin, des
 * entités de la session et lisible par la personne (Phone::can), classé d'après l'adresse IP de son
 * dernier enregistrement. Par défaut, seuls les postes hors réseaux connus sont listés.
 */
final class NetworkView
{
    /** Filtre par défaut : adresse publique, ou privée non déclarée quand des réseaux sont déclarés. */
    public const OUTSIDE = '';
    public const ALL = 'all';

    /** Lignes affichées à l'écran ; l'export CSV les contient toutes. */
    public const DISPLAY_LIMIT = 500;

    private const CLASSES = [
        NetworkAddress::PUBLIC, NetworkAddress::LOCAL, NetworkAddress::UNKNOWN,
        NetworkAddress::REMOTE, NetworkAddress::DECLARED,
    ];

    /**
     * Tous les postes visibles : adresses publiques d'abord, puis le dernier enregistrement le plus récent.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(?KnownNetworks $networks = null): array
    {
        global $DB;

        if (!Phone::canView()) {
            return [];
        }
        $networks ??= KnownNetworks::forSession();
        $iterator = $DB->request([
            'SELECT'     => [
                'glpi_phones.id AS phones_id', 'glpi_phones.name', 'glpi_phones.entities_id',
                'glpi_phones.locations_id', 'glpi_phones.users_id',
                'glpi_locations.completename AS location', 'glpi_entities.completename AS entity',
                Installer::PHONES . '.ip', Installer::PHONES . '.extension', Installer::PHONES . '.source',
                Installer::PHONES . '.last_registration',
            ],
            'FROM'       => Installer::PHONES,
            'INNER JOIN' => [
                'glpi_phones' => ['ON' => [Installer::PHONES => 'phones_id', 'glpi_phones' => 'id']],
            ],
            'LEFT JOIN'  => [
                'glpi_locations' => ['ON' => ['glpi_phones' => 'locations_id', 'glpi_locations' => 'id']],
                'glpi_entities'  => ['ON' => ['glpi_phones' => 'entities_id', 'glpi_entities' => 'id']],
            ],
            'WHERE'      => ['glpi_phones.is_deleted' => 0, 'glpi_phones.is_template' => 0]
                + getEntitiesRestrictCriteria('glpi_phones'),
            'ORDER'      => [Installer::PHONES . '.last_registration DESC', 'glpi_phones.name ASC', 'glpi_phones.id ASC'],
        ]);
        $phone = new Phone();
        $rows = array_fill_keys(self::CLASSES, []);
        foreach ($iterator as $row) {
            if (!$phone->can((int) $row['phones_id'], READ)) {
                continue;
            }
            $network = $networks->describe((string) $row['ip']);
            $rows[$network['class']][] = $network + $row + [
                'user'        => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : '',
                'source_name' => IpbxSource::name((string) $row['source']),
                'url'         => Phone::getFormURLWithID((int) $row['phones_id']),
            ];
        }

        return array_merge(...array_values($rows));
    }

    /**
     * Filtres demandés, ramenés à des valeurs sûres.
     *
     * @param array<string, mixed> $input
     * @return array{class: string, location: int, entity: int}
     */
    public static function filters(array $input): array
    {
        $class = is_scalar($input['class'] ?? null) ? (string) $input['class'] : '';

        return [
            'class'    => in_array($class, [self::ALL, ...self::CLASSES], true) ? $class : self::OUTSIDE,
            'location' => is_numeric($input['location'] ?? null) ? max(0, (int) $input['location']) : 0,
            // L'entité racine porte le numéro 0 : « toutes » vaut -1.
            'entity'   => is_numeric($input['entity'] ?? null) ? max(-1, (int) $input['entity']) : -1,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{class: string, location: int, entity: int} $filters
     * @return list<array<string, mixed>>
     */
    public static function apply(array $rows, array $filters): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool =>
            match ($filters['class']) {
                self::OUTSIDE => (bool) $row['outside'],
                self::ALL     => true,
                default       => $row['class'] === $filters['class'],
            }
            && ($filters['location'] === 0 || (int) $row['locations_id'] === $filters['location'])
            && ($filters['entity'] < 0 || (int) $row['entities_id'] === $filters['entity'])));
    }

    /**
     * Données de l'onglet.
     *
     * @param array<string, mixed> $query paramètres de l'adresse
     * @return array<string, mixed>
     */
    public static function data(array $query): array
    {
        $networks = KnownNetworks::forSession();
        $rows = self::rows($networks);
        $filters = self::filters($query);
        $shown = self::apply($rows, $filters);
        $options = ['location' => [], 'entity' => []];
        foreach ($rows as $row) {
            if ((int) $row['locations_id'] > 0) {
                $options['location'][(int) $row['locations_id']] = (string) $row['location'];
            }
            $options['entity'][(int) $row['entities_id']] = (string) $row['entity'];
        }
        natcasesort($options['location']);
        natcasesort($options['entity']);
        // Compteurs : selon les filtres lieu et entité, toutes classes confondues.
        $scope = self::apply($rows, ['class' => self::ALL] + $filters);
        $counts = array_replace(
            array_fill_keys(self::CLASSES, 0),
            array_count_values(array_column($scope, 'class'))
        );

        return [
            'filters'      => $filters,
            'options'      => $options,
            'counts'       => $counts,
            'classes'      => Labels::networkClasses(),
            'has_declared' => $networks->hasDeclared(),
            'rows'         => array_slice($shown, 0, self::DISPLAY_LIMIT),
            'total'        => count($shown),
            'any_phone'    => $rows !== [],
            'export_query' => http_build_query(array_filter(
                $filters,
                static fn (mixed $v, string $k): bool => $k === 'entity' ? $v >= 0 : !in_array($v, [0, ''], true),
                ARRAY_FILTER_USE_BOTH
            )),
        ];
    }

    /**
     * Lignes de l'export CSV (écrites et neutralisées par FirmwareExport::csv).
     *
     * @param list<array<string, mixed>> $rows lignes de rows()
     * @return list<list<mixed>>
     */
    public static function lines(array $rows): array
    {
        $fields = Labels::fields();
        $lines = [[
            $fields['name'], $fields['extension'], $fields['user'], $fields['location'], __('Entity'),
            $fields['ip'], __('Network', 'telephonyinventory'), __('Declared network', 'telephonyinventory'),
            $fields['last_registration'], __('Source', 'telephonyinventory'),
        ]];
        foreach ($rows as $row) {
            $lines[] = [
                $row['name'], $row['extension'], $row['user'], $row['location'], $row['entity'],
                $row['ip'], $row['label'], $row['network'], $row['last_registration'], $row['source_name'],
            ];
        }

        return $lines;
    }
}
