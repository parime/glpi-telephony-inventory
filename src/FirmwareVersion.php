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
 * Comparaison de deux versions de firmware dans les écritures des marques courantes. Règle : ne
 * jamais deviner. Deux versions ne se comparent que si elles ont la même écriture et le même nombre
 * de nombres ; sinon la réponse est « inconnu » (null). Sans dépendance à GLPI : testé seul.
 *
 * Écritures reconnues :
 * - nombres séparés par des points (« 96.86.0.75 » Yealink, « 6.4.3.4250 » Poly, « 1.0.5.52 »
 *   Grandstream, « 10.1.141.13 » Snom), « v » initial toléré ;
 * - Cisco « 14.2(1)SR3 » (firmware des téléphones sur Unified CM) ;
 * - Cisco « 14-2-1-0101-100 », avec ou sans nom d'image (« sip88xx.14-2-1-0101-100.loads ») ;
 * - Cisco multiplateforme « 11-3-7MPP0001-272 » (branche distincte, jamais comparée aux autres).
 */
final class FirmwareVersion
{
    private const DOTTED = 'dotted';
    private const CISCO_PAREN = 'cisco_paren';
    private const CISCO_DASH = 'cisco_dash';
    private const CISCO_MPP = 'cisco_mpp';

    /**
     * @return int|null -1 : $current est plus ancienne que $reference ; 0 : identique ;
     *                  1 : plus récente ; null : impossible à dire
     */
    public static function compare(string $current, string $reference, string $manufacturer = ''): ?int
    {
        $current = trim($current);
        $reference = trim($reference);
        if ($current === '' || $reference === '') {
            return null;
        }
        if (strcasecmp($current, $reference) === 0) {
            return 0;
        }
        $a = self::parse($current);
        $b = self::parse($reference);
        if ($a === null || $b === null || $a[0] !== $b[0] || count($a[1]) !== count($b[1])) {
            return null;
        }
        // Yealink : le premier nombre désigne la famille de matériel, pas une version. Deux
        // familles différentes ne se comparent pas.
        if (stripos($manufacturer, 'yealink') !== false && count($a[1]) === 4 && $a[1][0] !== $b[1][0]) {
            return null;
        }

        return $a[1] <=> $b[1];
    }

    /** L'écriture est-elle reconnue ? */
    public static function isKnownFormat(string $version): bool
    {
        return self::parse(trim($version)) !== null;
    }

    /** @return array{0: string, 1: list<int>}|null écriture et nombres */
    private static function parse(string $version): ?array
    {
        // Nom d'image Cisco (« sip88xx. », « SIP8845_65. ») et extension du fichier de charge.
        $version = (string) preg_replace(
            ['/^(?:cmterm-)?[a-z]\w*\.(?=\d+-\d+-\d+)/i', '/\.(?:loads|zip|sbn)$/i'],
            '',
            $version
        );
        $formats = [
            self::DOTTED      => '/^v?(\d{1,9}(?:\.\d{1,9}){1,5})$/i',
            self::CISCO_PAREN => '/^(\d{1,4})\.(\d{1,4})\((\d{1,4})\)(?:SR(\d{1,4}))?$/i',
            self::CISCO_DASH  => '/^(\d{1,4})-(\d{1,4})-(\d{1,4})-(\d{1,9})(?:-(\d{1,9}))?$/',
            self::CISCO_MPP   => '/^(\d{1,4})[.-](\d{1,4})[.-](\d{1,4})MPP(\d{1,9})(?:-(\d{1,9}))?$/i',
        ];
        foreach ($formats as $format => $pattern) {
            if (preg_match($pattern, $version, $m) !== 1) {
                continue;
            }
            $parts = $format === self::DOTTED ? explode('.', $m[1]) : array_slice($m, 1);
            // « 14.2(1) » : sans correctif, c'est le correctif 0.
            if ($format === self::CISCO_PAREN) {
                $parts = array_pad($parts, 4, '0');
            }

            return [$format, array_map('intval', array_values($parts))];
        }

        return null;
    }
}
