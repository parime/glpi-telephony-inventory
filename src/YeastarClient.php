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
 * Lecture d'un IPBX Yeastar série P (boîtier, édition logicielle ou cloud) par son API REST, en lecture
 * seule. Tout vient de la documentation officielle de Yeastar, lue pour les trois éditions
 * (https://help.yeastar.com/en/p-series-appliance-edition/, p-series-software-edition/ et
 * p-series-cloud-edition/, dossier developer-guide/) :
 * - forme des requêtes : {base_url}/openapi/v1.0/{point d'accès}?access_token=..., chemin identique dans
 *   les trois éditions ; en-tête User-Agent obligatoire, exemple « OpenAPI » (request-structure.html).
 *   Boîtier et logiciel : HTTPS 8088 et HTTP 80 par défaut ; cloud : HTTPS 443 seulement
 *   (api-request-overview.html) ;
 * - jeton : POST get_token, corps JSON {username: Client ID, password: Client Secret}, réponse {errcode,
 *   errmsg, access_token, refresh_token...}. Huit jetons valides au plus par application, valables 30
 *   minutes (get-access-token.html) : le jeton est rendu après chaque lecture, même en échec, par
 *   GET del_token (revoke-access-token.html). C'est le seul état modifié sur l'IPBX ;
 * - extensions : GET extension/list, numéro, nom, adresse e-mail et état du terminal SIP avec son adresse
 *   IP (query-extension-list.html) ;
 * - téléphones de la liste de provisionnement automatique : GET phone/search, adresse MAC, fabricant,
 *   modèle, firmware, adresse IP privée (postes provisionnés par PnP ; toujours vide en édition cloud) et
 *   extension (search-specific-ip-phones.html) ;
 * - trunks : GET trunk/list (query-trunk-list.html) ; routes entrantes : GET inbound_route/list
 *   (query-inbound-route-list.html), puis inbound_route/query?ids=... pour les numéros publics et les
 *   trunks de chaque route (query-information-of-multiple-inbound-routes.html) ;
 * - codes d'échec (errcode) : error-code-and-error-message.html.
 *
 * L'API ne donne pas le User-Agent des postes. Le détail d'un trunk (trunk/get) contient son mot de
 * passe : il n'est jamais demandé. Seuls les champs utiles sont gardés, jamais le code RPS d'un téléphone
 * ni le compte d'un trunk. Le jeton voyage dans l'adresse : aucune exception du client HTTP, qui cite
 * l'adresse, n'est reprise dans YeastarError.
 */
final class YeastarClient extends RestClient
{
    public const API_PATH = '/openapi/v1.0';
    /** Valeur de l'exemple de la documentation : rien sur l'organisation ni sur GLPI. */
    public const USER_AGENT = 'OpenAPI';

    public const EDITION_APPLIANCE = 'appliance';
    public const EDITION_SOFTWARE = 'software';
    public const EDITION_CLOUD = 'cloud';
    public const EDITIONS = [self::EDITION_APPLIANCE, self::EDITION_SOFTWARE, self::EDITION_CLOUD];

    /** Éléments demandés par page (la documentation ne donne pas de maximum). */
    public const PAGE_SIZE = 100;
    /** Routes entrantes détaillées par requête. */
    public const ROUTES_PER_REQUEST = 50;

    public const ERROR_NOT_CONFIGURED = 'yeastar_not_configured';
    public const ERROR_HTTP_REFUSED = 'yeastar_http_refused';
    public const ERROR_URL_NOT_ALLOWED = 'yeastar_url_not_allowed';
    public const ERROR_PRIVATE_NETWORK = 'yeastar_private_network';
    public const ERROR_UNREACHABLE = 'yeastar_unreachable';
    public const ERROR_AUTH = 'yeastar_auth';
    public const ERROR_IP = 'yeastar_ip';
    public const ERROR_DISABLED = 'yeastar_disabled';
    public const ERROR_PERMISSION = 'yeastar_permission';
    public const ERROR_INTERFACE = 'yeastar_interface';
    public const ERROR_RESPONSE = 'yeastar_response';

    /** @var array<int, string> errcode documenté => fin du code d'échec */
    private const ERRCODES = [
        10001 => 'interface',
        10004 => 'permission',
        10005 => 'permission',
        10009 => 'permission',
        70004 => 'ip',
        70087 => 'ip',
        70123 => 'disabled',
        70656 => 'disabled',
        80010 => 'permission',
    ];

    /** Champs gardés pour chaque élément lu. */
    private const EXTENSION_FIELDS = ['id', 'number', 'caller_id_name', 'email_addr'];
    private const PHONE_FIELDS = [
        'id', 'mac', 'vendor', 'model', 'ip', 'firmware', 'assigned_ext_status', 'assigned_ext_num',
        'assigned_ext_name', 'assigned_list',
    ];
    private const TRUNK_FIELDS = ['id', 'status', 'name', 'host_port'];
    /** « desination » est l'orthographe de la documentation. */
    private const ROUTE_FIELDS = [
        'id', 'name', 'default_destination', 'default_desination_value', 'time_condition', 'time_condition_value',
        'business_hours_destination', 'business_hours_destination_value',
    ];
    private const DETAIL_FIELDS = [
        'did_option', 'did_pattern_list', 'did_pattern_to_ext', 'did_to_ext_start', 'did_to_ext_end',
        'did_pattern_to_ext_list', 'cid_option', 'cid_pattern_list', 'cid_to_phonebook', 'trunk_list',
    ];

    /**
     * @param \Closure|null $transport (méthode, adresse, corps, en-têtes) vers {status, body} ;
     *                                 null : Compat\Http
     */
    public function __construct(
        string $url,
        private readonly string $clientId,
        private readonly string $clientSecret,
        string $edition,
        bool $allowHttp,
        ?\Closure $transport = null,
    ) {
        // L'édition cloud ne répond qu'en HTTPS : HTTP y est toujours refusé.
        parent::__construct($url, $allowHttp && $edition !== self::EDITION_CLOUD, $transport);
    }

    /** Client construit sur les réglages du plugin (secret déchiffré pour l'appel seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(
            $values['yeastar_url'],
            $values['yeastar_client_id'],
            Config::yeastarSecret(),
            $values['yeastar_edition'],
            $values['yeastar_allow_http'] === '1'
        );
    }

    /** $previous n'est pas gardé : son message peut citer l'adresse, donc le jeton. */
    protected function error(string $code, string $message = '', ?\Throwable $previous = null): IpbxError
    {
        return new YeastarError('yeastar_' . $code, $message);
    }

    /**
     * Téléphones provisionnés et extensions. « phones_listed » est faux si l'IPBX ne connaît pas la
     * requête phone/search (firmware ancien) : seules les extensions sont alors lues.
     *
     * @return array{phones: list<array<string, mixed>>, phones_listed: bool, extensions: list<array<string, mixed>>}
     * @throws YeastarError
     */
    public function inventory(): array
    {
        return $this->withToken(function (string $token): array {
            $read = ['phones' => [], 'phones_listed' => true, 'extensions' => $this->extensions($token)];
            try {
                $read['phones'] = $this->items($token, 'phone/search', self::PHONE_FIELDS);
            } catch (YeastarError $e) {
                if ($e->reason !== self::ERROR_INTERFACE) {
                    throw $e;
                }
                $read['phones_listed'] = false;
            }

            return $read;
        });
    }

    /**
     * Trunks, routes entrantes et extensions (#55).
     *
     * @return array{trunks: list<array<string, mixed>>, routes: list<array<string, mixed>>, extensions: list<array<string, mixed>>}
     * @throws YeastarError
     */
    public function lines(): array
    {
        return $this->withToken(fn (string $token): array => [
            'trunks'     => $this->items($token, 'trunk/list', self::TRUNK_FIELDS, ['sort_by' => 'id', 'order_by' => 'asc']),
            'routes'     => $this->routes($token),
            'extensions' => $this->extensions($token),
        ]);
    }

    /**
     * Extensions, avec les seuls terminaux SIP de leur état en ligne (pas les clients Linkus).
     *
     * @return list<array<string, mixed>>
     * @throws YeastarError
     */
    private function extensions(string $token): array
    {
        return array_map(static function (array $extension): array {
            $status = $extension['online_status'] ?? null;
            $sip = is_array($status) ? ($status['sip_phone'] ?? null) : null;
            unset($extension['online_status']);

            return $extension + ['sip' => is_array($sip) && is_array($sip['status_list'] ?? null) ? $sip['status_list'] : []];
        }, $this->items(
            $token,
            'extension/list',
            [...self::EXTENSION_FIELDS, 'online_status'],
            ['sort_by' => 'number', 'order_by' => 'asc']
        ));
    }

    /**
     * Routes entrantes dans leur ordre de priorité, avec leurs numéros et leurs trunks.
     *
     * @return list<array<string, mixed>>
     * @throws YeastarError
     */
    private function routes(string $token): array
    {
        $routes = $this->items($token, 'inbound_route/list', self::ROUTE_FIELDS, ['sort_by' => 'pos', 'order_by' => 'asc']);
        $ids = array_filter(array_column($routes, 'id'), is_int(...));
        $details = [];
        foreach (array_chunk($ids, self::ROUTES_PER_REQUEST) as $chunk) {
            $json = $this->call($token, 'inbound_route/query', ['ids' => implode(',', $chunk)]);
            foreach (is_array($json['data'] ?? null) ? $json['data'] : [] as $detail) {
                if (is_array($detail) && is_int($detail['id'] ?? null)) {
                    $details[$detail['id']] = array_intersect_key($detail, array_flip(self::DETAIL_FIELDS));
                }
            }
        }

        return array_map(
            static fn (array $route): array => $route + (is_int($route['id'] ?? null) ? $details[$route['id']] ?? [] : []),
            $routes
        );
    }

    /**
     * Demande un jeton, exécute la lecture, puis rend le jeton, que la lecture ait réussi ou non.
     *
     * @template T
     * @param \Closure(string): T $read
     * @return T
     * @throws YeastarError
     */
    private function withToken(\Closure $read): mixed
    {
        $this->checkSettings($this->clientId, $this->clientSecret);
        $token = $this->token();
        try {
            return $read($token);
        } finally {
            try {
                $this->call($token, 'del_token');
            } catch (YeastarError) {
                // Jeton non rendu : il expire seul après 30 minutes, la lecture reste valable.
            }
        }
    }

    /** @throws YeastarError */
    private function token(): string
    {
        $json = $this->decode($this->send('POST', $this->url . self::API_PATH . '/get_token', (string) json_encode([
            'username' => $this->clientId,
            'password' => $this->clientSecret,
        ]), ['Content-Type' => 'application/json'] + self::headers()), 'get_token');
        // Aucun errcode n'est documenté pour des identifiants refusés ni pour un neuvième jeton.
        $this->checkErrcode($json, 'get_token', 'auth');
        $token = $json['access_token'] ?? null;
        if (!is_string($token) || preg_match('/^[\x21-\x7E]{1,1024}$/D', $token) !== 1) {
            throw $this->error(self::RESPONSE, 'get_token');
        }

        return $token;
    }

    /**
     * Tous les éléments d'une liste, page après page, réduits aux champs utiles.
     *
     * @param list<string> $fields
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     * @throws YeastarError
     */
    private function items(string $token, string $endpoint, array $fields, array $query = []): array
    {
        $keep = array_flip($fields);
        $items = [];
        $read = 0;
        $page = 0;
        do {
            $json = $this->call($token, $endpoint, ['page' => (string) ++$page, 'page_size' => (string) self::PAGE_SIZE] + $query);
            $total = $json['total_number'] ?? null;
            $data = $json['data'] ?? [];
            if (!is_int($total) || !is_array($data) || !array_is_list($data) || ($data === [] && $read < $total)) {
                throw $this->error(self::RESPONSE, $endpoint);
            }
            foreach ($data as $item) {
                if (is_array($item)) {
                    $items[] = array_intersect_key($item, $keep);
                }
            }
            $read += count($data);
        } while ($read < $total && $read < self::MAX_ITEMS);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     * @throws YeastarError
     */
    private function call(string $token, string $endpoint, array $query = []): array
    {
        $target = $this->url . self::API_PATH . '/' . $endpoint . '?' . http_build_query($query + ['access_token' => $token]);
        $json = $this->decode($this->send('GET', $target, null, self::headers()), $endpoint);
        $this->checkErrcode($json, $endpoint, self::RESPONSE);

        return $json;
    }

    /**
     * @param array<string, mixed> $json
     * @throws YeastarError
     */
    private function checkErrcode(array $json, string $endpoint, string $default): void
    {
        $errcode = $json['errcode'] ?? null;
        if (!is_int($errcode)) {
            throw $this->error(self::RESPONSE, $endpoint);
        }
        if ($errcode !== 0) {
            throw $this->error(self::ERRCODES[$errcode] ?? $default, $endpoint . ' errcode ' . $errcode);
        }
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'];
    }
}
