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
 * Convertit les extensions de FreePBX (fetchAllExtensions) en postes à importer. Clé de
 * rapprochement « freepbx:<extension> » : l'API ne donne ni adresse MAC ni numéro de série.
 * Nom du téléphone : le nom de l'utilisateur FreePBX, sinon la description de l'appareil ; rien
 * si ce n'est que le numéro (le nom retombe alors sur l'extension).
 */
final class FreePbxReader
{
    public const KEY_PREFIX = 'freepbx:';

    /** Extension absente ou invalide. */
    public const REJECT_EXTENSION = 'freepbx_extension';
    /** Extension sans appareil (aucun téléphone derrière, par exemple une extension virtuelle). */
    public const REJECT_NO_DEVICE = 'freepbx_no_device';

    /**
     * @param array<int, mixed> $extensions
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     error: string|null
     * }
     */
    public static function read(array $extensions): array
    {
        $result = ['records' => [], 'rejected' => [], 'error' => null];
        if (count($extensions) > CsvReader::MAX_ROWS) {
            return ['error' => CsvReader::ERROR_TOO_MANY_ROWS] + $result;
        }
        $seen = [];
        $line = 0;
        foreach ($extensions as $extension) {
            $line++;
            $extension = is_array($extension) ? $extension : [];
            $number = trim(self::text($extension['extensionId'] ?? ''));
            if ($number === '' || preg_match('/^[0-9A-Za-z*#+_.-]{1,64}$/', $number) !== 1) {
                $result['rejected'][] = [
                    'line' => $line, 'reason' => self::REJECT_EXTENSION, 'value' => mb_substr($number, 0, 64),
                ];
                continue;
            }
            $device = $extension['coreDevice'] ?? null;
            if (!is_array($device) || trim(self::text($device['deviceId'] ?? '')) === '') {
                $result['rejected'][] = ['line' => $line, 'reason' => self::REJECT_NO_DEVICE, 'value' => $number];
                continue;
            }
            $key = self::KEY_PREFIX . mb_strtolower($number);
            if (isset($seen[$key])) {
                $result['rejected'][] = [
                    'line' => $line, 'reason' => CsvReader::REJECT_DUPLICATE, 'value' => $number,
                ];
                continue;
            }
            $seen[$key] = true;
            $user = is_array($extension['user'] ?? null) ? $extension['user'] : [];
            $result['records'][] = new PhoneRecord(
                line: $line,
                mac: null,
                serial: '',
                name: self::name($number, [$user['name'] ?? '', $device['description'] ?? '']),
                manufacturer: '',
                model: '',
                firmware: '',
                ip: null,
                extension: $number,
                user: '',
                location: '',
                lastRegistration: null,
                sourceKey: $key,
            );
        }

        return $result;
    }

    /** @param list<mixed> $candidates */
    private static function name(string $number, array $candidates): string
    {
        foreach ($candidates as $candidate) {
            $candidate = Normalizer::text(self::text($candidate));
            if ($candidate !== '' && $candidate !== $number) {
                return $candidate;
            }
        }

        return '';
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
