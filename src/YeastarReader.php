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
 * Convertit ce que YeastarClient a lu. Champs d'après la documentation citée en tête de YeastarClient.
 *
 * Postes : les téléphones de la liste de provisionnement automatique (adresse MAC, fabricant, modèle,
 * firmware), puis les extensions enregistrées sur un terminal SIP absent de cette liste. Nom et
 * utilisateur (adresse e-mail) viennent de l'extension. Une extension sans téléphone ni terminal SIP
 * enregistré (Linkus seul, par exemple) est signalée, pas importée.
 *
 * Clé de rapprochement « yeastar:<extension> », puis l'adresse MAC. Si plusieurs téléphones partagent une
 * extension, le premier (identifiant le plus petit) a cette clé, les autres « yeastar:<adresse MAC> ».
 *
 * @phpstan-import-type Rejected from LineReader
 * @phpstan-type Destination array{
 *     destType: string, destNumber?: string, destName?: string, destUnknown?: bool, destUser?: string
 * }
 */
final class YeastarReader
{
    public const KEY_PREFIX = 'yeastar:';

    /** Téléphone sans extension ni adresse MAC valide. */
    public const REJECT_PHONE = 'yeastar_phone';
    /** L'IPBX ne sait pas donner sa liste de téléphones (firmware ancien). */
    public const REJECT_NO_LIST = 'yeastar_no_list';

    /** Valeurs documentées d'un téléphone sans extension et d'une extension enregistrée. */
    private const UNASSIGNED = 'Unassigned';
    private const REGISTERED = 'Registered';

    private const NUMBER = '/^[0-9A-Za-z*#+_.-]{1,64}$/D';

    /** Destinations des routes entrantes ; les autres gardent leur code Yeastar. */
    private const DESTINATIONS = [
        ''             => LineRecord::TO_NOTHING,
        'disabled'     => LineRecord::TO_NOTHING,
        'end_call'     => LineRecord::TO_HANGUP,
        'extension'    => LineRecord::TO_EXTENSION,
        'ext_vm'       => LineRecord::TO_VOICEMAIL,
        'group_vm'     => LineRecord::TO_VOICEMAIL,
        'ivr'          => LineRecord::TO_IVR,
        'ring_group'   => LineRecord::TO_GROUP,
        'queue'        => LineRecord::TO_QUEUE,
        'conference'   => LineRecord::TO_CONFERENCE,
        'external_num' => LineRecord::TO_EXTERNAL,
        'fax_to_email' => LineRecord::TO_FAX,
    ];

    /** États de trunk (« Trunk status ») : au repos ou occupé ; inconnu ou non surveillé ; sinon non connecté. */
    private const TRUNK_ONLINE = [1, 2];
    private const TRUNK_UNKNOWN = [0, 3];

