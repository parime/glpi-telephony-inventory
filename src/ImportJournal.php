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
use Session;

/**
 * Journal des imports (charte, section 5) : qui a importé quoi, quand, dans quelle entité, avec le
 * nombre de postes créés, modifiés, inchangés et refusés, et le détail des refus.
 */
final class ImportJournal
{
    /** Nombre maximal de lignes de détail gardées par import. */
    public const MAX_DETAILS = 200;

    /**
     * @param array{created: int, updated: int, unchanged: int, rejected: int} $counts
     * @param list<array{line: int, reason: string, value: string}> $details
     */
    public static function record(
        int $entityId,
        string $source,
        string $filename,
        array $counts,
        array $details,
        bool $automatic = false,
        int $pending = 0,
        string $error = ''
    ): int {
        global $DB;

        $DB->insert(Installer::IMPORTS, [
            'entities_id'   => $entityId,
            // Un import planifié n'a pas d'auteur, même lancé par le bouton « Exécuter » de GLPI.
            'users_id'      => $automatic ? 0 : (int) Session::getLoginUserID(),
            'automatic'     => $automatic ? 1 : 0,
            'pending'       => $pending,
            'error'         => $error,
            'source'        => $source,
            'filename'      => mb_substr($filename, 0, 255),
            'created'       => $counts['created'],
            'updated'       => $counts['updated'],
            'unchanged'     => $counts['unchanged'],
            'rejected'      => $counts['rejected'],
            'details'       => json_encode(array_slice($details, 0, self::MAX_DETAILS), JSON_THROW_ON_ERROR),
            'date_creation' => Session::getCurrentTime(),
        ]);

        return (int) $DB->insertId();
    }

    /** Colonnes lues par le journal : sans la trace d'annulation, qui peut être longue. */
    private const COLUMNS = [
        'id', 'entities_id', 'users_id', 'source', 'automatic', 'filename', 'created', 'updated', 'unchanged',
        'rejected', 'pending', 'error', 'details', 'date_creation', 'undo_date', 'undo_users_id',
    ];

    /**
     * Derniers imports des entités de la session, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public static function latest(int $limit = 50): array
    {
        global $DB;

        $rows = [];
        $iterator = $DB->request([
            'SELECT' => self::COLUMNS,
            'FROM'  => Installer::IMPORTS,
            'WHERE' => getEntitiesRestrictCriteria(Installer::IMPORTS),
            'ORDER' => ['date_creation DESC', 'id DESC'],
            'LIMIT' => $limit,
        ]);
        foreach ($iterator as $row) {
            $details = json_decode((string) $row['details'], true);
            $rows[] = $row + [
                'user'         => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : '',
                'entity'       => \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                'detail_lines' => is_array($details) ? $details : [],
                'undo_user'    => (int) $row['undo_users_id'] > 0 ? getUserName((int) $row['undo_users_id']) : '',
            ];
        }
        $available = ImportUndo::available(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        return array_map(
            static fn (array $row): array => $row + ['can_undo' => in_array((int) $row['id'], $available, true)],
            $rows
        );
    }
}
