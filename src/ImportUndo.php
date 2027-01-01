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
use Item_Line;
use Line;
use NetworkPort;
use Phone;
use Session;

/**
 * Annule un import manuel de téléphones, à partir de sa trace (ImportTrace) :
 * - un téléphone créé par l'import est supprimé, sauf s'il a été modifié ou relié à autre chose depuis ;
 * - un téléphone modifié retrouve ses anciennes valeurs, sauf celles qui ont encore changé depuis ;
 * - les ports réseau, liens et lignes ajoutés par l'import sont retirés s'ils ne servent plus.
 * Fabricants, modèles et lieux créés avec l'import restent dans GLPI. Droits du cœur vérifiés pour chaque
 * téléphone. Un import planifié ne s'annule pas : son prochain passage relirait les mêmes téléphones.
 */
final class ImportUndo
{
    /** Durée pendant laquelle un import peut être annulé. */
    public const DAYS = 30;

    public const DELETE = 'delete';
    public const RESTORE = 'restore';
    public const KEEP_MODIFIED = 'modified';
    public const KEEP_DENIED = 'denied';
    public const GONE = 'gone';

    /**
     * Import que la personne peut annuler, null sinon : droit d'importer, entité, délai, pas déjà annulé.
     *
     * @return array<string, mixed>|null ligne du journal, avec « trace » décodée
     */
    public static function find(int $importId): ?array
    {
        global $DB;

        if (!Session::haveRight(Menu::RIGHTNAME, UPDATE)) {
            return null;
        }
        $rows = $DB->request([
            'FROM'  => Installer::IMPORTS,
            'WHERE' => [
                'id' => $importId, 'automatic' => 0, 'undo_date' => null,
                ['NOT' => ['undo_data' => null]],
                ['date_creation' => ['>=', self::limit()]],
            ] + getEntitiesRestrictCriteria(Installer::IMPORTS),
        ]);
        foreach ($rows as $row) {
            $trace = json_decode((string) $row['undo_data'], true);

            return is_array($trace) ? ['trace' => $trace] + $row : null;
        }

        return null;
    }

