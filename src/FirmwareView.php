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
 * Vue « Firmware » (Parc > Inventaire téléphonie) : chaque poste connu du plugin, des entités de la
 * session et lisible par la personne (Phone::can), comparé à la référence de son modèle. Filtres
 * modèle, lieu, entité et état.
 */
final class FirmwareView
{
    public const UP_TO_DATE = 'up_to_date';
    public const LATE = 'late';
    public const UNKNOWN = 'unknown';

    /** Raisons d'un état inconnu. */
    public const NO_MODEL = 'no_model';
    public const NO_REFERENCE = 'no_reference';
    public const NO_FIRMWARE = 'no_firmware';
    public const NOT_COMPARABLE = 'not_comparable';

    /** Lignes affichées à l'écran ; l'export CSV les contient toutes. */
    public const DISPLAY_LIMIT = 500;

    /**
     * État d'un poste face à la référence de son modèle.
     *
     * @return array{status: string, reason: string}
     */
    public static function status(int $modelId, string $firmware, string $reference, string $manufacturer): array
    {
        $reason = match (true) {
            $modelId <= 0         => self::NO_MODEL,
            $reference === ''     => self::NO_REFERENCE,
            trim($firmware) === '' => self::NO_FIRMWARE,
            default               => '',
        };
        if ($reason !== '') {
            return ['status' => self::UNKNOWN, 'reason' => $reason];
        }
        $order = FirmwareVersion::compare($firmware, $reference, $manufacturer);
        if ($order === null) {
            return ['status' => self::UNKNOWN, 'reason' => self::NOT_COMPARABLE];
        }

        return ['status' => $order < 0 ? self::LATE : self::UP_TO_DATE, 'reason' => ''];
    }

