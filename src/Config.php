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
 * Réglages du plugin, dans la table de configuration du cœur (contexte « plugin:telephonyinventory »).
 * Saisis uniquement depuis la page du plugin (front/config.php), retirés à la désinstallation.
 * Chaque valeur est validée ici, jamais reprise telle quelle de la requête.
 */
final class Config
{
    private const CONTEXT = 'plugin:telephonyinventory';

    /** @var array<string, string> */
    public const DEFAULTS = [
        // Un poste sans enregistrement SIP depuis ce nombre de jours est signalé absent.
        'absent_days'     => '30',
        // Composant « Version du plugin » (charte section 9 bis) : désactivable pour une instance
        // sans accès à Internet.
        'version_check'   => '1',
    ];

    /**
     * @return array<string, string>
     */
    public static function load(): array
    {
        return array_intersect_key(\Config::getConfigurationValues(self::CONTEXT), self::DEFAULTS) + self::DEFAULTS;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): void
    {
        \Config::setConfigurationValues(self::CONTEXT, [
            'absent_days'     => (string) self::absentDays($input['absent_days'] ?? null),
            'version_check'   => empty($input['version_check']) ? '0' : '1',
        ]);
    }

    /** Délai d'absence borné entre 1 et 365 jours ; 30 par défaut. */
    public static function absentDays(mixed $value): int
    {
        $days = is_numeric($value) ? (int) $value : (int) self::DEFAULTS['absent_days'];

        return max(1, min(365, $days));
    }

    public static function uninstall(): void
    {
        \Config::deleteConfigurationValues(self::CONTEXT, array_keys(self::DEFAULTS));
    }
}
