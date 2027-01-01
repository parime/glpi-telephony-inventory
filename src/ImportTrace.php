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
use NetworkPort;
use Phone;

/**
 * Ce qu'un import manuel écrit dans GLPI, noté au fur et à mesure par PhoneImporter et gardé avec le journal
 * pour pouvoir l'annuler (ImportUndo) : téléphones créés, anciennes valeurs des téléphones modifiés, ports
 * réseau, lignes et liens ajoutés. Effacé après ImportUndo::DAYS jours.
 */
final class ImportTrace
{
    /** Champs d'un téléphone existant qu'un import peut modifier. */
    private const PHONE_FIELDS = ['serial', 'users_id', 'manufacturers_id', 'phonemodels_id', 'locations_id'];

    /** Colonnes de la table du plugin qu'un import peut modifier. */
    public const ROW_FIELDS = [
        'source', 'source_key', 'mac', 'firmware', 'user_agent', 'ip', 'extension', 'last_registration',
        'plugin_telephonyinventory_imports_id',
    ];

    /** Dates tenues par GLPI : elles ne disent pas qu'une personne a modifié l'objet. */
    private const IGNORED_FIELDS = ['date_mod', 'last_inventory_update'];

    /**
     * Ce qui se rattache à un téléphone : un lien ajouté depuis l'import empêche de le supprimer.
     * Table => [colonne du type, colonne de l'identifiant].
     */
    private const LINKS = [
        'glpi_networkports'                    => ['itemtype', 'items_id'],
        'glpi_items_lines'                     => ['itemtype', 'items_id'],
        'glpi_items_tickets'                   => ['itemtype', 'items_id'],
        'glpi_items_problems'                  => ['itemtype', 'items_id'],
        'glpi_changes_items'                   => ['itemtype', 'items_id'],
        'glpi_items_projects'                  => ['itemtype', 'items_id'],
        'glpi_contracts_items'                 => ['itemtype', 'items_id'],
        'glpi_documents_items'                 => ['itemtype', 'items_id'],
        'glpi_certificates_items'              => ['itemtype', 'items_id'],
        'glpi_appliances_items'                => ['itemtype', 'items_id'],
        'glpi_infocoms'                        => ['itemtype', 'items_id'],
        'glpi_reservationitems'                => ['itemtype', 'items_id'],
        'glpi_notepads'                        => ['itemtype', 'items_id'],
        'glpi_assets_assets_peripheralassets'  => ['itemtype_peripheral', 'items_id_peripheral'],
    ];

    /** @var array<int, true> téléphones créés */
    private array $created = [];

    /** @var array<int, array<string, int|string>> valeurs d'avant l'import, par téléphone modifié */
    private array $before = [];

    /** @var array<int, array<string, mixed>|null> ligne du plugin d'avant l'import, null s'il n'y en avait pas */
    private array $rows = [];

    /** @var array<int, true> */
    private array $ports = [];

    /** @var array<int, true> */
    private array $links = [];

    /** @var array<int, true> */
    private array $lines = [];

    public function created(int $phonesId): void
    {
        $this->created[$phonesId] = true;
    }

    /** À appeler avant la modification d'un téléphone. */
    public function updating(int $phonesId): void
    {
        $phone = new Phone();
        if (isset($this->created[$phonesId]) || isset($this->before[$phonesId]) || !$phone->getFromDB($phonesId)) {
            return;
        }
        $this->before[$phonesId] = self::only($phone->fields, self::PHONE_FIELDS);
    }

    /**
     * À appeler avant PhoneInventory::save().
     *
     * @param array<string, mixed>|null $row
     */
    public function savingRow(int $phonesId, ?array $row): void
    {
        if (!isset($this->created[$phonesId]) && !array_key_exists($phonesId, $this->rows)) {
            $this->rows[$phonesId] = $row;
        }
    }

    public function port(int $id): void
    {
        $this->ports[$id] = true;
    }

    public function link(int $id): void
    {
        $this->links[$id] = true;
    }

    public function line(int $id): void
    {
        $this->lines[$id] = true;
    }

    /** Garde la trace avec le journal, à la fin de l'import. */
    public function save(int $importId): void
    {
        global $DB;

        $updated = [];
        foreach (array_keys($this->before + $this->rows) as $phonesId) {
            $phone = new Phone();
            $before = $this->before[$phonesId] ?? [];
            $after = $phone->getFromDB($phonesId) ? $phone->fields : [];
            $row = $this->rows[$phonesId] ?? null;
            $updated[$phonesId] = [
                'phone' => self::changes($before, $after),
                'row'   => $row === null ? null : self::changes(
                    self::only($row, self::ROW_FIELDS),
                    PhoneInventory::forPhone($phonesId) ?? []
                ),
            ];
        }
        $trace = [
            'created' => self::signatures(Phone::class, array_keys($this->created)),
            'updated' => $updated,
            'ports'   => array_keys($this->ports),
            'links'   => array_keys($this->links),
            'lines'   => self::signatures(Line::class, array_keys($this->lines)),
        ];
        if ($trace['created'] === [] && $updated === []) {
            return;
        }
        $DB->update(
            Installer::IMPORTS,
            ['undo_data' => json_encode($trace, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)],
            ['id' => $importId]
        );
    }

    /**
     * Empreinte de chaque objet encore présent : ses champs, et le nombre d'éléments qui s'y rattachent.
     * Elle change dès qu'une personne le modifie ou le relie à autre chose.
     *
     * @param class-string<Phone|Line> $itemtype
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function signatures(string $itemtype, array $ids): array
    {
        global $DB;

        $signatures = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $counts = $itemtype === Phone::class ? self::linkCounts($chunk) : [];
            foreach ($DB->request(['FROM' => $itemtype::getTable(), 'WHERE' => ['id' => $chunk]]) as $row) {
                $id = (int) $row['id'];
                $values = array_map('strval', array_diff_key($row, array_flip(self::IGNORED_FIELDS)));
                $signatures[$id] = hash('sha256', (string) json_encode([$values, $counts[$id] ?? []]));
            }
        }

        return $signatures;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, int>> identifiant => table => nombre
     */
    private static function linkCounts(array $ids): array
    {
        global $DB;

        $counts = [];
        foreach (self::LINKS as $table => [$type, $key]) {
            if (!$DB->tableExists($table)) {
                continue;
            }
            $iterator = $DB->request([
                'SELECT'  => [$key],
                'COUNT'   => 'total',
                'FROM'    => $table,
                'WHERE'   => [$type => Phone::class, $key => $ids],
                'GROUPBY' => [$key],
            ]);
            foreach ($iterator as $row) {
                $counts[(int) $row[$key]][$table] = (int) $row['total'];
            }
        }

        return $counts;
    }

    /**
     * Valeurs changées : champ => [avant, après].
     *
     * @param array<string, int|string> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: string, 1: string}>
     */
    private static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($before as $field => $value) {
            $new = (string) ($after[$field] ?? '');
            if ($new !== (string) $value) {
                $changes[$field] = [(string) $value, $new];
            }
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function only(array $fields, array $names): array
    {
        return array_map(
            static fn (mixed $value): string => (string) $value,
            array_intersect_key($fields, array_flip($names))
        );
    }
}
