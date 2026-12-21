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
 * Lecture d'un export CSV de postes téléphoniques, quel que soit l'IPBX : séparateur détecté
 * (« ; », « , » ou tabulation), en-têtes reconnus sous leurs noms usuels, en français ou en
 * anglais, sans tenir compte de la casse ni des accents. Chaque ligne devient un PhoneRecord ou un
 * refus motivé (code stable, traduit à l'affichage). Sans dépendance à GLPI : testé seul.
 */
final class CsvReader
{
    /** Taille maximale d'un fichier importé (2 Mio) et nombre maximal de lignes de postes. */
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 5000;

    /** Motifs de refus d'une ligne. */
    public const REJECT_IDENTIFIER = 'identifier';
    public const REJECT_MAC = 'mac';
    public const REJECT_IP = 'ip';
    public const REJECT_DATE = 'date';
    public const REJECT_DUPLICATE = 'duplicate';

    /** Erreurs du fichier entier. */
    public const ERROR_EMPTY = 'empty';
    public const ERROR_TOO_LARGE = 'too_large';
    public const ERROR_TOO_MANY_ROWS = 'too_many_rows';
    public const ERROR_NO_IDENTIFIER_COLUMN = 'no_identifier_column';

    /**
     * Champ => en-têtes acceptés (forme simplifiée : minuscules, sans accent ni ponctuation).
     *
     * @var array<string, list<string>>
     */
    public const COLUMNS = [
        'mac'               => ['mac', 'macaddress', 'adressemac', 'hwaddress', 'hardwareaddress'],
        'serial'            => ['serial', 'serialnumber', 'sn', 'numerodeserie', 'serie'],
        'name'              => ['name', 'devicename', 'nom', 'description', 'label'],
        'manufacturer'      => ['manufacturer', 'vendor', 'brand', 'fabricant', 'marque', 'constructeur'],
        'model'             => ['model', 'phonemodel', 'devicetype', 'settype', 'modele', 'type'],
        'firmware'          => ['firmware', 'firmwareversion', 'softwareversion', 'version', 'micrologiciel'],
        'ip'                => ['ip', 'ipaddress', 'adresseip', 'address'],
        'extension'         => ['extension', 'ext', 'directorynumber', 'dn', 'number', 'numero', 'poste', 'line'],
        'user'              => ['user', 'email', 'useremail', 'login', 'username', 'utilisateur', 'courriel'],
        'location'          => ['location', 'site', 'lieu', 'emplacement'],
        'last_registration' => [
            'lastregistration', 'lastregistered', 'lastseen', 'registered', 'dernierenregistrement',
            'derniereconnexion',
        ],
    ];

    /**
     * @return array{
     *     records: list<PhoneRecord>,
     *     rejected: list<array{line: int, reason: string, value: string}>,
     *     columns: list<string>,
     *     error: ?string
     * }
     */
    public static function read(string $content): array
    {
        $result = ['records' => [], 'rejected' => [], 'columns' => [], 'error' => null];
        if (strlen($content) > self::MAX_BYTES) {
            return ['error' => self::ERROR_TOO_LARGE] + $result;
        }
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if (!mb_check_encoding($content, 'UTF-8')) {
            // Exports Windows des IPBX : Windows-1252 ramené en UTF-8.
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $l): bool => trim($l) !== ''));
        if ($lines === []) {
            return ['error' => self::ERROR_EMPTY] + $result;
        }
        if (count($lines) - 1 > self::MAX_ROWS) {
            return ['error' => self::ERROR_TOO_MANY_ROWS] + $result;
        }
        $delimiter = self::delimiter($lines[0]);
        $map = self::mapHeader(str_getcsv($lines[0], $delimiter, '"', ''));
        $result['columns'] = array_keys($map);
        if (!isset($map['mac']) && !isset($map['serial'])) {
            return ['error' => self::ERROR_NO_IDENTIFIER_COLUMN] + $result;
        }
        $seen = [];
        foreach (array_slice($lines, 1) as $index => $line) {
            $number = $index + 2;
            $cells = str_getcsv($line, $delimiter, '"', '');
            $row = [];
            foreach (array_keys(self::COLUMNS) as $field) {
                $row[$field] = isset($map[$field]) ? (string) ($cells[$map[$field]] ?? '') : '';
            }
            $parsed = self::record($number, $row);
            if (is_array($parsed)) {
                $result['rejected'][] = $parsed;
                continue;
            }
            if (isset($seen[$parsed->key()])) {
                $result['rejected'][] = [
                    'line' => $number, 'reason' => self::REJECT_DUPLICATE, 'value' => $parsed->key(),
                ];
                continue;
            }
            $seen[$parsed->key()] = true;
            $result['records'][] = $parsed;
        }

        return $result;
    }

    /**
     * @param array<string, string> $row
     * @return PhoneRecord|array{line: int, reason: string, value: string}
     */
    private static function record(int $number, array $row): PhoneRecord|array
    {
        $mac = null;
        if (trim($row['mac']) !== '') {
            $mac = Normalizer::mac($row['mac']);
            if ($mac === null) {
                return ['line' => $number, 'reason' => self::REJECT_MAC, 'value' => Normalizer::text($row['mac'], 64)];
            }
        }
        $serial = Normalizer::text($row['serial']);
        if ($mac === null && $serial === '') {
            return ['line' => $number, 'reason' => self::REJECT_IDENTIFIER, 'value' => ''];
        }
        $ip = null;
        if (trim($row['ip']) !== '') {
            $ip = Normalizer::ip($row['ip']);
            if ($ip === null) {
                return ['line' => $number, 'reason' => self::REJECT_IP, 'value' => Normalizer::text($row['ip'], 64)];
            }
        }
        $date = null;
        if (trim($row['last_registration']) !== '') {
            $date = Normalizer::dateTime($row['last_registration']);
            if ($date === null) {
                return [
                    'line' => $number, 'reason' => self::REJECT_DATE,
                    'value' => Normalizer::text($row['last_registration'], 64),
                ];
            }
        }

        return new PhoneRecord(
            $number,
            $mac,
            $serial,
            Normalizer::text($row['name']),
            Normalizer::text($row['manufacturer']),
            Normalizer::text($row['model']),
            Normalizer::text($row['firmware']),
            $ip,
            Normalizer::text($row['extension'], 64),
            Normalizer::text($row['user']),
            Normalizer::text($row['location']),
            $date,
        );
    }

    /** Séparateur le plus fréquent de la ligne d'en-tête. */
    private static function delimiter(string $header): string
    {
        $counts = [
            ';'  => substr_count($header, ';'),
            ','  => substr_count($header, ','),
            "\t" => substr_count($header, "\t"),
        ];
        arsort($counts);

        return (string) array_key_first($counts);
    }

    /**
     * Champ => index de colonne, pour les en-têtes reconnus (la première colonne gagne).
     *
     * @param array<int, string|null> $header
     * @return array<string, int>
     */
    private static function mapHeader(array $header): array
    {
        $map = [];
        foreach ($header as $index => $label) {
            $key = self::simplify((string) $label);
            foreach (self::COLUMNS as $field => $aliases) {
                if (!isset($map[$field]) && in_array($key, $aliases, true)) {
                    $map[$field] = (int) $index;
                    break;
                }
            }
        }

        return $map;
    }

    /** « Adresse MAC » => « adressemac », « Dernier enregistrement » => « dernierenregistrement ». */
    private static function simplify(string $label): string
    {
        $ascii = strtr(mb_strtolower(trim($label)), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);

        return (string) preg_replace('/[^a-z0-9]/', '', $ascii);
    }
}