    /**
     * Imports du journal que la personne peut annuler.
     *
     * @param list<int> $importIds
     * @return list<int>
     */
    public static function available(array $importIds): array
    {
        global $DB;

        if ($importIds === [] || !Session::haveRight(Menu::RIGHTNAME, UPDATE)) {
            return [];
        }
        $rows = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => Installer::IMPORTS,
            'WHERE'  => [
                'id' => $importIds, 'automatic' => 0, 'undo_date' => null,
                ['NOT' => ['undo_data' => null]],
                ['date_creation' => ['>=', self::limit()]],
            ],
        ]);

        return array_map(static fn (array $row): int => (int) $row['id'], array_values(iterator_to_array($rows)));
    }

    /** Efface les traces trop anciennes. */
    public static function forgetOld(): void
    {
        global $DB;

        $DB->update(Installer::IMPORTS, ['undo_data' => null], [
            ['NOT' => ['undo_data' => null]],
            ['date_creation' => ['<', self::limit()]],
        ]);
    }

    private static function limit(): string
    {
        return date('Y-m-d H:i:s', (int) strtotime(Session::getCurrentTime() . ' -' . self::DAYS . ' days'));
    }

    /**
     * Ce que l'annulation ferait de chaque téléphone, sans rien écrire. Un téléphone que la personne ne peut
     * pas consulter n'est pas nommé.
     *
     * @param array<string, mixed> $import résultat de find()
     * @return list<array{phones_id: int, action: string, name: string, url: string}>
     */
    public static function plan(array $import): array
    {
        $trace = $import['trace'];
        $signatures = ImportTrace::signatures(Phone::class, array_keys($trace['created']));
        $plan = [];
        foreach ($trace['created'] as $id => $signature) {
            $plan[] = self::planOne((int) $id, PURGE, static fn (): string => ($signatures[$id] ?? '') === $signature
                ? self::DELETE
                : self::KEEP_MODIFIED);
        }
        foreach ($trace['updated'] as $id => $changes) {
            $plan[] = self::planOne((int) $id, UPDATE, static fn (): string => self::RESTORE);
        }

        return $plan;
    }

    /**
     * @param callable(): string $action
     * @return array{phones_id: int, action: string, name: string, url: string}
     */
    private static function planOne(int $phonesId, int $right, callable $action): array
    {
        $phone = new Phone();
        $found = $phone->getFromDB($phonesId);
        $visible = $found && $phone->can($phonesId, READ);

        return [
            'phones_id' => $phonesId,
            'action'    => match (true) {
                !$found                          => self::GONE,
                !$phone->can($phonesId, $right) => self::KEEP_DENIED,
                default                          => $action(),
            },
            'name'      => $visible ? (string) $phone->fields['name'] : '',
            'url'       => $visible ? Phone::getFormURLWithID($phonesId) : '',
        ];
    }

    /**
     * Annule l'import et le note dans le journal.
     *
     * @return array<string, int>|null nombre de téléphones par action, null si l'import ne s'annule pas (ou plus)
     * @throws ImportBusy un import écrit en ce moment
     */
    public static function undo(int $importId): ?array
    {
        global $DB;

        if (!$DB->getLock(PhoneImporter::LOCK)) {
            throw new ImportBusy();
        }
        try {
            // Relu sous le verrou : deux clics n'annulent pas deux fois.
            $import = self::find($importId);

            return $import === null
                ? null
                : PhoneImporter::inTransaction(static fn (): array => self::write($importId, $import));
        } finally {
            $DB->releaseLock(PhoneImporter::LOCK);
        }
    }

    /**
     * @param array<string, mixed> $import
     * @return array<string, int>
     */
    private static function write(int $importId, array $import): array
    {
        global $DB;

        $trace = $import['trace'];
        $counts = array_fill_keys(
            [self::DELETE, self::RESTORE, self::KEEP_MODIFIED, self::KEEP_DENIED, self::GONE],
            0
        );
        $undone = [];
        foreach (self::plan($import) as $step) {
            $id = $step['phones_id'];
            if ($step['action'] === self::DELETE && !(new Phone())->delete(['id' => $id], true)) {
                $step['action'] = self::KEEP_DENIED;
            }
            if ($step['action'] === self::RESTORE) {
                self::restore($id, $trace, $importId);
            }
            if (in_array($step['action'], [self::DELETE, self::RESTORE], true)) {
                $undone[$id] = true;
            }
            $counts[$step['action']]++;
        }
        self::removeLinks($trace, $undone);
        self::removeLines($trace['lines']);
        $DB->update(Installer::IMPORTS, [
            'undo_data'     => null,
            'undo_date'     => Session::getCurrentTime(),
            'undo_users_id' => (int) Session::getLoginUserID(),
        ], ['id' => $importId]);

        return $counts;
    }

    /**
     * Rend ses anciennes valeurs à un téléphone modifié ; une valeur qui a encore changé depuis est gardée.
     *
     * @param array<string, mixed> $trace
     */
    private static function restore(int $phonesId, array $trace, int $importId): void
    {
        global $DB;

        $phone = new Phone();
        $phone->getFromDB($phonesId);
        $input = self::unchanged($trace['updated'][$phonesId]['phone'], $phone->fields);
        if ($input !== []) {
            $phone->update(['id' => $phonesId] + $input);
        }
        // Ports ajoutés avec l'import, avant l'adresse IP de la fiche : la leur part avec eux.
        foreach ((new NetworkPort())->find(self::ofPhone($phonesId, $trace['ports'])) as $port) {
            (new NetworkPort())->delete(['id' => (int) $port['id']], true);
        }

        $row = PhoneInventory::forPhone($phonesId);
        $changes = $trace['updated'][$phonesId]['row'];
        if ($row === null) {
            return;
        }
        if ($changes === null) {
            // Téléphone inconnu du plugin avant cet import, et pas relu depuis.
            if ((int) $row['plugin_telephonyinventory_imports_id'] === $importId) {
                $DB->delete(Installer::PHONES, ['phones_id' => $phonesId]);
            }

            return;
        }
        $old = self::unchanged($changes, $row);
        if ($old === []) {
            return;
        }
        if (array_key_exists('last_registration', $old) && $old['last_registration'] === '') {
            $old['last_registration'] = null;
        }
        $DB->update(Installer::PHONES, $old, ['phones_id' => $phonesId]);
        self::restoreNativeDetails($phonesId, $old, (string) $row['ip']);
    }

    /**
     * Adresse IP et firmware de la fiche native, si le plugin les tient à jour (#92) : il y remet les
     * anciennes valeurs selon ses règles habituelles, donc sans toucher à une valeur saisie à la main.
     *
     * @param array<string, string|null> $old
     */
    private static function restoreNativeDetails(int $phonesId, array $old, string $currentIp): void
    {
        $ip = (string) ($old['ip'] ?? '');
        $firmware = (string) ($old['firmware'] ?? '');
        if (($ip === '' && $firmware === '') || !NativeDetails::isOn()) {
            return;
        }
        (new NativeDetails())->sync(
            $phonesId,
            new PhoneRecord(0, null, '', '', '', '', $firmware, $ip !== '' ? $ip : null, '', '', '', null),
            $currentIp
        );
    }

    /**
     * Anciennes valeurs à rendre : celles dont la valeur actuelle est encore celle de l'import.
     *
     * @param array<string, array{0: string, 1: string}> $changes
     * @param array<string, mixed> $current
     * @return array<string, string|null>
     */
    private static function unchanged(array $changes, array $current): array
    {
        $old = [];
        foreach ($changes as $field => [$before, $after]) {
            if ((string) ($current[$field] ?? '') === $after) {
                $old[$field] = $before;
            }
        }

        return $old;
    }

    /**
     * Liens entre téléphone et ligne ajoutés par l'import, pour les seuls téléphones annulés.
     *
     * @param array<string, mixed> $trace
     * @param array<int, true> $undone
     */
    private static function removeLinks(array $trace, array $undone): void
    {
        foreach (array_keys($undone) as $phonesId) {
            foreach ((new Item_Line())->find(self::ofPhone($phonesId, $trace['links'])) as $link) {
                (new Item_Line())->delete(['id' => (int) $link['id']], true);
            }
        }
    }

    /**
     * Lignes créées par l'import, inchangées et qui ne servent plus à rien.
     *
     * @param array<int, string> $lines
     */
    private static function removeLines(array $lines): void
    {
        $current = ImportTrace::signatures(Line::class, array_map('intval', array_keys($lines)));
        foreach ($lines as $id => $signature) {
            $line = new Line();
            if (
                ($current[$id] ?? '') === $signature
                && countElementsInTable(Item_Line::getTable(), ['lines_id' => $id]) === 0
                && countElementsInTable(Installer::LINES, ['lines_id' => $id]) === 0
                && $line->can($id, PURGE)
            ) {
                $line->delete(['id' => $id], true);
            }
        }
    }

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private static function ofPhone(int $phonesId, array $ids): array
    {
        return ['itemtype' => Phone::class, 'items_id' => $phonesId, 'id' => $ids === [] ? [0] : $ids];
    }
}
