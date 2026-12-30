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

use Contract;
use Contract_Item;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use Line;
use Phone;

/**
 * Vue « Numéros » (Parc > Inventaire téléphonie, #55) : trunks et numéros publics connus du plugin, des
 * entités de la session et lisibles par la personne (Line::can), avec leur opérateur, leur destination et
 * leurs contrats.
 */
final class LineView
{
    public const GONE = 'gone';
    public const UNROUTED = 'unrouted';
    public const UNKNOWN_EXTENSION = 'unknown_extension';
    public const ROUTED = 'routed';
    /** Trunk dont la source ne donne pas l'état. */
    public const NO_STATE = 'no_state';

    /** États, à vérifier d'abord. */
    public const STATUSES = [
        self::UNKNOWN_EXTENSION, self::UNROUTED, LineRecord::OFFLINE, self::GONE, self::NO_STATE,
        LineRecord::ONLINE, self::ROUTED,
    ];

    /** Filtre « à vérifier ». */
    public const TO_CHECK = 'check';
    private const CHECKED = [self::UNKNOWN_EXTENSION, self::UNROUTED, LineRecord::OFFLINE, self::GONE];

    /** Lignes affichées à l'écran ; l'export CSV les contient toutes. */
    public const DISPLAY_LIMIT = 500;

    /** @param array<string, mixed> $row ligne de la table du plugin */
    public static function status(array $row): string
    {
        if ((int) $row['is_gone'] === 1) {
            return self::GONE;
        }
        if ($row['kind'] === LineRecord::TRUNK) {
            return $row['registration'] !== '' ? (string) $row['registration'] : self::NO_STATE;
        }
        if ($row['dest_type'] === LineRecord::TO_NOTHING || $row['dest_type'] === '') {
            return self::UNROUTED;
        }

        return (int) $row['dest_unknown'] === 1 ? self::UNKNOWN_EXTENSION : self::ROUTED;
    }

    /** L'onglet n'apparaît que si une source lit ses numéros, ou si des numéros ont déjà été importés. */
    public static function isVisible(): bool
    {
        return (bool) Line::canView() && (LineSource::anyEnabled() || !LineInventory::isEmpty());
    }