    /**
     * @param array<string, mixed> $inventory lu par YeastarClient::inventory(), avec « read_at »
     * @return array{records: list<PhoneRecord>, rejected: list<Rejected>, error: string|null}
     */
    public static function read(array $inventory): array
    {
        $phones = self::list($inventory['phones'] ?? null);
        $extensions = self::list($inventory['extensions'] ?? null);
        if (count($phones) + count($extensions) > CsvReader::MAX_ROWS) {
            return ['records' => [], 'rejected' => [], 'error' => CsvReader::ERROR_TOO_MANY_ROWS];
        }
        usort($phones, static fn (array $a, array $b): int => (int) self::text($a['id'] ?? 0) <=> (int) self::text($b['id'] ?? 0));
        $readAt = self::text($inventory['read_at'] ?? '') ?: null;
        $rejected = ($inventory['phones_listed'] ?? true) === false
            ? [['line' => 0, 'reason' => self::REJECT_NO_LIST, 'value' => '']]
            : [];
        $byNumber = [];
        foreach ($extensions as $extension) {
            $byNumber[self::text($extension['number'] ?? '')] ??= $extension;
        }
        $numbers = array_map(self::phoneExtensions(...), $phones);
        $shared = array_count_values(array_map(static fn (array $own): string => (string) ($own[0] ?? ''), $numbers));
        $records = $seen = [];
        foreach ($phones as $index => $phone) {
            $number = $numbers[$index][0] ?? '';
            $alone = $number !== '' && $shared[$number] === 1;
            $record = self::phone($phone, $index + 1, $number, $byNumber[$number] ?? [], $alone, $readAt, $seen);
            if (is_string($record)) {
                $value = LineRecord::text($phone['mac'] ?? '') ?: $number;
                $rejected[] = ['line' => $index + 1, 'reason' => $record, 'value' => $value];
                continue;
            }
            $records[] = $record;
        }
        // Extensions restantes : celles qui ne sont sur aucune ligne d'un téléphone de la liste.
        $onPhones = array_flip(array_merge([], ...$numbers));
        foreach ($extensions as $index => $extension) {
            $number = self::text($extension['number'] ?? '');
            if (isset($onPhones[$number])) {
                continue;
            }
            $line = count($phones) + $index + 1;
            $key = self::KEY_PREFIX . mb_strtolower($number);
            $reason = match (true) {
                preg_match(self::NUMBER, $number) !== 1 => FreePbxReader::REJECT_EXTENSION,
                isset($seen[$key])                      => CsvReader::REJECT_DUPLICATE,
                self::endpoints($extension) === []      => FreePbxReader::REJECT_NO_DEVICE,
                default                                 => null,
            };
            if ($reason !== null) {
                $rejected[] = ['line' => $line, 'reason' => $reason, 'value' => mb_substr($number, 0, 64)];
                continue;
            }
            $seen[$key] = true;
            $records[] = self::record($line, $key, $number, $extension, null, self::endpoints($extension)[0], $readAt);
        }

        return ['records' => $records, 'rejected' => $rejected, 'error' => null];
    }

    /**
     * Un téléphone de la liste de provisionnement, ou le motif de son refus.
     *
     * @param array<string, mixed> $phone
     * @param array<string, mixed> $extension
     * @param bool $alone seul téléphone de son extension : l'état et l'adresse de l'extension sont les siens
     * @param array<string, bool> $seen clés et adresses MAC déjà vues
     */
    private static function phone(
        array $phone,
        int $line,
        string $number,
        array $extension,
        bool $alone,
        ?string $readAt,
        array &$seen
    ): PhoneRecord|string {
        $mac = Normalizer::mac(self::text($phone['mac'] ?? ''));
        if ($number === '' && $mac === null) {
            return self::REJECT_PHONE;
        }
        $key = self::KEY_PREFIX . mb_strtolower($number);
        if ($number === '' || (isset($seen[$key]) && $mac !== null)) {
            $key = self::KEY_PREFIX . $mac;
        }
        if (isset($seen[$key]) || ($mac !== null && isset($seen[$mac]))) {
            return CsvReader::REJECT_DUPLICATE;
        }
        $seen[$key] = true;
        if ($mac !== null) {
            $seen[$mac] = true;
        }
        $endpoints = $alone ? self::endpoints($extension) : [];
        $registered = $endpoints !== [] || ($alone && self::text($phone['assigned_ext_status'] ?? '') === self::REGISTERED);
        $assigned = self::text($phone['assigned_ext_name'] ?? '');

        return self::record(
            $line,
            $key,
            $number,
            $extension + ['caller_id_name' => $assigned === self::UNASSIGNED ? '' : $assigned],
            $mac,
            // Adresse privée du téléphone, sinon celle de l'unique terminal SIP de son extension.
            Normalizer::ip(self::text($phone['ip'] ?? '')) ?? (count($endpoints) === 1 ? $endpoints[0] : null),
            $registered ? $readAt : null,
            $phone
        );
    }

