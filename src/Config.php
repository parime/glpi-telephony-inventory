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

    public const TAB_GENERAL = 'general';

    /** @var array<string, string> */
    public const DEFAULTS = [
        // Un poste sans enregistrement SIP depuis ce nombre de jours est signalé absent.
        'absent_days'     => '30',
        // Adresse IP et firmware tenus à jour dans la fiche native du téléphone (#92).
        'native_details'  => '0',
        // Composant « Version du plugin » (charte section 9 bis) : désactivable pour une instance
        // sans accès à Internet.
        'version_check'   => '1',
        // Adresses d'enregistrement (#56) : plages de télétravail autorisé (une par ligne) et
        // notification des postes apparus depuis une adresse publique.
        'remote_ranges'   => '',
        'public_notify'   => '0',
        // Téléphones repérés dans l'inventaire réseau (#49) : fabricants livrés décochés, préfixes MAC
        // ajoutés (un par ligne, avec le nom du fabricant), entités recherchées (vide : toutes).
        'phone_makers_off'   => '',
        'phone_prefixes'     => '',
        'unmanaged_entities' => '',
        // Source FreePBX (API GraphQL du module API) : adresse, client OAuth2, secret chiffré.
        'freepbx_url'           => '',
        'freepbx_client_id'     => '',
        'freepbx_client_secret' => '',
        // HTTP non chiffré refusé sauf choix explicite (réseau de labo, IPBX sans certificat).
        'freepbx_allow_http'    => '0',
        // Source Asterisk (AMI, TCP) : hôte, port, compte AMI, secret chiffré, TLS facultatif.
        'asterisk_host'         => '',
        'asterisk_port'         => '5038',
        'asterisk_username'     => '',
        'asterisk_secret'       => '',
        'asterisk_tls'          => '0',
        // Source Wazo Platform (wazo-auth et wazo-confd) : adresse, compte, mot de passe chiffré,
        // tenant facultatif (UUID), HTTP non chiffré refusé sauf choix explicite.
        'wazo_url'              => '',
        'wazo_username'         => '',
        'wazo_password'         => '',
        'wazo_tenant'           => '',
        'wazo_allow_http'       => '0',
        // Source 3CX (API de configuration XAPI, version 20 et suivantes) : adresse, client d'API,
        // clé d'API chiffrée, HTTP non chiffré refusé sauf choix explicite.
        'threecx_url'           => '',
        'threecx_client_id'     => '',
        'threecx_client_secret' => '',
        'threecx_allow_http'    => '0',
        // Source Yeastar série P (API REST) : édition, adresse, Client ID, Client Secret chiffré, HTTP non
        // chiffré refusé sauf choix explicite (toujours refusé en édition cloud).
        'yeastar_edition'       => YeastarClient::EDITION_APPLIANCE,
        'yeastar_url'           => '',
        'yeastar_client_id'     => '',
        'yeastar_client_secret' => '',
        'yeastar_allow_http'    => '0',
        // Source Cisco CUCM (AXL et RisPort70, HTTPS seulement) : adresse, compte, mot de passe chiffré,
        // version du schéma AXL.
        'cucm_url'              => '',
        'cucm_username'         => '',
        'cucm_password'         => '',
        'cucm_version'          => CucmClient::DEFAULT_VERSION,
        // Trunks et numéros publics (#55), par source : lecture désactivée par défaut. Puis les types de
        // ligne créés au premier import, qui peuvent être renommés dans GLPI.
        'freepbx_lines'         => '0', 'wazo_lines' => '0', 'threecx_lines' => '0',
        'yeastar_lines'         => '0',
        'linetype_trunk'        => '0', 'linetype_did' => '0',
        // Import planifié (#50), par source : créer les postes inconnus, entité des nouveaux postes,
        // notification ; puis deux états tenus par la tâche (premier échec, liste à confirmer).
        // L'activation et la fréquence sont celles de l'action automatique de GLPI.
        'freepbx_auto_create'  => '0', 'freepbx_auto_entity'  => '0', 'freepbx_auto_notify'  => '0',
        'asterisk_auto_create' => '0', 'asterisk_auto_entity' => '0', 'asterisk_auto_notify' => '0',
        'wazo_auto_create'     => '0', 'wazo_auto_entity'     => '0', 'wazo_auto_notify'     => '0',
        'threecx_auto_create'  => '0', 'threecx_auto_entity'  => '0', 'threecx_auto_notify'  => '0',
        'yeastar_auto_create'  => '0', 'yeastar_auto_entity'  => '0', 'yeastar_auto_notify'  => '0',
        'cucm_auto_create'     => '0', 'cucm_auto_entity'     => '0', 'cucm_auto_notify'     => '0',
        'freepbx_auto_failing_since'  => '', 'freepbx_auto_pending_hash'  => '',
        'asterisk_auto_failing_since' => '', 'asterisk_auto_pending_hash' => '',
        'wazo_auto_failing_since'     => '', 'wazo_auto_pending_hash'     => '',
        'threecx_auto_failing_since'  => '', 'threecx_auto_pending_hash'  => '',
        'yeastar_auto_failing_since'  => '', 'yeastar_auto_pending_hash'  => '',
        'cucm_auto_failing_since'     => '', 'cucm_auto_pending_hash'     => '',
    ];

    /**
     * Réglages chiffrés par la clé de GLPI (GLPIKey), déclarés par le crochet secured_configs, avec
     * la case « oublier » de chacun.
     */
    public const SECURED = [
        'freepbx_client_secret', 'asterisk_secret', 'wazo_password', 'threecx_client_secret', 'yeastar_client_secret',
        'cucm_password',
    ];

    /** @var array<string, string> secret => case « oublier » et indicateur de présence */
    private const SECRET_FIELDS = [
        'freepbx_client_secret' => 'freepbx',
        'asterisk_secret'       => 'asterisk',
        'wazo_password'         => 'wazo',
        'threecx_client_secret' => 'threecx',
        'yeastar_client_secret' => 'yeastar',
        'cucm_password'         => 'cucm',
    ];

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
        foreach (self::SECRET_FIELDS as $field => $prefix) {
            $values[$prefix . '_has_secret'] = $values[$field] !== '' ? '1' : '0';
            unset($values[$field]);
        }

        return $values;
    }

    /**
     * Enregistre les réglages. Secrets : un champ vide garde le secret enregistré ; la case
     * « oublier » l'efface. Un secret reste lié à son serveur : autre adresse sans nouvelle saisie,
     * la connexion de cette source n'est pas modifiée ; adresse vidée, le secret est effacé. Adresse
     * illisible (unreadable()) : la connexion enregistrée est gardée, secret compris.
     *
     * @param array<string, mixed> $input
     * @return list<string> sources (IpbxSource::ALL) dont le secret doit être saisi de nouveau
     */
    public static function save(array $input): array
    {
        $values = [
            'absent_days'        => (string) self::absentDays($input['absent_days'] ?? null),
            'native_details'     => empty($input['native_details']) ? '0' : '1',
            'version_check'      => empty($input['version_check']) ? '0' : '1',
            'freepbx_url'        => self::url($input['freepbx_url'] ?? ''),
            'freepbx_client_id'  => mb_substr(trim((string) ($input['freepbx_client_id'] ?? '')), 0, 255),
            'freepbx_allow_http' => empty($input['freepbx_allow_http']) ? '0' : '1',
            'asterisk_host'      => self::host($input['asterisk_host'] ?? ''),
            'asterisk_port'      => (string) self::port($input['asterisk_port'] ?? null),
            'asterisk_username'  => self::singleLine($input['asterisk_username'] ?? ''),
            'asterisk_tls'       => empty($input['asterisk_tls']) ? '0' : '1',
            'wazo_url'           => self::url($input['wazo_url'] ?? ''),
            'wazo_username'      => self::singleLine($input['wazo_username'] ?? ''),
            'wazo_tenant'        => self::tenant($input['wazo_tenant'] ?? ''),
            'wazo_allow_http'    => empty($input['wazo_allow_http']) ? '0' : '1',
            // Adresse copiée avec le chemin de l'API (« .../xapi/v1 ») : ramenée à celle de 3CX.
            'threecx_url'        => self::url(
                preg_replace('#/xapi(?:/v1)?/*$#i', '', trim((string) ($input['threecx_url'] ?? '')))
            ),
            'threecx_client_id'  => self::singleLine($input['threecx_client_id'] ?? ''),
            'threecx_allow_http' => empty($input['threecx_allow_http']) ? '0' : '1',
            'yeastar_edition'    => in_array($input['yeastar_edition'] ?? '', YeastarClient::EDITIONS, true)
                ? $input['yeastar_edition'] : YeastarClient::EDITION_APPLIANCE,
            // Adresse copiée avec le chemin de l'API (« .../openapi/v1.0 ») : ramenée à celle de l'IPBX.
            'yeastar_url'        => self::url(
                preg_replace('#/openapi(?:/v[0-9.]+)?/*$#i', '', trim((string) ($input['yeastar_url'] ?? '')))
            ),
            'yeastar_client_id'  => self::singleLine($input['yeastar_client_id'] ?? ''),
            'yeastar_allow_http' => empty($input['yeastar_allow_http']) ? '0' : '1',
            'cucm_url'           => self::cucmUrl($input['cucm_url'] ?? ''),
            'cucm_username'      => self::singleLine($input['cucm_username'] ?? ''),
            'cucm_version'       => in_array($input['cucm_version'] ?? '', CucmClient::VERSIONS, true)
                ? $input['cucm_version'] : CucmClient::DEFAULT_VERSION,
        ];
        // Champs absents du formulaire : valeur enregistrée conservée.
        if (isset($input['remote_ranges'])) {
            $values['remote_ranges'] = implode("\n", self::ranges($input['remote_ranges'])['ranges']);
        }
        if (isset($input['public_notify'])) {
            $values['public_notify'] = empty($input['public_notify']) ? '0' : '1';
        }
        foreach (LineSource::ALL as $source) {
            $field = IpbxSource::prefix($source) . '_lines';
            if (isset($input[$field])) {
                $values[$field] = empty($input[$field]) ? '0' : '1';
            }
        }
        $values += self::networkPhones($input);
        foreach (self::SECRET_FIELDS as $prefix) {
            $values[$prefix . '_auto_create'] = empty($input[$prefix . '_auto_create']) ? '0' : '1';
            $values[$prefix . '_auto_notify'] = empty($input[$prefix . '_auto_notify']) ? '0' : '1';
            // Entité absente ou refusée : celle enregistrée est conservée.
            $entity = $input[$prefix . '_auto_entity'] ?? null;
            if (is_numeric($entity) && (int) $entity >= 0 && \Session::haveAccessToEntity((int) $entity)) {
                $values[$prefix . '_auto_entity'] = (string) (int) $entity;
            }
        }
        $secrets = [];
        $refused = [];
        $current = self::load();
        $unreadable = self::unreadable($input);
        foreach (IpbxSource::ALL as $source) {
            $prefix = IpbxSource::prefix($source);
            $field = self::secretField($source);
            if (in_array($source, $unreadable, true)) {
                $values = self::withoutConnection($values, $prefix);
                continue;
            }
            $secret = self::singleLine($input[$field] ?? '', 1024);
            $address = self::address($prefix, $values);
            if (!empty($input[$prefix . '_forget_secret']) || ($secret === '' && $address === '')) {
                $secrets[$field] = '';
            } elseif ($secret !== '') {
                $secrets[$field] = self::encrypted($field, $secret);
            } elseif (
                $current[$field] !== '' && !SecretBinding::sameServer(self::address($prefix, $current), $address)
            ) {
                $refused[] = $source;
                $values = self::withoutConnection($values, $prefix);
            }
        }
        // Secrets écrits avant les adresses.
        \Config::setConfigurationValues(self::CONTEXT, $secrets + $values);

        return $refused;
    }

    /**
     * Réglages sans ceux de la connexion d'une source : ceux enregistrés restent en place.
     *
     * @param array<string, string> $values
     * @return array<string, string>
     */
    private static function withoutConnection(array $values, string $prefix): array
    {
        return array_filter(
            $values,
            static fn (string $key): bool => !str_starts_with($key, $prefix . '_')
                || str_starts_with($key, $prefix . '_auto_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** Champ du secret d'une source (IpbxSource::ALL). */
    public static function secretField(string $source): string
    {
        return (string) array_search(IpbxSource::prefix($source), self::SECRET_FIELDS, true);
    }

    /**
     * Réglages des téléphones repérés dans l'inventaire réseau, pour les champs présents seulement.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function networkPhones(array $input): array
    {
        $values = [];
        if (is_array($input['phone_makers'] ?? null)) {
            $keys = array_column(PhoneMakers::registry()['makers'], 'key');
            $values['phone_makers_off'] = implode(',', array_diff($keys, $input['phone_makers']));
        }
        if (is_string($input['phone_prefixes'] ?? null)) {
            $values['phone_prefixes'] = PhoneMakers::customText(PhoneMakers::custom($input['phone_prefixes'])['prefixes']);
        }
        if (isset($input['unmanaged_entities'])) {
            // Liste vidée : GLPI envoie une chaîne vide à la place de la liste. Une entité enregistrée
            // que la personne ne voit pas est conservée.
            $kept = array_filter(
                self::items(self::load()['unmanaged_entities']),
                static fn (string $id): bool => !\Session::haveAccessToEntity((int) $id)
            );
            $chosen = array_filter(
                is_array($input['unmanaged_entities']) ? $input['unmanaged_entities'] : [],
                static fn (mixed $id): bool => is_numeric($id) && (int) $id >= 0 && \Session::haveAccessToEntity((int) $id)
            );
            $entities = array_unique(array_map('intval', array_merge($kept, $chosen)));
            sort($entities);
            $values['unmanaged_entities'] = implode(',', $entities);
        }

        return $values;
    }

    /**
     * Champs de connexion remplis mais illisibles (« pbx.example.org » sans https://, par exemple) :
     * save() garde alors la connexion enregistrée de la source, et la page dit quoi corriger.
     *
     * @param array<string, mixed> $input
     * @return array<string, string> champ => source (IpbxSource::ALL)
     */
    public static function unreadable(array $input): array
    {
        $fields = [];
        foreach (IpbxSource::ALL as $source) {
            $prefix = IpbxSource::prefix($source);
            $field = $prefix . ($source === PhoneImporter::SOURCE_ASTERISK ? '_host' : '_url');
            $value = trim((string) ($input[$field] ?? ''));
            if ($value !== '' && ($source === PhoneImporter::SOURCE_ASTERISK ? self::host($value) : self::url($value)) === '') {
                $fields[$field] = $source;
            }
        }
        $tenant = trim((string) ($input['wazo_tenant'] ?? ''));
        if ($tenant !== '' && self::tenant($tenant) === '') {
            $fields['wazo_tenant'] = PhoneImporter::SOURCE_WAZO;
        }

        return $fields;
    }

    /** Onglet de la page de configuration : « general », ou le préfixe d'une source. */
    public static function tab(mixed $requested): string
    {
        return in_array($requested, self::SECRET_FIELDS, true) ? (string) $requested : self::TAB_GENERAL;
    }

    /** @return list<string> éléments d'un réglage séparés par des virgules */
    public static function items(string $value): array
    {
        return array_values(array_filter(explode(',', $value), static fn (string $item): bool => $item !== ''));
    }

    /**
     * Adresse du serveur d'une source, comparable par SecretBinding ; '' si elle n'est pas réglée.
     *
     * @param array<string, string> $values
     */
    private static function address(string $prefix, array $values): string
    {
        if ($prefix !== PhoneImporter::SOURCE_ASTERISK) {
            return $values[$prefix . '_url'];
        }
        $host = $values['asterisk_host'];
        if ($host === '') {
            return '';
        }

        return ($values['asterisk_tls'] === '1' ? 'https' : 'http') . '://'
            . (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $values['asterisk_port'];
    }

    /**
     * État de l'import planifié d'une source (« failing_since », « pending_hash »).
     *
     * @param array<string, string> $state
     */
    public static function setState(string $source, array $state): void
    {
        $values = [];
        foreach ($state as $key => $value) {
            $values[IpbxSource::prefix($source) . '_auto_' . $key] = $value;
        }
        \Config::setConfigurationValues(self::CONTEXT, $values);
    }

    /** Type de ligne créé par le plugin pour les trunks ou les numéros publics. */
    public static function setLineType(string $kind, int $id): void
    {
        \Config::setConfigurationValues(self::CONTEXT, ['linetype_' . $kind => (string) $id]);
    }

    /** Secret du client FreePBX en clair, pour l'appel à l'API seulement ; vide s'il manque. */
    public static function freepbxSecret(): string
    {
        return self::secret('freepbx_client_secret');
    }

    /** Secret du compte AMI en clair, pour la connexion seulement ; vide s'il manque. */
    public static function asteriskSecret(): string
    {
        return self::secret('asterisk_secret');
    }

    /** Mot de passe du compte Wazo en clair, pour la demande de jeton seulement ; vide s'il manque. */
    public static function wazoPassword(): string
    {
        return self::secret('wazo_password');
    }

    /** Clé d'API du client 3CX en clair, pour la demande de jeton seulement ; vide si elle manque. */
    public static function threecxSecret(): string
    {
        return self::secret('threecx_client_secret');
    }

    /** Client Secret de l'API de Yeastar en clair, pour la demande de jeton seulement ; vide s'il manque. */
    public static function yeastarSecret(): string
    {
        return self::secret('yeastar_client_secret');
    }

    /** Mot de passe du compte CUCM en clair, pour les appels seulement ; vide s'il manque. */
    public static function cucmPassword(): string
    {
        return self::secret('cucm_password');
    }

    /** Adresse de CUCM : sans le chemin d'AXL, avec le port 8443 si aucun n'est saisi. */
    public static function cucmUrl(mixed $value): string
    {
        $url = self::url(preg_replace('#/axl/*$#i', '', trim((string) $value)));
        $parts = parse_url($url);

        return $url === '' || !is_array($parts) || isset($parts['port']) || isset($parts['path'])
            ? $url
            : $url . ':' . CucmClient::DEFAULT_PORT;
    }

    /**
     * Plages saisies (« adresse/longueur » ou adresse seule), séparées par des retours à la ligne, des
     * espaces, des virgules ou des points-virgules ; 100 au plus. Une plage illisible, ou de longueur
     * nulle, est refusée.
     *
     * @return array{ranges: list<string>, refused: int}
     */
    public static function ranges(mixed $value): array
    {
        $entries = preg_split('/[\s,;]+/', is_scalar($value) ? (string) $value : '', -1, PREG_SPLIT_NO_EMPTY);
        $entries = array_values(array_unique($entries === false ? [] : $entries));
        $valid = array_values(array_filter(
            $entries,
            static fn (string $entry): bool => NetworkAddress::cidr($entry) !== null
        ));
        $valid = array_slice($valid, 0, 100);

        return ['ranges' => $valid, 'refused' => count($entries) - count($valid)];
    }

    /** UUID de tenant de Wazo en minuscules ; vide s'il est absent ou invalide. */
    public static function tenant(mixed $value): string
    {
        $tenant = strtolower(trim((string) $value));

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $tenant) === 1 ? $tenant : '';
    }

    /**
     * Nom d'hôte ou adresse IP de l'IPBX (IPv6 sans crochets) ; vide s'il est invalide.
     */
    public static function host(mixed $value): string
    {
        $host = trim(trim((string) $value), '[]');
        if ($host === '' || strlen($host) > 253) {
            return '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false ? strtolower($host) : '';
    }

    /** Port TCP borné entre 1 et 65535 ; 5038 (port AMI par défaut) sinon. */
    public static function port(mixed $value): int
    {
        $port = is_numeric($value) ? (int) $value : 0;

        return $port >= 1 && $port <= 65535 ? $port : (int) self::DEFAULTS['asterisk_port'];
    }

    /**
     * Texte sur une seule ligne : un retour à la ligne permettrait d'ajouter des champs à un
     * message AMI. Tronqué à $max caractères.
     */
    private static function singleLine(mixed $value, int $max = 255): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $value)), 0, $max);
    }

    private static function secret(string $field): string
    {
        $stored = self::load()[$field];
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
    private static function encrypted(string $field, string $secret): string
    {
        $key = new \GLPIKey();

        if ($key->isConfigSecured(self::CONTEXT, $field)) {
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