    /**
     * Tous les trunks et numéros visibles, ceux à vérifier d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(): array
    {
        global $DB;

        if (!Line::canView()) {
            return [];
        }
        $iterator = $DB->request([
            'SELECT'     => [
                Installer::LINES . '.*', 'glpi_lines.name', 'glpi_lines.entities_id', 'glpi_lines.users_id',
                'glpi_lines.lineoperators_id', 'glpi_lineoperators.name AS operator',
                'glpi_entities.completename AS entity',
            ],
            'FROM'       => Installer::LINES,
            'INNER JOIN' => ['glpi_lines' => ['ON' => [Installer::LINES => 'lines_id', 'glpi_lines' => 'id']]],
            'LEFT JOIN'  => [
                'glpi_lineoperators' => ['ON' => ['glpi_lines' => 'lineoperators_id', 'glpi_lineoperators' => 'id']],
                'glpi_entities'      => ['ON' => ['glpi_lines' => 'entities_id', 'glpi_entities' => 'id']],
            ],
            'WHERE'      => ['glpi_lines.is_deleted' => 0] + getEntitiesRestrictCriteria('glpi_lines', '', '', true),
            'ORDER'      => ['glpi_lines.name ASC', 'glpi_lines.id ASC'],
        ]);
        $line = new Line();
        $rows = [];
        foreach ($iterator as $row) {
            if ((int) $row['lines_id'] > 0 && $line->can((int) $row['lines_id'], READ)) {
                $rows[] = $row;
            }
        }
        $trunks = array_column($rows, null, 'source_key');
        $phones = self::phones($rows);
        $contracts = self::contracts(array_map(static fn (array $row): int => (int) $row['lines_id'], $rows));
        $byStatus = array_fill_keys(self::STATUSES, []);
        foreach ($rows as $row) {
            $status = self::status($row);
            $trunk = $row['trunk_key'] !== '' ? ($trunks[$row['trunk_key']] ?? null) : null;
            $extension = $row['dest_type'] === LineRecord::TO_EXTENSION ? (string) $row['dest_number'] : '';
            $byStatus[$status][] = $row + [
                'status'      => $status,
                'badge'       => self::badge($status),
                'url'         => Line::getFormURLWithID((int) $row['lines_id']),
                'user'        => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : '',
                'trunk'       => (string) ($trunk['name'] ?? ''),
                'trunk_url'   => $trunk !== null ? Line::getFormURLWithID((int) $trunk['lines_id']) : '',
                'destination' => $row['kind'] === LineRecord::DID ? Labels::destination($row) : '',
                'phone_url'   => isset($phones[$extension]) ? Phone::getFormURLWithID($phones[$extension]) : '',
                'contracts'   => $contracts[(int) $row['lines_id']] ?? [],
                'source_name' => IpbxSource::name((string) $row['source']),
            ];
        }

        return array_merge(...array_values($byStatus));
    }

    public static function badge(string $status): string
    {
        return match ($status) {
            self::ROUTED, LineRecord::ONLINE => 'ok',
            self::NO_STATE                   => 'neutral',
            self::UNKNOWN_EXTENSION, LineRecord::OFFLINE => 'danger',
            default                          => 'warning',
        };
    }

    /**
     * Téléphone lisible de chaque extension de destination, s'il n'y en a qu'un.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int|string, int>
     */
    private static function phones(array $rows): array
    {
        global $DB;

        $extensions = array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => $row['dest_type'] === LineRecord::TO_EXTENSION ? (string) $row['dest_number'] : '',
            $rows
        ), static fn (string $number): bool => $number !== '')));
        if ($extensions === []) {
            return [];
        }
        $found = [];
        $phone = new Phone();
        $iterator = $DB->request([
            'SELECT' => ['phones_id', 'extension'], 'FROM' => Installer::PHONES, 'WHERE' => ['extension' => $extensions],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['phones_id'];
            if ($id > 0 && $phone->can($id, READ)) {
                $found[(string) $row['extension']][] = $id;
            }
        }

        return array_map(
            static fn (array $ids): int => $ids[0],
            array_filter($found, static fn (array $ids): bool => count($ids) === 1)
        );
    }

    /**
     * Contrats de GLPI liés aux lignes et lisibles par la personne (coût de l'opérateur).
     *
     * @param list<int> $linesIds
     * @return array<int, list<array{name: string, url: string}>>
     */
    private static function contracts(array $linesIds): array
    {
        global $DB;

        if ($linesIds === [] || !Contract::canView()) {
            return [];
        }
        $contracts = [];
        $contract = new Contract();
        $iterator = $DB->request([
            'SELECT' => ['contracts_id', 'items_id'],
            'FROM'   => Contract_Item::getTable(),
            'WHERE'  => ['itemtype' => Line::class, 'items_id' => $linesIds],
        ]);
        foreach ($iterator as $row) {
            $id = (int) $row['contracts_id'];
            if ($id > 0 && $contract->can($id, READ) && !$contract->fields['is_deleted']) {
                $contracts[(int) $row['items_id']][] = [
                    'name' => (string) $contract->fields['name'], 'url' => Contract::getFormURLWithID($id),
                ];
            }
        }

        return $contracts;
    }

    /**
     * Filtres demandés, ramenés à des valeurs sûres.
     *
     * @param array<string, mixed> $input
     * @return array{status: string, operator: int, entity: int}
     */
    public static function filters(array $input): array
    {
        $status = is_scalar($input['status'] ?? null) ? (string) $input['status'] : '';

        return [
            'status'   => in_array($status, [self::TO_CHECK, ...self::STATUSES], true) ? $status : '',
            // -1 : tous ; 0 : lignes sans opérateur (ou entité racine).
            'operator' => is_numeric($input['operator'] ?? null) ? max(-1, (int) $input['operator']) : -1,
            'entity'   => is_numeric($input['entity'] ?? null) ? max(-1, (int) $input['entity']) : -1,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{status: string, operator: int, entity: int} $filters
     * @return list<array<string, mixed>>
     */
    public static function apply(array $rows, array $filters): array
    {
        return array_values(array_filter($rows, static fn (array $row): bool =>
            match ($filters['status']) {
                ''             => true,
                self::TO_CHECK => in_array($row['status'], self::CHECKED, true),
                default        => $row['status'] === $filters['status'],
            }
            && ($filters['operator'] < 0 || (int) $row['lineoperators_id'] === $filters['operator'])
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
        $rows = self::rows();
        $filters = self::filters($query);
        $shown = self::apply($rows, $filters);
        $options = ['operator' => [], 'entity' => []];
        foreach ($rows as $row) {
            if ((int) $row['lineoperators_id'] > 0) {
                $options['operator'][(int) $row['lineoperators_id']] = (string) $row['operator'];
            }
            $options['entity'][(int) $row['entities_id']] = (string) $row['entity'];
        }
        natcasesort($options['operator']);
        natcasesort($options['entity']);
        // Compteurs : selon les filtres opérateur et entité, tous états confondus.
        $scope = self::apply($rows, ['status' => ''] + $filters);

        return [
            'filters'      => $filters,
            'options'      => $options,
            'statuses'     => Labels::lineStatuses(),
            'badges'       => array_combine(self::STATUSES, array_map(self::badge(...), self::STATUSES)),
            'counts'       => array_count_values(array_column($scope, 'status')),
            'kinds'        => Labels::lineKinds(),
            'rows'         => array_slice($shown, 0, self::DISPLAY_LIMIT),
            'total'        => count($shown),
            'any_line'     => $rows !== [],
            // Ce que les sources des lignes affichées ne donnent pas.
            'limits'       => array_values(array_filter(array_map(
                Labels::lineLimit(...),
                array_unique(array_column($shown, 'source'))
            ), static fn (string $limit): bool => $limit !== '')),
            'export_query' => http_build_query(array_filter(
                $filters,
                static fn (mixed $value): bool => $value !== '' && $value !== -1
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
        $fields = Labels::lineFields();
        $kinds = Labels::lineKinds();
        $statuses = Labels::lineStatuses();
        $lines = [[
            $fields['name'], __('Type'), __('Status'), $fields['operator'], $fields['trunk'], $fields['destination'],
            $fields['user'], $fields['host'], $fields['channels'], \Contract::getTypeName(2), __('Entity'),
            __('Source', 'telephonyinventory'), $fields['last_seen'],
        ]];
        foreach ($rows as $row) {
            $lines[] = [
                $row['name'], $kinds[$row['kind']] ?? '', $statuses[$row['status']], $row['operator'], $row['trunk'],
                $row['destination'], $row['user'], $row['host'], (int) $row['channels'] ?: '',
                implode(', ', array_column($row['contracts'], 'name')), $row['entity'], $row['source_name'], $row['last_seen'],
            ];
        }

        return $lines;
    }
}
