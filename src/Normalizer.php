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
 * Valeurs lues dans une source (adresse MAC, adresse IP, date) ramenées à la forme que GLPI
 * enregistre. Sans dépendance à GLPI : testé seul.
 */
final class Normalizer
{
    /**
     * Adresse MAC en minuscules séparée par « : », comme dans les ports réseau de GLPI. Accepte
     * « 00:11:22:33:44:55 », « 00-11-22-33-44-55 », « 0011.2233.4455 » et « 001122334455 ».
     * Refuse l'adresse nulle et l'adresse de diffusion, qui ne désignent aucun téléphone.
     */
    public static function mac(string $value): ?string
    {
        $hex = strtolower((string) preg_replace('/[\s:.\-]/', '', trim($value)));
        if (!preg_match('/^[0-9a-f]{12}$/', $hex) || $hex === '000000000000' || $hex === 'ffffffffffff') {
            return null;
        }

        return implode(':', str_split($hex, 2));
    }

    /** Adresse IPv4 ou IPv6 valide, sinon null. */
    public static function ip(string $value): ?string
    {
        $value = trim($value);

        return filter_var($value, FILTER_VALIDATE_IP) === false ? null : $value;
    }

    /**
     * Date et heure « Y-m-d H:i:s ». Formats acceptés : ISO 8601 (avec ou sans heure, avec « T »)
     * et « jj/mm/aaaa [hh:mm[:ss]] » des exports européens. Une date impossible est refusée.
     */
    public static function dateTime(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $formats = [
            'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d',
            'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y',
        ];
        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = \DateTimeImmutable::getLastErrors();
            $clean = $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
            if ($date !== false && $clean) {
                return $date->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    /** Texte d'une cellule : espaces retirés, longueur bornée à celle des colonnes de GLPI. */
    public static function text(string $value, int $max = 255): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max);
    }
}
