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
 * Un poste lu dans une source (ligne d'un CSV, puis réponse d'un IPBX) : ce que le plugin sait du
 * téléphone, déjà normalisé. Chaîne vide ou null : valeur inconnue de la source, jamais effacée
 * dans GLPI.
 */
final class PhoneRecord
{
    public function __construct(
        public readonly int $line,
        public readonly ?string $mac,
        public readonly string $serial,
        public readonly string $name,
        public readonly string $manufacturer,
        public readonly string $model,
        public readonly string $firmware,
        public readonly ?string $ip,
        public readonly string $extension,
        public readonly string $user,
        public readonly string $location,
        public readonly ?string $lastRegistration,
        public readonly string $sourceKey = '',
        public readonly string $userAgent = '',
        /** Rapprochement par extension permis avec un téléphone de GLPI sans adresse MAC connue. */
        public readonly bool $matchExtension = false,
    ) {
    }

    /**
     * Clé de rapprochement stable : celle de la source (par exemple « freepbx:1001 » pour un poste
     * lu dans un IPBX qui ne donne ni adresse MAC ni numéro de série), sinon l'adresse MAC, sinon
     * le numéro de série.
     */
    public function key(): string
    {
        if ($this->sourceKey !== '') {
            return $this->sourceKey;
        }

        return $this->mac !== null ? 'mac:' . $this->mac : 'serial:' . mb_strtolower($this->serial);
    }

    /** Nom du téléphone dans GLPI : celui de la source, sinon l'extension, sinon l'adresse MAC. */
    public function displayName(): string
    {
        foreach ([$this->name, $this->extension, (string) $this->mac, $this->serial] as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }
}