    /**
     * @param array<string, mixed> $extension
     * @param array<string, mixed> $phone
     */
    private static function record(
        int $line,
        string $key,
        string $number,
        array $extension,
        ?string $mac = null,
        ?string $ip = null,
        ?string $lastRegistration = null,
        array $phone = []
    ): PhoneRecord {
        $name = LineRecord::text($extension['caller_id_name'] ?? '');

        return new PhoneRecord(
            line: $line,
            mac: $mac,
            serial: '',
            name: $name === $number ? '' : $name,
            manufacturer: LineRecord::text($phone['vendor'] ?? ''),
            model: LineRecord::text($phone['model'] ?? ''),
            firmware: mb_substr(LineRecord::text($phone['firmware'] ?? ''), 0, 64),
            ip: $ip,
            extension: $number,
            user: self::email($extension),
            location: '',
            lastRegistration: $lastRegistration,
            sourceKey: $key,
        );
    }

    /**
     * Extensions d'un téléphone, celle qui le désigne d'abord, puis celles de ses autres lignes SIP.
     *
     * @param array<string, mixed> $phone
     * @return list<string>
     */
    private static function phoneExtensions(array $phone): array
    {
        $lines = self::list($phone['assigned_list'] ?? null);
        usort($lines, static fn (array $a, array $b): int => (int) self::text($a['sip_line'] ?? 0) <=> (int) self::text($b['sip_line'] ?? 0));
        $numbers = array_map(self::text(...), [$phone['assigned_ext_num'] ?? '', ...array_column($lines, 'ext_num')]);

        return array_values(array_unique(array_filter(
            $numbers,
            static fn (string $number): bool => $number !== self::UNASSIGNED && preg_match(self::NUMBER, $number) === 1
        )));
    }

    /**
     * Adresses IP des terminaux SIP en ligne d'une extension (« 192.0.2.10:5060 ») ; null si illisible.
     *
     * @param array<string, mixed> $extension
     * @return list<string|null>
     */
    private static function endpoints(array $extension): array
    {
        $online = array_filter(
            self::list($extension['sip'] ?? null),
            static fn (array $endpoint): bool => self::text($endpoint['status'] ?? '') === '1'
        );

        return array_values(array_map(static function (array $endpoint): ?string {
            $address = self::text($endpoint['ip'] ?? '');

            return Normalizer::ip($address) ?? Normalizer::ip(trim((string) preg_replace('/:[0-9]+$/D', '', $address), '[]'));
        }, $online));
    }

    /**
     * Trunks et numéros publics des routes entrantes (#55). Une route sans numéro (tous les numéros) est
     * signalée. Destination : celle des heures d'ouverture ; pour des plages horaires personnalisées, celle
     * de la première plage ; sinon la destination par défaut.
     *
     * @param array<string, mixed> $read lu par YeastarClient::lines()
     * @return array{records: list<LineRecord>, rejected: list<Rejected>}
     */
    public static function lines(array $read): array
    {
        $extensions = $ids = [];
        foreach (self::list($read['extensions'] ?? null) as $extension) {
            $number = LineRecord::number($extension['number'] ?? null);
            if ($number === '') {
                continue;
            }
            $extensions[$number] = $extension;
            $ids[self::text($extension['id'] ?? '')] = $number;
        }
        $records = $general = $byCaller = $rejected = [];
        $line = 0;
        foreach (self::list($read['trunks'] ?? null) as $trunk) {
            $line++;
            $id = LineRecord::text($trunk['id'] ?? '');
            if (!ctype_digit($id)) {
                $rejected[] = ['line' => $line, 'reason' => LineRecord::REJECT_TRUNK, 'value' => $id];
                continue;
            }
            $records[] = self::trunk($trunk, $line, $id);
        }
        foreach (self::list($read['routes'] ?? null) as $route) {
            $line++;
            $numbers = array_filter(
                self::publicNumbers($route, $extensions, $ids),
                static fn (array $entry): bool => $entry[0] !== ''
            );
            if ($numbers === []) {
                $rejected[] = ['line' => $line, 'reason' => LineRecord::REJECT_NUMBER, 'value' => LineRecord::text($route['name'] ?? '')];
            }
            $trunks = array_column(self::list($route['trunk_list'] ?? null), 'id');
            foreach ($numbers as [$number, $destination]) {
                $record = new LineRecord(...[
                    'line'     => $line,
                    'kind'     => LineRecord::DID,
                    'key'      => self::KEY_PREFIX . 'did:' . $number,
                    'name'     => $number,
                    // Une route de plusieurs trunks ne dit pas lequel porte le numéro.
                    'trunkKey' => count($trunks) === 1 && is_int($trunks[0]) ? self::KEY_PREFIX . 'trunk:' . $trunks[0] : '',
                ] + $destination);
                if (self::isForSomeCallers($route)) {
                    $byCaller[] = $record;
                } else {
                    $general[] = $record;
                }
            }
        }
        $dids = LineReader::generalFirst($general, $byCaller);

        return [
            'records'  => array_merge($records, $dids['records']),
            'rejected' => array_merge($rejected, $dids['rejected']),
        ];
    }

