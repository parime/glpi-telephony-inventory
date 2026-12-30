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
 * Lecture des appareils, lignes et utilisateurs de Wazo Platform par son API REST, en lecture seule :
 * - jeton wazo-auth : POST /api/auth/0.1/token, utilisateur et mot de passe en authentification
 *   basique, corps {"expiration": n}, réponse {"data": {"token": ...}} ; un échec donne 401 :
 *   https://github.com/wazo-platform/wazo-auth/blob/master/wazo_auth/plugins/http/tokens/api.yml
 * - wazo-confd : GET /api/confd/1.1/devices, /lines et /users?view=directory, en-tête
 *   X-Auth-Token (et Wazo-Tenant si un tenant est choisi), pages limit/offset, réponse
 *   {"items": [...], "total": n} ; ACL confd.devices.read, confd.lines.read et confd.users.read :
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/device/api.yml ;
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/line/api.yml ;
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/user/api.yml
 * - refus de wazo-confd : 401, details.reason « missing_permission_or_invalid_tenant » pour une
 *   ACL manquante ou un tenant hors de portée :
 *   https://github.com/wazo-platform/xivo-lib-python/blob/master/xivo/http_exceptions.py
 *
 * - trunks et numéros publics (#55) : GET /api/confd/1.1/trunks, /incalls et /extensions, ACL
 *   confd.trunks.read, confd.incalls.read et confd.extensions.read :
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/trunk/api.yml ;
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/incall/api.yml ;
 *   https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/extension/api.yml ;
 *   état d'enregistrement des trunks : GET /api/calld/1.0/trunks, ACL calld.trunks.read (facultative) :
 *   https://github.com/wazo-platform/wazo-calld/blob/master/wazo_calld/plugins/endpoints/api.yml
 *
 * Jamais d'autre requête : ni écriture, ni les GET /devices/{id}/synchronize et /autoprov, qui
 * modifient l'appareil. Le jeton, demandé pour 5 minutes, n'est pas révoqué (ce serait une
 * écriture). Appels par Compat\Http (client de GLPI, sans redirection) ; un transport de
 * remplacement sert aux tests unitaires.
 */
final class WazoClient extends RestClient
{
    public const TOKEN_PATH = '/api/auth/0.1/token';
    public const CONFD_PATH = '/api/confd/1.1';
    public const CALLD_PATH = '/api/calld/1.0';
    /** Durée de vie demandée pour le jeton, en secondes : le temps d'une lecture. */
    public const TOKEN_EXPIRATION = 300;
    /** Éléments demandés par page. */
    public const PAGE_SIZE = 500;

    public const ERROR_NOT_CONFIGURED = 'wazo_not_configured';
    public const ERROR_HTTP_REFUSED = 'wazo_http_refused';
    public const ERROR_URL_NOT_ALLOWED = 'wazo_url_not_allowed';
    public const ERROR_PRIVATE_NETWORK = 'wazo_private_network';
    public const ERROR_UNREACHABLE = 'wazo_unreachable';
    public const ERROR_AUTH = 'wazo_auth';
    public const ERROR_PERMISSION = 'wazo_permission';
    public const ERROR_RESPONSE = 'wazo_response';

    /**
     * @param \Closure|null $transport (méthode, adresse, corps, en-têtes) vers {status, body} ;
     *                                 null : Compat\Http
     */
    public function __construct(
        string $url,
        private readonly string $username,
        private readonly string $password,
        private readonly string $tenant,
        bool $allowHttp,
        ?\Closure $transport = null,
    ) {
        parent::__construct($url, $allowHttp, $transport);
    }

    protected function error(string $code, string $message = '', ?\Throwable $previous = null): IpbxError
    {
        return new WazoError('wazo_' . $code, $message, $previous);
    }

    /** Client construit sur les réglages du plugin (mot de passe déchiffré pour l'appel seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(
            $values['wazo_url'],
            $values['wazo_username'],
            Config::wazoPassword(),
            $values['wazo_tenant'],
            $values['wazo_allow_http'] === '1'
        );
    }

    /**
     * Appareils, lignes et utilisateurs (vue « directory ») de Wazo, tels que wazo-confd les renvoie.
     *
     * @return array{devices: list<array<string, mixed>>, lines: list<array<string, mixed>>, users: list<array<string, mixed>>}
     * @throws WazoError
     */
    public function inventory(): array
    {
        $token = $this->open();

        return [
            'devices' => $this->items($token, 'devices', []),
            'lines'   => $this->items($token, 'lines', []),
            'users'   => $this->items($token, 'users', ['view' => 'directory']),
        ];
    }

    /**
     * Trunks, appels entrants, extensions et utilisateurs de Wazo (#55). Un compte sans le droit
     * calld.trunks.read lit tout de même les trunks, sans leur état d'enregistrement.
     *
     * @return array{
     *     trunks: list<array<string, mixed>>, states: list<array<string, mixed>>,
     *     incalls: list<array<string, mixed>>, extensions: list<array<string, mixed>>,
     *     users: list<array<string, mixed>>
     * }
     * @throws WazoError
     */
    public function lines(): array
    {
        $token = $this->open();
        $read = [
            // Seuls les champs utiles sont gardés : jamais les options d'authentification du trunk.
            'trunks'     => array_map(self::trunk(...), $this->items($token, 'trunks', [])),
            'incalls'    => $this->items($token, 'incalls', []),
            'extensions' => $this->items($token, 'extensions', []),
            'users'      => $this->items($token, 'users', ['view' => 'directory']),
        ];
        try {
            $read['states'] = $this->items($token, 'trunks', [], self::CALLD_PATH);
        } catch (WazoError) {
            $read['states'] = [];
        }

        return $read;
    }

    /**
     * Identifiant, nom et adresse du serveur d'un trunk. L'adresse vient de l'option client_uri de la
     * section d'enregistrement (« sip:compte@hôte:port ») : le compte n'est pas gardé.
     *
     * @param array<string, mixed> $trunk
     * @return array{id: mixed, name: string, host: string}
     */
    private static function trunk(array $trunk): array
    {
        $sip = is_array($trunk['endpoint_sip'] ?? null) ? $trunk['endpoint_sip'] : [];
        $names = [
            $sip['label'] ?? '', $sip['name'] ?? '', $trunk['endpoint_iax']['name'] ?? '',
            $trunk['endpoint_custom']['interface'] ?? '',
        ];
        $names = array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && trim($name) !== ''));
        $host = '';
        foreach (is_array($sip['registration_section_options'] ?? null) ? $sip['registration_section_options'] : [] as $option) {
            if (
                is_array($option) && ($option[0] ?? '') === 'client_uri' && is_string($option[1] ?? null)
                && preg_match('/^sips?:(?:[^@]*@)?(\[[0-9a-f:.]+\]|[0-9a-z._-]+)(?::[0-9]+)?(?:;.*)?$/i', $option[1], $match) === 1
            ) {
                $host = strtolower($match[1]);
            }
        }

        return ['id' => $trunk['id'] ?? null, 'name' => $names[0] ?? '', 'host' => $host];
    }

    /**
     * Vérifie les réglages, puis demande un jeton.
     *
     * @throws WazoError
     */
    private function open(): string
    {
        $this->checkSettings($this->username, $this->password);

        return $this->token();
    }

    /** @throws WazoError */
    private function token(): string
    {
        $response = $this->send('POST', $this->url . self::TOKEN_PATH, (string) json_encode([
            'expiration' => self::TOKEN_EXPIRATION,
        ]), [
            'Authorization' => 'Basic ' . base64_encode($this->username . ':' . $this->password),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ]);
        if ($response['status'] === 401) {
            throw new WazoError(self::ERROR_AUTH, 'HTTP 401');
        }
        $token = $this->decode($response, 'token')['data']['token'] ?? null;
        if (!is_string($token) || $token === '' || preg_match('/^[\x21-\x7E]{1,255}$/', $token) !== 1) {
            throw new WazoError(self::ERROR_RESPONSE, 'token');
        }

        return $token;
    }

    /**
     * Tous les éléments d'une liste de wazo-confd (ou de wazo-calld), page après page.
     *
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     * @throws WazoError
     */
    private function items(string $token, string $resource, array $query, string $api = self::CONFD_PATH): array
    {
        $headers = ['X-Auth-Token' => $token, 'Accept' => 'application/json'];
        if ($this->tenant !== '') {
            $headers['Wazo-Tenant'] = $this->tenant;
        }
        $items = [];
        $offset = 0;
        do {
            $target = $this->url . $api . '/' . $resource . '?'
                . http_build_query($query + ['limit' => self::PAGE_SIZE, 'offset' => $offset]);
            $response = $this->send('GET', $target, null, $headers);
            if ($response['status'] === 401 || $response['status'] === 403) {
                throw new WazoError(self::ERROR_PERMISSION, $resource . ' HTTP ' . $response['status']);
            }
            $json = $this->decode($response, $resource);
            $page = $json['items'] ?? null;
            $total = $json['total'] ?? null;
            if (!is_array($page) || !is_int($total)) {
                throw new WazoError(self::ERROR_RESPONSE, $resource);
            }
            foreach ($page as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $offset += self::PAGE_SIZE;
        } while ($page !== [] && count($page) >= self::PAGE_SIZE && $offset < $total && $offset < self::MAX_ITEMS);

        return array_slice($items, 0, self::MAX_ITEMS);
    }
}
