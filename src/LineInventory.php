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
use Line;
use Session;

/**
 * Ce que les sources disent de chaque trunk et de chaque numéro public (#55) : table du plugin, une
 * ligne par objet Ligne de GLPI. La fiche de la ligne (opérateur, utilisateur, contrat) reste celle de GLPI.
 */
final class LineInventory
{
    /** @return array<string, mixed>|null */
    public static function forKey(string $key): ?array
    {
        return self::one(['source_key' => $key]);
    }

    /** @return array<string, mixed>|null */
    public static function forLine(int $linesId): ?array
    {
        return self::one(['lines_id' => $linesId]);
    }

    /**
     * Lignes d'une source déjà connues du plugin.
     *
     * @return list<array<string, mixed>>
     */
    public static function forSource(string $source): array
    {
        global $DB;

        return array_values(iterator_to_array($DB->request([
            'FROM' => Installer::LINES, 'WHERE' => ['source' => $source], 'ORDER' => 'id',
        ]), false));
    }

    public static function isEmpty(): bool
    {
        return countElementsInTable(Installer::LINES) === 0;
    }

    /** @return array<string, string|int> valeurs de la table pour ce qui a été lu */
    public static function values(LineRecord $record): array
    {
        return [
            'kind'         => $record->kind,
            'trunk_key'    => $record->trunkKey,
            'host'         => $record->host,
            'channels'     => $record->channels,
            'registration' => $record->registration,
            'dest_type'    => $record->destType,
            'dest_number'  => $record->destNumber,
            'dest_name'    => $record->destName,
            'dest_unknown' => $record->destUnknown ? 1 : 0,
        ];
    }

    /**
     * @param array<string, int> $written opérateur et utilisateur écrits dans la fiche par l'import
     */
    public static function save(int $linesId, LineRecord $record, string $source, int $importId, array $written): void
    {
        global $DB;

        $values = self::values($record) + $written + [
            'source'     => $source,
            'source_key' => $record->key,
            'is_gone'    => 0,
            'last_seen'  => Session::getCurrentTime(),
            'plugin_telephonyinventory_imports_id' => $importId,
        ];
        if (self::forLine($linesId) === null) {
            $DB->insert(Installer::LINES, ['lines_id' => $linesId] + $values);

            return;
        }
        $DB->update(Installer::LINES, $values, ['lines_id' => $linesId]);
    }

    /** La source ne donne plus cette ligne : signalée, jamais supprimée. */
    public static function markGone(int $linesId, int $importId): void
    {
        global $DB;

        $DB->update(
            Installer::LINES,
            ['is_gone' => 1, 'plugin_telephonyinventory_imports_id' => $importId],
            ['lines_id' => $linesId]
        );
    }

    /** Hooks::ITEM_PURGE : une ligne supprimée définitivement emporte la sienne. */
    public static function onLinePurge(\CommonDBTM $item): void
    {
        global $DB;

        if ($item instanceof Line) {
            $DB->delete(Installer::LINES, ['lines_id' => (int) $item->getID()]);
        }
    }

    /**
     * @param array<string, int|string> $where
     * @return array<string, mixed>|null
     */
    private static function one(array $where): ?array
    {
        global $DB;

        foreach ($DB->request(['FROM' => Installer::LINES, 'WHERE' => $where, 'LIMIT' => 1]) as $row) {
            return $row;
        }

        return null;
    }
}