    /** @param array<string, mixed> $trunk */
    private static function trunk(array $trunk, int $line, string $id): LineRecord
    {
        $name = LineRecord::text($trunk['name'] ?? '');
        $status = $trunk['status'] ?? null;

        return new LineRecord(
            line: $line,
            kind: LineRecord::TRUNK,
            key: self::KEY_PREFIX . 'trunk:' . $id,
            name: $name !== '' ? $name : 'Yeastar trunk ' . $id,
            host: (string) preg_replace('/:[0-9]+$/D', '', LineRecord::text($trunk['host_port'] ?? '')),
            registration: match (true) {
                !is_int($status) || in_array($status, self::TRUNK_UNKNOWN, true) => '',
                in_array($status, self::TRUNK_ONLINE, true)                      => LineRecord::ONLINE,
                default                                                          => LineRecord::OFFLINE,
            },
        );
    }

    /**
     * Route limitée à certains appelants (numéros ou répertoires).
     *
     * @param array<string, mixed> $route
     */
    private static function isForSomeCallers(array $route): bool
    {
        return match (self::text($route['cid_option'] ?? '')) {
            'patterns'  => self::list($route['cid_pattern_list'] ?? null) !== [],
            // Documenté comme un tableau, montré en texte (« [10,5] ») dans les exemples.
            'phonebook' => preg_match('/[0-9]/', (string) json_encode($route['cid_to_phonebook'] ?? null)) === 1,
            default     => false,
        };
    }

    /**
     * Numéros publics d'une route et destination de chacun, selon son mode (did_option).
     *
     * @param array<string, mixed> $route
     * @param array<int|string, array<string, mixed>> $extensions par numéro
     * @param array<int|string, string> $ids numéro d'extension par identifiant
     * @return list<array{0: string, 1: Destination}>
     */
    private static function publicNumbers(array $route, array $extensions, array $ids): array
    {
        $destination = self::destination($route, $extensions, $ids);
        $start = LineRecord::number($route['did_to_ext_start'] ?? null);
        $end = LineRecord::number($route['did_to_ext_end'] ?? null);

        return match (self::text($route['did_option'] ?? '')) {
            'patterns'            => array_map(
                static fn (array $pattern): array => [LineRecord::number($pattern['did_pattern'] ?? null), $destination],
                self::list($route['did_pattern_list'] ?? null)
            ),
            'pattern_to_ext'      => [[LineRecord::number($route['did_pattern_to_ext'] ?? null), $destination]],
            'range_to_ext'        => [[$start !== '' && $end !== '' ? LineRecord::number($start . '-' . $end) : '', $destination]],
            // Chaque numéro a son extension, sauf si la route les envoie tous ailleurs.
            'pattern_to_ext_list' => array_map(
                static fn (array $pair): array => [
                    LineRecord::number($pair['did_pattern'] ?? null),
                    str_starts_with($destination['destName'] ?? '', 'pattern_to_ext_list')
                        ? self::toExtension($ids[self::text($pair['did_pattern_to_ext'] ?? '')] ?? '', $extensions)
                        : $destination,
                ],
                self::list($route['did_pattern_to_ext_list'] ?? null)
            ),
            default               => [],
        };
    }

