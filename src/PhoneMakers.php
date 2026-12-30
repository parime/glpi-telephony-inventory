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
 * Fabricants de téléphones IP reconnus par le préfixe (OUI) d'une adresse MAC (#49). Préfixes livrés :
 * data/phone-makers.json, extrait du registre public de l'IEEE (https://standards-oui.ieee.org/) par
 * tools/update-phone-makers.py, jamais téléchargé par le plugin. Les réglages décochent des fabricants
 * et ajoutent des préfixes. Sans dépendance à GLPI : testé seul.
 *
 * Un préfixe désigne le fabricant de la carte réseau, pas le type du matériel : le résultat est une
 * proposition à vérifier, surtout pour un fabricant « generalist » (Cisco, Avaya...).
 */
final class PhoneMakers
{
    /** Préfixes ajoutés : au plus ce nombre de lignes. */
    public const MAX_CUSTOM = 500;

    private const FILE = __DIR__ . '/../data/phone-makers.json';

    /** Tailles des blocs du registre de l'IEEE, en chiffres hexadécimaux (MA-L, MA-M, MA-S). */
    private const LENGTHS = [9, 7, 6];

    /** @var array<string, array{name: string, generalist: bool}> par préfixe « aa:bb:cc » */
    private array $prefixes = [];

    /**
     * @param list<string> $disabled clés des fabricants livrés décochés
     * @param string $custom préfixes ajoutés, un par ligne, suivis du nom du fabricant
     */
    public function __construct(array $disabled = [], string $custom = '')
    {
        foreach (self::registry()['makers'] as $maker) {
            if (in_array($maker['key'], $disabled, true)) {
                continue;
            }
            foreach ($maker['prefixes'] as $prefix) {
                $this->prefixes[self::format($prefix)] = [
                    'name' => $maker['name'], 'generalist' => $maker['generalist'],
                ];
            }
        }
        foreach (self::custom($custom)['prefixes'] as $prefix => $name) {
            $this->prefixes[$prefix] = ['name' => $name, 'generalist' => false];
        }
    }

    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(Config::items($values['phone_makers_off']), $values['phone_prefixes']);
    }

    /**
     * @return array{
     *     source: string, url: string, date: string,
     *     makers: list<array{key: string, name: string, generalist: bool, organizations: list<string>, prefixes: list<string>}>
     * }
     */
    public static function registry(): array
    {
        static $registry = null;

        return $registry ??= json_decode((string) file_get_contents(self::FILE), true, 8, JSON_THROW_ON_ERROR);
    }

    /**
     * Préfixes ajoutés dans les réglages : « 80:5E:C0 Yealink », « 805EC0;Yealink » ou le préfixe seul ;
     * 6, 7 ou 9 chiffres hexadécimaux. Une ligne illisible est refusée.
     *
     * @return array{prefixes: array<string, string>, refused: int} nom du fabricant par préfixe
     */
    public static function custom(string $value): array
    {
        $prefixes = [];
        $refused = 0;
        foreach (preg_split('/\R/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $found = preg_match('/^([0-9a-f:.\-]+)(?:[\s;,]+(.*))?$/i', $line, $m) === 1;
            $hex = $found ? strtolower((string) preg_replace('/[:.\-]/', '', $m[1])) : '';
            if (!in_array(strlen($hex), self::LENGTHS, true) || count($prefixes) >= self::MAX_CUSTOM) {
                $refused++;
                continue;
            }
            $prefixes[self::format($hex)] = Normalizer::text($m[2] ?? '', 60);
        }

        return ['prefixes' => $prefixes, 'refused' => $refused];
    }

    /**
     * Forme enregistrée des préfixes ajoutés, une ligne chacun.
     *
     * @param array<string, string> $prefixes
     */
    public static function customText(array $prefixes): string
    {
        $lines = [];
        foreach ($prefixes as $prefix => $name) {
            $lines[] = trim(strtoupper($prefix) . ' ' . $name);
        }

        return implode("\n", $lines);
    }

    /** @return list<string> préfixes « aa:bb:cc » recherchés, d'un fabricant généraliste ou non */
    public function prefixes(bool $generalist): array
    {
        return array_keys(array_filter(
            $this->prefixes,
            static fn (array $maker): bool => $maker['generalist'] === $generalist
        ));
    }

    /**
     * Fabricant d'une adresse MAC normalisée (Normalizer::mac), le préfixe le plus long d'abord.
     *
     * @return array{name: string, generalist: bool}|null
     */
    public function find(string $mac): ?array
    {
        $hex = str_replace(':', '', $mac);
        foreach (self::LENGTHS as $length) {
            $maker = $this->prefixes[self::format(substr($hex, 0, $length))] ?? null;
            if ($maker !== null) {
                return $maker;
            }
        }

        return null;
    }

    /** « 805EC0 » en « 80:5e:c0 » : début d'une adresse MAC telle que GLPI l'enregistre. */
    private static function format(string $hex): string
    {
        return implode(':', str_split(strtolower($hex), 2));
    }
}
