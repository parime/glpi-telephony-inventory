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
        // Source FreePBX (API GraphQL du module API) : adresse, client OAuth2, secret chiffré.
        'freepbx_url'           => '',
        'freepbx_client_id'     => '',
        'freepbx_client_secret' => '',
        // HTTP non chiffré refusé sauf choix explicite (réseau de labo, IPBX sans certificat).
        'freepbx_allow_http'    => '0',
    ];

    /** Réglages chiffrés par la clé de GLPI (GLPIKey), déclarés par le crochet secured_configs. */
    public const SECURED = ['freepbx_client_secret'];

    /**
     * @return array<string, string>
     */
    public static function load(): array
    {
        return array_replace(
            self::DEFAULTS,
            array_intersect_key(\Config::getConfigurationValues(self::CONTEXT), self::DEFAULTS)
        );
    }

    /**
     * Réglages affichables : le secret n'en sort jamais, seule sa présence est indiquée.
     *
     * @return array<string, string>
     */
    public static function forDisplay(): array
    {
        $values = self::load();
        $values['freepbx_has_secret'] = $values['freepbx_client_secret'] !== '' ? '1' : '0';
        unset($values['freepbx_client_secret']);

        return $values;
    }

    /**
     * Enregistre les réglages. Secret FreePBX : un champ vide garde le secret enregistré ; la case
     * « oublier » l'efface.
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input): void
    {
        $values = [
            'absent_days'        => (string) self::absentDays($input['absent_days'] ?? null),
            'version_check'      => empty($input['version_check']) ? '0' : '1',
            'freepbx_url'        => self::url($input['freepbx_url'] ?? ''),
            'freepbx_client_id'  => mb_substr(trim((string) ($input['freepbx_client_id'] ?? '')), 0, 255),
            'freepbx_allow_http' => empty($input['freepbx_allow_http']) ? '0' : '1',
        ];
        $secret = trim((string) ($input['freepbx_client_secret'] ?? ''));
        if (!empty($input['freepbx_forget_secret'])) {
            $values['freepbx_client_secret'] = '';
        } elseif ($secret !== '') {
            $values['freepbx_client_secret'] = self::encrypted(mb_substr($secret, 0, 1024));
        }
        \Config::setConfigurationValues(self::CONTEXT, $values);
    }

    /** Secret du client FreePBX en clair, pour l'appel à l'API seulement ; vide s'il manque. */
    public static function freepbxSecret(): string
    {
        $stored = self::load()['freepbx_client_secret'];
        if ($stored === '') {
            return '';
        }

        return (string) (new \GLPIKey())->decrypt($stored);
    }

    /**
     * Adresse de l'IPBX : protocole http ou https et nom d'hôte obligatoires, sans identifiants,
     * requête ni fragment, sans barre finale ; vide sinon.
     */
    public static function url(mixed $value): string
    {
        $url = rtrim(trim((string) $value), '/');
        $parts = parse_url($url);
        if (
            $url === '' || mb_strlen($url) > 255 || !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return '';
        }

        return $url;
    }

    /**
     * Chiffre le secret, sauf si GLPI le fait lui-même (réglage déclaré par le crochet
     * secured_configs, chargé avec le plugin) : jamais de double chiffrement, jamais en clair.
     */
    private static function encrypted(string $secret): string
    {
        $key = new \GLPIKey();

        if ($key->isConfigSecured(self::CONTEXT, 'freepbx_client_secret')) {
            return $secret;
        }

        return (string) $key->encrypt($secret);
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
