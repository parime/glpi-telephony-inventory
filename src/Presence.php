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
 * Présence d'un poste d'après son dernier enregistrement SIP : enregistré, absent depuis plus du
 * délai réglé, ou inconnu (la source ne donne pas de date). Sans dépendance à GLPI : testé seul.
 */
final class Presence
{
    public const REGISTERED = 'registered';
    public const ABSENT = 'absent';
    public const UNKNOWN = 'unknown';

    /**
     * @param ?string $lastRegistration « Y-m-d H:i:s », null si inconnue
     * @param string  $now              « Y-m-d H:i:s » (heure de la session GLPI)
     */
    public static function of(?string $lastRegistration, string $now, int $absentDays): string
    {
        if ($lastRegistration === null || $lastRegistration === '') {
            return self::UNKNOWN;
        }
        $limit = (new \DateTimeImmutable($now))->modify('-' . max(1, $absentDays) . ' days');

        return new \DateTimeImmutable($lastRegistration) < $limit ? self::ABSENT : self::REGISTERED;
    }

    /** Badge commun (charte, section 8) : sorte de badge du partiel _badge.html.twig. */
    public static function badge(string $presence): string
    {
        return match ($presence) {
            self::REGISTERED => 'ok',
            self::ABSENT     => 'warning',
            default          => 'neutral',
        };
    }
}
