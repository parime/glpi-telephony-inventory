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
 * Un trunk ou un numéro public (SDA) lu dans un IPBX (#55), déjà normalisé. Chaîne vide ou 0 : la
 * source ne donne pas l'information.
 */
final class LineRecord
{
    public const TRUNK = 'trunk';
    public const DID = 'did';

    public const ONLINE = 'online';
    public const OFFLINE = 'offline';

    /** Destinations d'un numéro public. */
    public const TO_NOTHING = 'none';
    public const TO_EXTENSION = 'extension';
    public const TO_VOICEMAIL = 'voicemail';
    public const TO_GROUP = 'group';
    public const TO_QUEUE = 'queue';
    public const TO_IVR = 'ivr';
    public const TO_CONFERENCE = 'conference';
    public const TO_FAX = 'fax';
    public const TO_EXTERNAL = 'external';
    public const TO_HANGUP = 'hangup';
    public const TO_OTHER = 'other';

    /** Refus à la lecture. */
    public const REJECT_NUMBER = 'line_number';
    public const REJECT_TRUNK = 'line_trunk';
    public const REJECT_DUPLICATE = 'line_duplicate';
    public const REJECT_CALLER = 'line_caller';

    /**
     * @param string $key         clé stable (« wazo:did:0140000001 »)
     * @param string $name        numéro public, ou nom du trunk
     * @param string $trunkKey    clé du trunk du numéro, si la source la donne
     * @param bool   $destUnknown la destination désigne une extension que la source ne connaît pas
     * @param string $destUser    adresse e-mail de l'utilisateur de la destination
     */
    public function __construct(
        public readonly int $line,
        public readonly string $kind,
        public readonly string $key,
        public readonly string $name,
        public readonly string $trunkKey = '',
        public readonly string $host = '',
        public readonly int $channels = 0,
        public readonly string $registration = '',
        public readonly string $destType = '',
        public readonly string $destNumber = '',
        public readonly string $destName = '',
        public readonly bool $destUnknown = false,
        public readonly string $destUser = '',
    ) {
    }

    /**
     * Numéro public tel que l'IPBX l'écrit : chiffres, indicatif, ou motif d'une plage de numéros
     * d'Asterisk (« _01400000XX », « _0140[1-3]X. ») ; vide s'il est absent ou illisible.
     */
    public static function number(mixed $value): string
    {
        $number = is_scalar($value) && !is_bool($value) ? trim((string) $value) : '';

        return preg_match('/^[0-9A-Za-z*#+_.!\[\]-]{1,64}$/', $number) === 1 ? $number : '';
    }

    /** Texte d'un champ de la source, vide s'il n'est pas scalaire. */
    public static function text(mixed $value): string
    {
        return is_scalar($value) && !is_bool($value) ? Normalizer::text((string) $value) : '';
    }
}
