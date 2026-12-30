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
 * Convertit les postes SIP de 3CX (GET /xapi/v1/SipDevices) en postes à importer. Un poste SIP = un
 * téléphone : adresse MAC, adresse IP, fabricant, modèle, firmware et User-Agent viennent de son
 * Registrar (Pbx.PhoneRegistrar) ; l'extension vient de son DN (Pbx.Peer, Number) ; le nom et
 * l'utilisateur (adresse e-mail) viennent de l'utilisateur de 3CX qui a ce numéro (GET
 * /xapi/v1/Users), quand le DN est de type « Extension ». 3CX ne donne pas de numéro de série dans
 * ces ressources : il reste vide. Champs d'après https://github.com/3cx/xapi-tutorial/blob/master/swagger.yaml.
 *
 * Clé de rapprochement « 3cx:<Id du poste> » ; un téléphone déjà connu par son adresse MAC
 * (fichier CSV, inventaire, autre IPBX) est complété, pas dupliqué.
 */
final class ThreeCxReader
{
    public const KEY_PREFIX = '3cx:';

    /** Poste sans identifiant valide. */
    public const REJECT_DEVICE = '3cx_device';

    /**
     * @param array<string, mixed> $inventory {devices, users} lus par ThreeCxClient::inventory()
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
        $users = self::usersByNumber(self::list($inventory['users'] ?? null));
        $seen = [];
        $position = 0;
        foreach ($devices as $device) {
            $position++;
            $id = self::text($device['Id'] ?? '');
            if (preg_match('/^[0-9]{1,10}$/', $id) !== 1) {
                $result['rejected'][] = [
                    'line' => $position, 'reason' => self::REJECT_DEVICE, 'value' => mb_substr($id, 0, 64),
                ];
                continue;
            }
            $key = self::KEY_PREFIX . $id;
            if (isset($seen[$key])) {
                $result['rejected'][] = ['line' => $position, 'reason' => CsvReader::REJECT_DUPLICATE, 'value' => $id];
                continue;
            }
            $seen[$key] = true;
            $registrar = is_array($device['Registrar'] ?? null) ? $device['Registrar'] : [];
            $dn = is_array($device['DN'] ?? null) ? $device['DN'] : [];
            $extension = self::extension($dn);
            $user = $extension !== '' && self::text($dn['Type'] ?? '') === 'Extension' ? ($users[$extension] ?? []) : [];
            $userName = Normalizer::text(trim(self::text($user['FirstName'] ?? '') . ' ' . self::text($user['LastName'] ?? '')));
            $result['records'][] = new PhoneRecord(
                line: $position,
                mac: Normalizer::mac(self::text($registrar['MAC'] ?? '')),
                serial: '',
                name: $userName !== '' ? $userName : Normalizer::text(self::text($dn['Name'] ?? '')),
                manufacturer: Normalizer::text(self::text($registrar['Vendor'] ?? '')),
                model: Normalizer::text(self::text($registrar['Model'] ?? '')),
                firmware: Normalizer::text(self::text($registrar['FirmwareVersion'] ?? ''), 64),
                ip: Normalizer::ip(self::text($registrar['IpAddress'] ?? '')),
                extension: $extension,
                user: self::email($user),
                location: '',
                lastRegistration: null,
                sourceKey: $key,
                userAgent: Normalizer::text(self::text($registrar['UserAgent'] ?? '')),
            );
        }

        return $result;
    }

    /**
     * Utilisateurs de 3CX par numéro d'extension (le premier lu l'emporte).
     *
     * @param list<array<string, mixed>> $users
     * @return array<string, array<string, mixed>>
     */
    private static function usersByNumber(array $users): array
    {
        $byNumber = [];
        foreach ($users as $user) {
            $number = trim(self::text($user['Number'] ?? ''));
            if ($number !== '' && !isset($byNumber[$number])) {
                $byNumber[$number] = $user;
            }
        }

        return $byNumber;
    }

    /** @param array<string, mixed> $user */
    private static function email(array $user): string
    {
        $email = trim(self::text($user['EmailAddress'] ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($email, 0, 255) : '';
    }

    /** @param array<string, mixed> $dn */
    private static function extension(array $dn): string
    {
        $number = trim(self::text($dn['Number'] ?? ''));

        return preg_match('/^[0-9A-Za-z*#+_.-]{1,64}$/', $number) === 1 ? $number : '';
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) && !is_bool($value) ? (string) $value : '';
    }
}