    /**
     * @param array<string, mixed> $route
     * @param array<int|string, array<string, mixed>> $extensions
     * @param array<int|string, string> $ids
     * @return Destination
     */
    private static function destination(array $route, array $extensions, array $ids): array
    {
        $periods = self::list($route['time_condition_value'] ?? null);
        usort($periods, static fn (array $a, array $b): int => (int) self::text($a['pos'] ?? 0) <=> (int) self::text($b['pos'] ?? 0));
        [$code, $value] = match (self::text($route['time_condition'] ?? '')) {
            'global', 'route_scope' => [$route['business_hours_destination'] ?? '', $route['business_hours_destination_value'] ?? ''],
            'custom'                => [$periods[0]['dest'] ?? '', $periods[0]['dest_value'] ?? ''],
            default                 => [$route['default_destination'] ?? '', $route['default_desination_value'] ?? ''],
        };
        $code = self::text($code);
        $value = LineRecord::text($value);
        $type = self::DESTINATIONS[$code] ?? LineRecord::TO_OTHER;
        if (self::text($route['time_condition'] ?? '') === 'custom' && !in_array($code, ['external_num', 'play_greeting'], true)) {
            // Ici la documentation donne un identifiant, et non « numéro-nom » : seul celui d'une extension se résout.
            $value = in_array($code, ['extension', 'ext_vm'], true) ? ($ids[$value] ?? '') : '';
        }
        // « 1005-Ashley Gardner » : numéro, puis nom.
        [$number, $name] = preg_match('/^([0-9*#+]+)-(.*)$/Du', $value, $match) === 1 ? [$match[1], $match[2]] : [$value, ''];

        return match ($type) {
            LineRecord::TO_NOTHING, LineRecord::TO_HANGUP => ['destType' => $type],
            LineRecord::TO_EXTENSION                      => self::toExtension($number, $extensions, $name),
            LineRecord::TO_OTHER                          => ['destType' => $type, 'destName' => trim($code . ' ' . $value)],
            LineRecord::TO_EXTERNAL                       => ['destType' => $type, 'destNumber' => LineRecord::number($value)],
            LineRecord::TO_FAX                            => ['destType' => $type, 'destName' => $value],
            default                                       => [
                'destType'   => $type,
                'destNumber' => LineRecord::number($number),
                'destName'   => $name === $number ? '' : $name,
            ] + ($code === 'ext_vm' ? self::toExtension($number, $extensions) : []),
        };
    }

    /**
     * @param array<int|string, array<string, mixed>> $extensions
     * @return Destination
     */
    private static function toExtension(string $number, array $extensions, string $name = ''): array
    {
        $extension = $extensions[$number] ?? null;

        return [
            'destType'    => LineRecord::TO_EXTENSION,
            'destNumber'  => LineRecord::number($number),
            'destName'    => $name !== '' ? $name : LineRecord::text($extension['caller_id_name'] ?? ''),
            'destUnknown' => $extension === null,
            'destUser'    => $extension === null ? '' : self::email($extension),
        ];
    }

    /** @param array<string, mixed> $extension */
    private static function email(array $extension): string
    {
        $email = self::text($extension['email_addr'] ?? '');

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($email, 0, 255) : '';
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) && !is_bool($value) ? trim((string) $value) : '';
    }
}