    /**
     * Tous les postes visibles, en retard d'abord, puis inconnus, puis à jour.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(): array
    {
        global $DB;

        if (!Phone::canView()) {
            return [];
        }
        $references = FirmwareReference::all();
        $iterator = $DB->request([
            'SELECT'     => [
                'glpi_phones.id AS phones_id', 'glpi_phones.name', 'glpi_phones.entities_id',
                'glpi_phones.phonemodels_id', 'glpi_phones.locations_id', 'glpi_phonemodels.name AS model',
                'glpi_manufacturers.name AS manufacturer', 'glpi_locations.completename AS location',
                'glpi_entities.completename AS entity', Installer::PHONES . '.firmware',
                Installer::PHONES . '.extension', Installer::PHONES . '.mac',
            ],
            'FROM'       => Installer::PHONES,
            'INNER JOIN' => [
                'glpi_phones' => ['ON' => [Installer::PHONES => 'phones_id', 'glpi_phones' => 'id']],
            ],
            'LEFT JOIN'  => [
                'glpi_phonemodels'   => ['ON' => ['glpi_phones' => 'phonemodels_id', 'glpi_phonemodels' => 'id']],
                'glpi_manufacturers' => ['ON' => ['glpi_phones' => 'manufacturers_id', 'glpi_manufacturers' => 'id']],
                'glpi_locations'     => ['ON' => ['glpi_phones' => 'locations_id', 'glpi_locations' => 'id']],
                'glpi_entities'      => ['ON' => ['glpi_phones' => 'entities_id', 'glpi_entities' => 'id']],
            ],
            'WHERE'      => ['glpi_phones.is_deleted' => 0, 'glpi_phones.is_template' => 0]
                + getEntitiesRestrictCriteria('glpi_phones'),
            'ORDER'      => ['glpi_phones.name ASC', 'glpi_phones.id ASC'],
        ]);
        $phone = new Phone();
        $rows = [self::LATE => [], self::UNKNOWN => [], self::UP_TO_DATE => []];
        foreach ($iterator as $row) {
            if (!$phone->can((int) $row['phones_id'], READ)) {
                continue;
            }
            $reference = $references[(int) $row['phonemodels_id']] ?? null;
            $status = self::status(
                (int) $row['phonemodels_id'],
                (string) $row['firmware'],
                $reference['version'] ?? '',
                (string) $row['manufacturer']
            );
            $rows[$status['status']][] = $status + $row + [
                'reference'      => $reference['version'] ?? '',
                'reference_date' => $reference['release_date'] ?? '',
                'reference_url'  => $reference['url'] ?? '',
                'url'            => Phone::getFormURLWithID((int) $row['phones_id']),
            ];
        }

        return array_merge(...array_values($rows));
    }

    /**
     * Filtres demandés, ramenés à des valeurs sûres (0 ou vide : pas de filtre).
     *
     * @param array<string, mixed> $input
     * @return array{model: int, location: int, entity: int, status: string}
     */
    public static function filters(array $input): array
    {
        $number = static fn (mixed $v): int => is_numeric($v) ? max(0, (int) $v) : 0;
        $status = (string) (is_scalar($input['status'] ?? '') ? ($input['status'] ?? '') : '');

        return [
            'model'    => $number($input['model'] ?? 0),
            'location' => $number($input['location'] ?? 0),
            // L'entité racine porte le numéro 0 : « toutes » vaut -1.
            'entity'   => is_numeric($input['entity'] ?? null) ? max(-1, (int) $input['entity']) : -1,
            'status'   => in_array($status, [self::UP_TO_DATE, self::LATE, self::UNKNOWN], true) ? $status : '',
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{model: int, location: int, entity: int, status: string} $filters
     * @return list<array<string, mixed>>
     */
    public static function apply(array $rows, array $filters): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool =>
            ($filters['model'] === 0 || (int) $row['phonemodels_id'] === $filters['model'])
            && ($filters['location'] === 0 || (int) $row['locations_id'] === $filters['location'])
            && ($filters['entity'] < 0 || (int) $row['entities_id'] === $filters['entity'])
            && ($filters['status'] === '' || $row['status'] === $filters['status'])));
    }

    /**
     * Valeurs proposées par les filtres : seulement celles des postes visibles.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{model: array<int, string>, location: array<int, string>, entity: array<int, string>}
     */
    public static function options(array $rows): array
    {
        $options = ['model' => [], 'location' => [], 'entity' => []];
        foreach ($rows as $row) {
            if ((int) $row['phonemodels_id'] > 0) {
                $options['model'][(int) $row['phonemodels_id']] = (string) $row['model'];
            }
            if ((int) $row['locations_id'] > 0) {
                $options['location'][(int) $row['locations_id']] = (string) $row['location'];
            }
            $options['entity'][(int) $row['entities_id']] = (string) $row['entity'];
        }
        foreach ($options as &$values) {
            natcasesort($values);
        }

        return $options;
    }

    /**
     * Données de l'onglet « Firmware ».
     *
     * @param array<string, mixed> $query paramètres de l'adresse
     * @return array<string, mixed>
     */
    public static function data(array $query): array
    {
        $rows = self::rows();
        $filters = self::filters($query);
        // Compteurs : selon les filtres modèle, lieu et entité, tous états confondus.
        $scope = self::apply($rows, ['status' => ''] + $filters);
        $shown = self::apply($scope, $filters);
        $counts = array_replace(
            [self::LATE => 0, self::UP_TO_DATE => 0, self::UNKNOWN => 0],
            array_count_values(array_column($scope, 'status'))
        );

        return [
            'filters'    => $filters,
            'options'    => self::options($rows),
            'counts'     => $counts,
            'rows'       => array_slice($shown, 0, self::DISPLAY_LIMIT),
            'total'      => count($shown),
            'any_phone'  => $rows !== [],
            'statuses'   => Labels::firmwareStatuses(),
            'unknowns'   => Labels::firmwareUnknowns(),
            'proposals'  => FirmwareTicket::proposals($rows, $filters['model']),
            'export_query' => http_build_query(array_filter(
                $filters,
                static fn (mixed $v, string $k): bool => $k === 'entity' ? $v >= 0 : !in_array($v, [0, ''], true),
                ARRAY_FILTER_USE_BOTH
            )),
        ];
    }
}
