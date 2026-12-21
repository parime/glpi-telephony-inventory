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
 * Fabricant, modèle et firmware déduits de l'en-tête User-Agent d'un poste SIP, pour les formats
 * usuels des familles courantes. Un User-Agent non reconnu ne donne rien : il est gardé tel quel
 * dans l'onglet IPBX du téléphone, jamais deviné.
 */
final class UserAgent
{
    /** @var array<string, string> expression => fabricant ; groupes : modèle, firmware */
    private const PATTERNS = [
        '/^Yealink\s+(?:SIP-)?([A-Za-z0-9][\w-]*)\s+v?(\d[\w.]*)/i'                    => 'Yealink',
        '/^Polycom(?:VVX|SoundPoint\w*|SoundStation\w*|RealPresence\w*)?-([\w]+)-UA\/(\d[\w.]*)/i' => 'Poly',
        '/^Poly\/?\s*([A-Za-z]+[\w-]*)\/(\d[\w.]*)/i'                                => 'Poly',
        '/^Cisco-(CP-?\w+)\/(\d[\w.-]*)/i'                                           => 'Cisco',
        '/^Grandstream\s+([A-Za-z]+[\w-]*)\s+(\d[\w.]*)/i'                           => 'Grandstream',
        '/^snom-?([A-Za-z]*\d[\w-]*)\/(\d[\w.-]*)/i'                                 => 'Snom',
        '/^(?:Mitel|Aastra)\s+([A-Za-z]*\d[\w-]*)\/(\d[\w.]*)/i'                     => 'Mitel',
        '/^Fanvil\s+([A-Za-z]+[\w-]*)\s+(\d[\w.]*)/i'                                => 'Fanvil',
    ];

    /**
     * @return array{manufacturer: string, model: string, firmware: string}
     */
    public static function parse(string $userAgent): array
    {
        $userAgent = trim($userAgent);
        foreach (self::PATTERNS as $pattern => $manufacturer) {
            if (preg_match($pattern, $userAgent, $m) === 1) {
                return [
                    'manufacturer' => $manufacturer,
                    'model'        => Normalizer::text(str_replace('_', ' ', $m[1]), 64),
                    'firmware'     => Normalizer::text($m[2], 64),
                ];
            }
        }

        return ['manufacturer' => '', 'model' => '', 'firmware' => ''];
    }
}
