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
 * Convertit les téléphones de Cisco CUCM (CucmClient::inventory()) en postes à importer. Un appareil
 * « SEP<adresse MAC> » = un téléphone. AXL donne la description, le modèle et le propriétaire ;
 * RisPort70 donne l'adresse IP, le firmware actif et l'enregistrement. Un téléphone absent de
 * RisPort70 garde ces valeurs inconnues : rien n'est effacé dans GLPI.
 *
 * Clé de rapprochement « cucm:<nom de l'appareil> », puis adresse MAC, puis extension si un seul
 * téléphone de CUCM la porte (PhoneRecord::$matchExtension).
 */
final class CucmReader
{
    public const KEY_PREFIX = 'cucm:';

    /** Nom qui n'est pas « SEP » suivi d'une adresse MAC. */
    public const REJECT_DEVICE = 'cucm_device';
    /** Lecture partielle, dite dans l'aperçu et le journal (ligne 0). */
    public const NOTICE_STATUS_ACCESS = 'cucm_status_access';
    public const NOTICE_STATUS_FAILED = 'cucm_status_failed';
    public const NOTICE_NODES = 'cucm_nodes';
    public const NOTICE_EXTENSIONS = 'cucm_extensions';

    /** États de RisPort70 (CmDevRegStat) d'un téléphone joignable. */
    private const REGISTERED = ['Registered', 'PartiallyRegistered'];

    /**
     * @param array<string, mixed> $inventory lu par CucmClient::inventory(), avec « read_at »
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function read(array $inventory): array
    {
        $phones = array_values(array_filter(self::map($inventory['phones'] ?? null), 'is_array'));
        if (count($phones) > CsvReader::MAX_ROWS) {
            return ['records' => [], 'rejected' => [], 'error' => CsvReader::ERROR_TOO_MANY_ROWS];
        }
        $devices = self::map($inventory['devices'] ?? null);
        $extensions = self::map($inventory['extensions'] ?? null);
        $readAt = self::text($inventory['read_at'] ?? '') ?: null;
        $numbers = [];
        foreach ($phones as $phone) {
            $name = self::text($phone['name'] ?? '');
            $numbers[$name] = self::text(self::map($devices[$name] ?? null)['number'] ?? '')
                ?: self::text($extensions[$name] ?? '');
        }
        $uses = array_count_values($numbers);
        $records = [];
        $rejected = self::notices($inventory);
        foreach ($phones as $i => $phone) {
            $name = self::text($phone['name'] ?? '');
            if (preg_match(CucmClient::DEVICE_NAME, $name, $match) !== 1) {
                $rejected[] = ['line' => $i + 1, 'reason' => self::REJECT_DEVICE, 'value' => mb_substr($name, 0, 64)];
                continue;
            }
            $device = self::map($devices[$name] ?? null);
            // L'adresse IP d'un téléphone non enregistré n'est plus la sienne à coup sûr.
            $registered = in_array($device['status'] ?? '', self::REGISTERED, true);
            $model = Normalizer::text(self::text($phone['model'] ?? ''));
            $records[] = new PhoneRecord(
                line: $i + 1,
                mac: Normalizer::mac($match[1]),
                serial: '',
                name: Normalizer::text(self::text($phone['description'] ?? '')) ?: $name,
                manufacturer: str_starts_with($model, 'Cisco ') ? 'Cisco' : '',
                model: $model,
                firmware: Normalizer::text(self::text($device['firmware'] ?? ''), 64),
                ip: $registered ? Normalizer::ip(self::text($device['ip'] ?? '')) : null,
                extension: $numbers[$name],
                user: Normalizer::text(self::text($phone['owner'] ?? '')),
                location: '',
                lastRegistration: $registered ? $readAt : null,
                sourceKey: self::KEY_PREFIX . strtolower($name),
                matchExtension: $numbers[$name] !== '' && $uses[$numbers[$name]] === 1,
            );
        }

        return ['records' => $records, 'rejected' => $rejected, 'error' => null];
    }

    /**
     * Ce que la lecture n'a pas pu donner.
     *
     * @param array<string, mixed> $inventory
     * @return list<array{line: int, reason: string, value: string}>
     */
    private static function notices(array $inventory): array
    {
        $notices = [];
        $error = self::text($inventory['status_error'] ?? '');
        if ($error !== '') {
            $notices[] = [
                'line'   => 0,
                'reason' => $error === CucmClient::ERROR_AUTH ? self::NOTICE_STATUS_ACCESS : self::NOTICE_STATUS_FAILED,
                'value'  => '',
            ];
        }
        $reasons = ['nodes_missing' => self::NOTICE_NODES, 'extensions_missing' => self::NOTICE_EXTENSIONS];
        foreach ($reasons as $key => $reason) {
            $count = (int) self::text($inventory[$key] ?? '');
            if ($count > 0) {
                $notices[] = ['line' => 0, 'reason' => $reason, 'value' => (string) $count];
            }
        }

        return $notices;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
