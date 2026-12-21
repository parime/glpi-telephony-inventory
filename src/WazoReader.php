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

/**
 * Convertit les appareils de Wazo (wazo-confd) en postes à importer. Un appareil = un téléphone :
 * adresse MAC, adresse IP, numéro de série, fabricant, modèle et firmware viennent de /devices ;
 * l'extension, le nom et l'utilisateur viennent de la première ligne de l'appareil (position la
 * plus basse), de son utilisateur et de l'e-mail de celui-ci (/users, vue directory). Une ligne sans
 * appareil (WebRTC, softphone) n'est pas un téléphone : elle est ignorée.
 *
 * Clé de rapprochement « wazo:<id de l'appareil> » ; un téléphone déjà connu par son adresse MAC
 * (fichier CSV, inventaire) est complété, pas dupliqué.
 */
final class WazoReader
{
    public const KEY_PREFIX = 'wazo:';

    /** Appareil sans identifiant valide. */
    public const REJECT_DEVICE = 'wazo_device';

    /**
     * @param array<string, mixed> $inventory {devices, lines, users} lus par WazoClient::inventory()
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function read(array $inventory): array
    {
        $result = ['records' => [], 'rejected' => [], 'error' => null];
        $devices = self::list($inventory['devices'] ?? null);
        if (count($devices) > CsvReader::MAX_ROWS) {
            return ['error' => CsvReader::ERROR_TOO_MANY_ROWS] + $result;
        }
        $lines = self::linesByDevice(self::list($inventory['lines'] ?? null));
        $emails = self::emails(self::list($inventory['users'] ?? null));
        $seen = [];
        $position = 0;
        foreach ($devices as $device) {
            $position++;
            $id = trim(self::text($device['id'] ?? ''));
            if (preg_match('/^[0-9A-Za-z_-]{1,64}$/', $id) !== 1) {
                $result['rejected'][] = [
                    'line' => $position, 'reason' => self::REJECT_DEVICE, 'value' => mb_substr($id, 0, 64),
                ];
                continue;
            }
            $key = self::KEY_PREFIX . strtolower($id);
            if (isset($seen[$key])) {
                $result['rejected'][] = ['line' => $position, 'reason' => CsvReader::REJECT_DUPLICATE, 'value' => $id];
                continue;
            }
            $seen[$key] = true;
            $line = $lines[$id] ?? [];
            $user = is_array($line['users'][0] ?? null) ? $line['users'][0] : [];
            $userName = Normalizer::text(trim(self::text($user['firstname'] ?? '') . ' ' . self::text($user['lastname'] ?? '')));
            $result['records'][] = new PhoneRecord(
                line: $position,
                mac: Normalizer::mac(self::text($device['mac'] ?? '')),
                serial: Normalizer::text(self::text($device['sn'] ?? '')),
                name: $userName !== '' ? $userName : Normalizer::text(self::text($device['description'] ?? '')),
                manufacturer: Normalizer::text(self::text($device['vendor'] ?? '')),
                model: Normalizer::text(self::text($device['model'] ?? '')),
                firmware: Normalizer::text(self::text($device['version'] ?? ''), 64),
                ip: Normalizer::ip(self::text($device['ip'] ?? '')),
                extension: self::extension($line),
                user: $emails[self::text($user['uuid'] ?? '')] ?? '',
                location: '',
                lastRegistration: null,
                sourceKey: $key,
            );
        }

        return $result;
    }

    /**
     * Première ligne de chaque appareil : position la plus basse, puis identifiant le plus petit.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, array<string, mixed>>
     */
    private static function linesByDevice(array $lines): array
    {
        $first = [];
        foreach ($lines as $line) {
            $device = trim(self::text($line['device_id'] ?? ''));
            if ($device === '') {
                continue;
            }
            $rank = [(int) ($line['position'] ?? 1), (int) ($line['id'] ?? 0)];
            if (!isset($first[$device]) || $rank < $first[$device][0]) {
                $first[$device] = [$rank, $line];
            }
        }

        return array_map(static fn (array $entry): array => $entry[1], $first);
    }

    /**
     * Adresse e-mail de chaque utilisateur de Wazo, par UUID (vide si l'utilisateur n'en a pas).
     *
     * @param list<array<string, mixed>> $users
     * @return array<string, string>
     */
    private static function emails(array $users): array
    {
        $emails = [];
        foreach ($users as $user) {
            $uuid = self::text($user['uuid'] ?? '');
            $email = trim(self::text($user['email'] ?? ''));
            if ($uuid !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $emails[$uuid] = mb_substr($email, 0, 255);
            }
        }

        return $emails;
    }

    /** @param array<string, mixed> $line */
    private static function extension(array $line): string
    {
        $extension = is_array($line['extensions'][0] ?? null) ? $line['extensions'][0] : [];
        $number = trim(self::text($extension['exten'] ?? ''));

        return preg_match('/^[0-9A-Za-z*#+_.-]{1,64}$/', $number) === 1 ? $number : '';
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
