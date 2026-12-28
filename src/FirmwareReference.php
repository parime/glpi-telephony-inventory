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
 * Firmware de référence par modèle de téléphone de GLPI (PhoneModel, commun à toutes les entités) :
 * version, date, lien https vers la note de version. Saisi uniquement dans la page de
 * configuration du plugin. La ligne porte aussi le dernier ticket de mise à jour du modèle.
 */
final class FirmwareReference
{
    /** @return array<int, array{version: string, release_date: string, url: string, tickets_id: int}> par modèle */
    public static function all(): array
    {
        global $DB;

        $references = [];
        foreach ($DB->request(['FROM' => Installer::FIRMWARES]) as $row) {
            $references[(int) $row['phonemodels_id']] = [
                'version'      => (string) $row['version'],
                'release_date' => (string) $row['release_date'],
                'url'          => (string) $row['url'],
                'tickets_id'   => (int) $row['tickets_id'],
            ];
        }

        return $references;
    }

    /**
     * Lignes du tableau de la page de configuration : les modèles portés par au moins un téléphone,
     * et ceux qui ont déjà une référence.
     *
     * @return list<array{id: int, name: string, version: string, release_date: string, url: string, known_format: bool}>
     */
    public static function forSettings(): array
    {
        global $DB;

        $references = self::all();
        $ids = array_keys(array_filter($references, static fn (array $r): bool => $r['version'] !== ''));
        $used = $DB->request([
            'SELECT'   => ['phonemodels_id'],
            'DISTINCT' => true,
            'FROM'     => 'glpi_phones',
            'WHERE'    => ['is_deleted' => 0, 'is_template' => 0, 'phonemodels_id' => ['>', 0]],
        ]);
        foreach ($used as $row) {
            $ids[] = (int) $row['phonemodels_id'];
        }
        if ($ids === []) {
            return [];
        }
        $rows = [];
        $models = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => 'glpi_phonemodels',
            'WHERE'  => ['id' => array_values(array_unique($ids))],
            'ORDER'  => ['name ASC'],
        ]);
        foreach ($models as $model) {
            $reference = $references[(int) $model['id']] ?? null;
            $version = $reference['version'] ?? '';
            $rows[] = [
                'id'           => (int) $model['id'],
                'name'         => (string) $model['name'],
                'version'      => $version,
                'release_date' => $reference['release_date'] ?? '',
                'url'          => $reference['url'] ?? '',
                'known_format' => $version === '' || FirmwareVersion::isKnownFormat($version),
            ];
        }

        return $rows;
    }

    /**
     * Enregistre les références saisies. Version vide : la référence du modèle est retirée. Une date
     * ou un lien invalide n'est pas enregistré (la valeur précédente est gardée).
     *
     * @param array<int|string, mixed> $input modèle => [version, release_date, url]
     * @return array{invalid_date: int, invalid_url: int, missing_version: int} saisies refusées
     */
    public static function save(array $input): array
    {
        global $DB;

        $refused = ['invalid_date' => 0, 'invalid_url' => 0, 'missing_version' => 0];
        $known = self::all();
        foreach ($input as $modelId => $values) {
            $modelId = (int) $modelId;
            if ($modelId <= 0 || !is_array($values) || !(new \PhoneModel())->getFromDB($modelId)) {
                continue;
            }
            $version = self::version($values['version'] ?? '');
            $date = trim((string) ($values['release_date'] ?? ''));
            $url = trim((string) ($values['url'] ?? ''));
            $old = $known[$modelId] ?? null;
            if ($version === '') {
                if ($date !== '' || $url !== '') {
                    // Sur une ligne sans version, une date ou un lien seul ne sert à rien.
                    $refused['missing_version'] += $old === null || $old['version'] === '' ? 1 : 0;
                }
                if ($old !== null) {
                    $DB->update(
                        Installer::FIRMWARES,
                        ['version' => '', 'release_date' => null, 'url' => '', 'date_mod' => Session::getCurrentTime()],
                        ['phonemodels_id' => $modelId]
                    );
                }
                continue;
            }
            if ($date !== '' && self::date($date) === '') {
                $refused['invalid_date']++;
                $date = $old['release_date'] ?? '';
            }
            if ($url !== '' && self::url($url) === '') {
                $refused['invalid_url']++;
                $url = $old['url'] ?? '';
            }
            $row = [
                'version'      => $version,
                'release_date' => $date === '' ? null : $date,
                'url'          => $url,
                'date_mod'     => Session::getCurrentTime(),
            ];
            if ($old === null) {
                $DB->insert(Installer::FIRMWARES, ['phonemodels_id' => $modelId] + $row);
            } else {
                $DB->update(Installer::FIRMWARES, $row, ['phonemodels_id' => $modelId]);
            }
        }

        return $refused;
    }

    public static function setTicket(int $modelId, int $ticketId): void
    {
        global $DB;

        $DB->update(Installer::FIRMWARES, ['tickets_id' => $ticketId], ['phonemodels_id' => $modelId]);
    }

    /** Version sur une ligne, 64 caractères au plus. */
    public static function version(mixed $value): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $value)), 0, 64);
    }

    /** Date « AAAA-MM-JJ » existante, vide sinon. */
    public static function date(mixed $value): string
    {
        $value = trim((string) $value);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : '';
    }

    /** Lien https avec un nom d'hôte, sans identifiants ni espaces, 255 caractères au plus ; vide sinon. */
    public static function url(mixed $value): string
    {
        $url = trim((string) $value);
        $parts = parse_url($url);
        if (
            mb_strlen($url) > 255 || preg_match('/[\s\x00-\x1F\x7F<>"\']/', $url) === 1 || !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
        ) {
            return '';
        }

        return $url;
    }

    /** Hooks::ITEM_PURGE : un modèle supprimé emporte sa référence. */
    public static function onModelPurge(\CommonDBTM $item): void
    {
        global $DB;

        if ($item instanceof \PhoneModel) {
            $DB->delete(Installer::FIRMWARES, ['phonemodels_id' => (int) $item->getID()]);
        }
    }
}
