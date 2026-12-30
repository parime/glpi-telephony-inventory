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
 * Convertit les trunks et les routes entrantes lus dans un IPBX (#55) en lignes à importer. Les champs
 * lus sont ceux des documentations citées en tête de chaque client. Une source qui ne documente pas un
 * élément ne le donne pas : FreePBX n'expose pas ses trunks, et ni FreePBX ni Wazo ne relient un numéro
 * public à un trunk.
 *
 * @phpstan-type Rejected array{line: int, reason: string, value: string}
 * @phpstan-type Lines array{records: list<LineRecord>, rejected: list<Rejected>, error: string|null}
 */
final class LineReader
{
    /** Destinations de 3CX (énumération Pbx.DestinationType). */
    private const THREECX_TYPES = [
        'None'      => LineRecord::TO_NOTHING,
        'Extension' => LineRecord::TO_EXTENSION,
        'VoiceMail' => LineRecord::TO_VOICEMAIL,
        'Queue'     => LineRecord::TO_QUEUE,
        'RingGroup' => LineRecord::TO_GROUP,
        'IVR'       => LineRecord::TO_IVR,
        'External'  => LineRecord::TO_EXTERNAL,
        'Fax'       => LineRecord::TO_FAX,
    ];

    /** Destinations de Wazo (BaseDestinationSchema) => [type, champ du nom]. */
    private const WAZO_TYPES = [
        'none'       => [LineRecord::TO_NOTHING, ''],
        'hangup'     => [LineRecord::TO_HANGUP, ''],
        'group'      => [LineRecord::TO_GROUP, 'group_label'],
        'queue'      => [LineRecord::TO_QUEUE, 'queue_label'],
        'ivr'        => [LineRecord::TO_IVR, 'ivr_name'],
        'conference' => [LineRecord::TO_CONFERENCE, 'conference_name'],
        'voicemail'  => [LineRecord::TO_VOICEMAIL, 'voicemail_name'],
        'outcall'    => [LineRecord::TO_EXTERNAL, 'exten'],
    ];

    /**
     * @param array<string, mixed> $read contenu lu par la méthode lines() du client
     * @return Lines
     */
    public static function read(string $source, array $read): array
    {
        $result = match ($source) {
            PhoneImporter::SOURCE_FREEPBX => self::freepbx($read),
            PhoneImporter::SOURCE_WAZO    => self::wazo($read),
            PhoneImporter::SOURCE_3CX     => self::threecx($read),
            PhoneImporter::SOURCE_YEASTAR => YeastarReader::lines($read),
            default                       => throw new \InvalidArgumentException('unknown source'),
        };
        if (count($result['records']) + count($result['rejected']) > CsvReader::MAX_ROWS) {
            return ['records' => [], 'rejected' => [], 'error' => CsvReader::ERROR_TOO_MANY_ROWS];
        }
        // Un numéro lu deux fois : le premier l'emporte.
        $seen = [];
        $records = [];
        foreach ($result['records'] as $record) {
            if (isset($seen[$record->key])) {
                $result['rejected'][] = [
                    'line' => $record->line, 'reason' => LineRecord::REJECT_DUPLICATE, 'value' => $record->name,
                ];
                continue;
            }
            $seen[$record->key] = true;
            $records[] = $record;
        }

        return ['records' => $records, 'rejected' => $result['rejected'], 'error' => null];
    }

    /**
     * Routes entrantes de FreePBX. La destination est un texte « catégorie: description » (exemple de la
     * documentation : « Extensions: 4001 Extension 4001 »), absent si FreePBX ne la connaît pas.
     *
     * @param array<string, mixed> $read
     * @return array{records: list<LineRecord>, rejected: list<Rejected>}
     */
    private static function freepbx(array $read): array
    {
        $known = array_flip(array_map(LineRecord::text(...), is_array($read['extensions'] ?? null) ? $read['extensions'] : []));
        $general = $byCaller = $rejected = [];
        foreach (self::list($read['routes'] ?? null) as $index => $route) {
            $number = LineRecord::number($route['extension'] ?? null);
            if ($number === '') {
                // Route sans numéro : « tous les numéros », rien à inventorier.
                $rejected[] = [
                    'line' => $index + 1, 'reason' => LineRecord::REJECT_NUMBER,
                    'value' => LineRecord::text($route['description'] ?? ''),
                ];
                continue;
            }
            [$type, $destination, $name] = self::freepbxDestination(LineRecord::text($route['destinationConnection'] ?? null));
            $record = new LineRecord(
                line: $index + 1,
                kind: LineRecord::DID,
                key: PhoneImporter::SOURCE_FREEPBX . ':did:' . $number,
                name: $number,
                destType: $type,
                destNumber: $destination,
                destName: $name,
                destUnknown: $destination !== '' && !isset($known[$destination]),
            );
            if (LineRecord::text($route['cidnum'] ?? '') === '') {
                $general[] = $record;
            } else {
                $byCaller[] = $record;
            }
        }
        $dids = self::generalFirst($general, $byCaller);

        return ['records' => $dids['records'], 'rejected' => array_merge($rejected, $dids['rejected'])];
    }

    /**
     * Plusieurs routes pour un numéro, selon l'appelant : la route générale l'emporte.
     *
     * @param list<LineRecord> $general  routes de tous les appelants
     * @param list<LineRecord> $byCaller routes de certains appelants seulement
     * @return array{records: list<LineRecord>, rejected: list<Rejected>}
     */
    public static function generalFirst(array $general, array $byCaller): array
    {
        $rejected = [];
        $keys = array_flip(array_map(static fn (LineRecord $record): string => $record->key, $general));
        foreach ($byCaller as $record) {
            if (isset($keys[$record->key])) {
                $rejected[] = ['line' => $record->line, 'reason' => LineRecord::REJECT_CALLER, 'value' => $record->name];
            } else {
                $general[] = $record;
                $keys[$record->key] = true;
            }
        }

        return ['records' => $general, 'rejected' => $rejected];
    }

    /** @return array{0: string, 1: string, 2: string} type, numéro, nom */
    private static function freepbxDestination(string $text): array
    {
        if ($text === '') {
            return [LineRecord::TO_NOTHING, '', ''];
        }
        // Catégories du module Core (core_destinations) ; les autres modules gardent leur texte entier.
        if (preg_match('/^(Extensions|Users|Voicemail) ?: ?([0-9*#]+)(?: (.*))?$/', $text, $match) === 1) {
            return [
                $match[1] === 'Voicemail' ? LineRecord::TO_VOICEMAIL : LineRecord::TO_EXTENSION, $match[2], $match[3] ?? '',
            ];
        }
        if (preg_match('/^Terminate Call ?: ?(.*)$/', $text, $match) === 1) {
            return [LineRecord::TO_HANGUP, '', $match[1]];
        }

        return [LineRecord::TO_OTHER, '', $text];
    }

    /**
     * @param array<string, mixed> $read
     * @return array{records: list<LineRecord>, rejected: list<Rejected>}
     */
    private static function wazo(array $read): array
    {
        $records = $rejected = $states = $users = $known = [];
        foreach (self::list($read['states'] ?? null) as $state) {
            if (is_bool($state['registered'] ?? null)) {
                $states[LineRecord::text($state['id'] ?? '')] = $state['registered'] ? LineRecord::ONLINE : LineRecord::OFFLINE;
            }
        }
        foreach (self::list($read['users'] ?? null) as $user) {
            $users[LineRecord::text($user['id'] ?? '')] = $user;
        }
        foreach (self::list($read['extensions'] ?? null) as $extension) {
            $known[LineRecord::number($extension['exten'] ?? '')] = true;
        }
        foreach (self::list($read['trunks'] ?? null) as $index => $trunk) {
            $id = LineRecord::text($trunk['id'] ?? '');
            if (!ctype_digit($id)) {
                $rejected[] = ['line' => $index + 1, 'reason' => LineRecord::REJECT_TRUNK, 'value' => $id];
                continue;
            }
            $name = LineRecord::text($trunk['name'] ?? '');
            $records[] = new LineRecord(
                line: $index + 1,
                kind: LineRecord::TRUNK,
                key: PhoneImporter::SOURCE_WAZO . ':trunk:' . $id,
                name: $name !== '' ? $name : 'Wazo trunk ' . $id,
                host: LineRecord::text($trunk['host'] ?? ''),
                registration: $states[$id] ?? '',
            );
        }
        $line = count(self::list($read['trunks'] ?? null));
        foreach (self::list($read['incalls'] ?? null) as $incall) {
            $line++;
            $destination = self::wazoDestination(self::map($incall['destination'] ?? null), $users, $known);
            $numbers = array_filter(array_map(
                static fn (array $extension): string => LineRecord::number($extension['exten'] ?? null),
                self::list($incall['extensions'] ?? null)
            ), static fn (string $number): bool => $number !== '');
            if ($numbers === []) {
                $rejected[] = [
                    'line' => $line, 'reason' => LineRecord::REJECT_NUMBER, 'value' => LineRecord::text($incall['id'] ?? ''),
                ];
            }
            foreach ($numbers as $number) {
                $records[] = new LineRecord(...[
                    'line' => $line, 'kind' => LineRecord::DID, 'name' => $number,
                    'key'  => PhoneImporter::SOURCE_WAZO . ':did:' . $number,
                ] + $destination);
            }
        }

        return ['records' => $records, 'rejected' => $rejected];
    }

    /**
     * @param array<string, mixed> $destination
     * @param array<int|string, array<string, mixed>> $users utilisateurs par identifiant
     * @param array<int|string, bool> $known numéros des extensions
     * @return array{destType: string, destNumber?: string, destName?: string, destUnknown?: bool, destUser?: string}
     */
    private static function wazoDestination(array $destination, array $users, array $known): array
    {
        $type = LineRecord::text($destination['type'] ?? '');
        if ($type === 'user') {
            $user = $users[LineRecord::text($destination['user_id'] ?? '')] ?? null;
            $email = LineRecord::text($user['email'] ?? '');

            return [
                'destType'    => LineRecord::TO_EXTENSION,
                'destNumber'  => LineRecord::number($user['exten'] ?? ''),
                'destName'    => LineRecord::text(
                    LineRecord::text($destination['user_firstname'] ?? '') . ' ' . LineRecord::text($destination['user_lastname'] ?? '')
                ),
                'destUnknown' => $user === null,
                'destUser'    => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            ];
        }
        if ($type === 'extension') {
            $number = LineRecord::number($destination['exten'] ?? '');

            return [
                'destType' => LineRecord::TO_EXTENSION, 'destNumber' => $number, 'destUnknown' => !isset($known[$number]),
            ];
        }
        [$code, $field] = self::WAZO_TYPES[$type] ?? [$type === '' ? LineRecord::TO_NOTHING : LineRecord::TO_OTHER, ''];

        return [
            'destType' => $code,
            'destName' => $code === LineRecord::TO_OTHER ? $type : LineRecord::text($destination[$field] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $read
     * @return array{records: list<LineRecord>, rejected: list<Rejected>}
     */
    private static function threecx(array $read): array
    {
        $records = $rejected = $users = [];
        foreach (self::list($read['users'] ?? null) as $user) {
            $users[LineRecord::number($user['Number'] ?? '')] ??= LineRecord::text($user['EmailAddress'] ?? '');
        }
        $line = 0;
        foreach (self::list($read['trunks'] ?? null) as $trunk) {
            $line++;
            $id = LineRecord::text($trunk['Id'] ?? '');
            if (!ctype_digit($id)) {
                $rejected[] = ['line' => $line, 'reason' => LineRecord::REJECT_TRUNK, 'value' => $id];
                continue;
            }
            $gateway = self::map($trunk['Gateway'] ?? null);
            $online = $trunk['IsOnline'] ?? null;
            $name = LineRecord::text($gateway['Name'] ?? '');
            $records[] = new LineRecord(
                line: $line,
                kind: LineRecord::TRUNK,
                key: PhoneImporter::SOURCE_3CX . ':trunk:' . $id,
                name: $name !== '' ? $name : '3CX trunk ' . (LineRecord::number($trunk['Number'] ?? '') ?: $id),
                host: LineRecord::text($gateway['Host'] ?? ''),
                channels: is_int($trunk['SimultaneousCalls'] ?? null) ? max(0, $trunk['SimultaneousCalls']) : 0,
                registration: is_bool($online) ? ($online ? LineRecord::ONLINE : LineRecord::OFFLINE) : '',
            );
        }
        foreach (self::list($read['dids'] ?? null) as $did) {
            $line++;
            $number = LineRecord::number($did['Number'] ?? null);
            if ($number === '') {
                $rejected[] = [
                    'line' => $line, 'reason' => LineRecord::REJECT_NUMBER, 'value' => LineRecord::text($did['Number'] ?? ''),
                ];
                continue;
            }
            // Destination pendant les heures d'ouverture ; sans règle entrante, le numéro n'en a aucune.
            $destination = self::map(self::map($did['RoutingRule'] ?? null)['OfficeHoursDestination'] ?? null);
            $to = LineRecord::text($destination['To'] ?? '');
            $type = $to === '' ? LineRecord::TO_NOTHING : (self::THREECX_TYPES[$to] ?? LineRecord::TO_OTHER);
            $target = LineRecord::number($destination['Number'] ?? '');
            $person = in_array($type, [LineRecord::TO_EXTENSION, LineRecord::TO_VOICEMAIL], true);
            $email = $person ? ($users[$target] ?? '') : '';
            $trunkId = LineRecord::text($did['TrunkId'] ?? '');
            $name = LineRecord::text($destination['Name'] ?? '');
            $records[] = new LineRecord(
                line: $line,
                kind: LineRecord::DID,
                key: PhoneImporter::SOURCE_3CX . ':did:' . $number,
                name: $number,
                trunkKey: ctype_digit($trunkId) ? PhoneImporter::SOURCE_3CX . ':trunk:' . $trunkId : '',
                destType: $type,
                destNumber: $type === LineRecord::TO_EXTERNAL ? LineRecord::number($destination['External'] ?? '') : $target,
                destName: $name === '' && $type === LineRecord::TO_OTHER ? $to : $name,
                destUnknown: $person && !isset($users[$target]),
                destUser: filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            );
        }

        return ['records' => $records, 'rejected' => $rejected];
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
