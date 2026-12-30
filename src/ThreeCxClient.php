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

use GlpiPlugin\Telephonyinventory\Compat\Http;

/**
 * Lecture des postes SIP et des utilisateurs de 3CX (version 20 et suivantes) par son API de
 * configuration (XAPI), en lecture seule. Tout vient de la documentation officielle de 3CX :
 * - client d'API (Admin Console > Integrations > API, case « 3CX Configuration API Access »,
 *   département et rôle du service principal), licence 8SC ou plus, jeton :
 *   POST /connect/token, corps application/x-www-form-urlencoded client_id, client_secret,
 *   grant_type=client_credentials ; réponse {token_type: "Bearer", expires_in: 3600,
 *   access_token, refresh_token: null} ; échec 401 ; jeton envoyé en « Authorization: Bearer » :
 *   https://www.3cx.com/docs/configuration-rest-api/ ;
 *   https://www.3cx.com/docs/configuration-rest-api-endpoints/ (Endpoint: Get Token)
 * - utilisateurs : GET /xapi/v1/Users avec $top, $skip, $orderby=Number et
 *   $select=Id,FirstName,LastName,Number,EmailAddress, réponse OData {"value": [...]} :
 *   https://www.3cx.com/docs/configuration-rest-api-endpoints/ (Endpoint: Get List of Users)
 * - postes : GET /xapi/v1/SipDevices (opération ListSipDevice ; entité Pbx.SipDevice : Id,
 *   Registrar de type Pbx.PhoneRegistrar avec MAC, Vendor, Model, FirmwareVersion, IpAddress et
 *   UserAgent, propriété de navigation DN de type Pbx.Peer avec Number et Name) ; paramètres
 *   $top, $skip, $count, $orderby, $select, $expand ; réponse {"value": [...], "@odata.count": n} ;
 *   spécification OpenAPI publiée par 3CX (x-pbx-version 20.0.10.1479) et son client d'exemple :
 *   https://github.com/3cx/xapi-tutorial/blob/master/swagger.yaml ;
 *   https://github.com/3cx/xapi-tutorial/blob/master/src/phones.spec.ts ;
 *   https://github.com/3cx/xapi-tutorial/blob/master/auth.ts
 *
 * - trunks et numéros publics (#55) : GET /xapi/v1/Trunks (opération ListTrunk ; entité Pbx.Trunk :
 *   Id, Number, IsOnline, SimultaneousCalls et Gateway de type Pbx.Gateway avec Name et Host) et
 *   GET /xapi/v1/DidNumbers (entité Pbx.DidNumber : Number, TrunkId, propriété de navigation
 *   RoutingRule de type Pbx.InboundRule avec RuleName et OfficeHoursDestination de type
 *   Pbx.Destination : To, Number, Name, External), mêmes paramètres, même spécification ;
 *   https://github.com/3cx/xapi-tutorial/blob/master/src/trunks.spec.ts
 *
 * $select ne demande que les champs lus : ni PhoneWebPassword ni ProvLink (mot de passe de
 * l'interface web du poste et lien de provisionnement), ni AuthID ni AuthPassword des trunks ne quittent 3CX. Jamais d'autre requête : ni
 * écriture, ni les actions Pbx.PushFirmware, Pbx.MovePhone ou autres. Le jeton (une heure) n'est
 * pas conservé. Appels par Compat\Http (client de GLPI, sans redirection) ; un transport de
 * remplacement sert aux tests unitaires.
 */
final class ThreeCxClient
{
    public const TOKEN_PATH = '/connect/token';
    public const XAPI_PATH = '/xapi/v1';
    /** Champs lus pour chaque poste, et entité développée (propriétaire du poste). */
    public const DEVICE_QUERY = '$select=Id,Registrar&$expand=DN&$orderby=Id';
    /** Champs lus pour chaque utilisateur (ceux de l'exemple de la documentation). */
    public const USER_QUERY = '$select=Id,FirstName,LastName,Number,EmailAddress&$orderby=Number';
    /** Champs lus pour chaque trunk, et numéros publics avec leur règle entrante. */
    public const TRUNK_QUERY = '$select=Id,Number,IsOnline,SimultaneousCalls,Gateway&$orderby=Id';
    public const DID_QUERY = '$select=Number,TrunkId&$expand=RoutingRule&$orderby=Number';
    /** Éléments demandés par page : 100, la valeur de $top de l'exemple de la documentation. */
    public const PAGE_SIZE = 100;
    /** Éléments lus au plus par liste : au-delà, la lecture s'arrête (l'import en refuse plus de 5000). */
    public const MAX_ITEMS = 10000;
    /** Réponse lue au plus, par page. */
    public const MAX_BYTES = 8 * 1024 * 1024;
    /** Délai d'attente de chaque requête, en secondes. */
    public const TIMEOUT = 20;

    public const ERROR_NOT_CONFIGURED = '3cx_not_configured';
    public const ERROR_HTTP_REFUSED = '3cx_http_refused';
    public const ERROR_URL_NOT_ALLOWED = '3cx_url_not_allowed';
    public const ERROR_PRIVATE_NETWORK = '3cx_private_network';
    public const ERROR_UNREACHABLE = '3cx_unreachable';
    public const ERROR_AUTH = '3cx_auth';
    public const ERROR_PERMISSION = '3cx_permission';
    public const ERROR_RESPONSE = '3cx_response';

    /** Transport HTTP : (méthode, adresse, corps, en-têtes) vers {status, body}. */
    private \Closure $transport;

    /**
     * @param \Closure|null $transport (méthode, adresse, corps, en-têtes) vers {status, body} ;
     *                                 null : Compat\Http
     */
    public function __construct(
        private readonly string $url,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly bool $allowHttp,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport
            ?? static fn (string $method, string $target, ?string $body, array $headers): array => $method === 'POST'
                ? Http::post($target, (string) $body, $headers, self::TIMEOUT)
                : Http::get($target, $headers, self::TIMEOUT);
    }

    /** Client construit sur les réglages du plugin (secret déchiffré pour l'appel seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(
            $values['threecx_url'],
            $values['threecx_client_id'],
            Config::threecxSecret(),
            $values['threecx_allow_http'] === '1'
        );
    }

    /** Nom d'hôte de 3CX, pour le journal des imports. */
    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    /**
     * Postes SIP et utilisateurs de 3CX, tels que l'API de configuration les renvoie.
     *
     * @return array{devices: list<array<string, mixed>>, users: list<array<string, mixed>>}
     * @throws ThreeCxError
     */
    public function inventory(): array
    {
        $token = $this->open();

        return [
            'devices' => $this->items($token, 'SipDevices', self::DEVICE_QUERY),
            'users'   => $this->items($token, 'Users', self::USER_QUERY),
        ];
    }

    /**
     * Trunks, numéros publics et utilisateurs de 3CX (#55).
     *
     * @return array{trunks: list<array<string, mixed>>, dids: list<array<string, mixed>>, users: list<array<string, mixed>>}
     * @throws ThreeCxError
     */
    public function lines(): array
    {
        $token = $this->open();

        return [
            // De la passerelle, seuls le nom et l'hôte sont gardés.
            'trunks' => array_map(static function (array $trunk): array {
                $gateway = is_array($trunk['Gateway'] ?? null) ? $trunk['Gateway'] : [];

                return ['Gateway' => array_intersect_key($gateway, ['Name' => 1, 'Host' => 1])]
                    + array_intersect_key($trunk, ['Id' => 1, 'Number' => 1, 'IsOnline' => 1, 'SimultaneousCalls' => 1]);
            }, $this->items($token, 'Trunks', self::TRUNK_QUERY)),
            'dids'   => $this->items($token, 'DidNumbers', self::DID_QUERY),
            'users'  => $this->items($token, 'Users', self::USER_QUERY),
        ];
    }

    /**
     * Vérifie les réglages, puis demande un jeton.
     *
     * @throws ThreeCxError
     */
    private function open(): string
    {
        if ($this->url === '' || $this->clientId === '' || $this->clientSecret === '') {
            throw new ThreeCxError(self::ERROR_NOT_CONFIGURED);
        }
        if (strtolower((string) parse_url($this->url, PHP_URL_SCHEME)) !== 'https' && !$this->allowHttp) {
            throw new ThreeCxError(self::ERROR_HTTP_REFUSED);
        }

        return $this->token();
    }

    /** @throws ThreeCxError */
    private function token(): string
    {
        $response = $this->send('POST', $this->url . self::TOKEN_PATH, http_build_query([
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type'    => 'client_credentials',
        ]), [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept'       => 'application/json',
        ]);
        if ($response['status'] === 401) {
            throw new ThreeCxError(self::ERROR_AUTH, 'HTTP 401');
        }
        $json = $this->decode($response, 'token');
        $token = $json['access_token'] ?? null;
        $type = $json['token_type'] ?? 'Bearer';
        if (
            !is_string($token) || preg_match('/^[\x21-\x7E]{1,8192}$/', $token) !== 1
            || !is_string($type) || strcasecmp($type, 'Bearer') !== 0
        ) {
            throw new ThreeCxError(self::ERROR_RESPONSE, 'token');
        }

        return $token;
    }

    /**
     * Tous les éléments d'une collection de l'API, page après page ($top et $skip ; $count donne le
     * total, qui permet de continuer si 3CX renvoie des pages plus courtes que demandé).
     *
     * @return list<array<string, mixed>>
     * @throws ThreeCxError
     */
    private function items(string $token, string $collection, string $query): array
    {
        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        $items = [];
        $skip = 0;
        do {
            $target = $this->url . self::XAPI_PATH . '/' . $collection . '?' . $query
                . '&$count=true&$top=' . self::PAGE_SIZE . '&$skip=' . $skip;
            $response = $this->send('GET', $target, null, $headers);
            if ($response['status'] === 401 || $response['status'] === 403) {
                throw new ThreeCxError(self::ERROR_PERMISSION, $collection . ' HTTP ' . $response['status']);
            }
            $json = $this->decode($response, $collection);
            $page = $json['value'] ?? null;
            $count = $json['@odata.count'] ?? null;
            if (!is_array($page) || !array_is_list($page) || ($count !== null && !is_int($count))) {
                throw new ThreeCxError(self::ERROR_RESPONSE, $collection);
            }
            foreach ($page as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $skip += count($page);
            $more = $count !== null ? $skip < $count : count($page) >= self::PAGE_SIZE;
        } while ($page !== [] && $more && $skip < self::MAX_ITEMS);

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws ThreeCxError
     */
    private function send(string $method, string $target, ?string $body, array $headers): array
    {
        try {
            $response = ($this->transport)($method, $target, $body, $headers);
        } catch (\RuntimeException $e) {
            if ($e->getCode() === Http::ERROR_URL_NOT_ALLOWED) {
                throw new ThreeCxError(self::ERROR_URL_NOT_ALLOWED, '', $e);
            }
            if ($e->getCode() === Http::ERROR_PRIVATE_NETWORK) {
                throw new ThreeCxError(self::ERROR_PRIVATE_NETWORK, '', $e);
            }
            throw new ThreeCxError(self::ERROR_UNREACHABLE, '', $e);
        } catch (\Throwable $e) {
            throw new ThreeCxError(self::ERROR_UNREACHABLE, '', $e);
        }

        return ['status' => (int) $response['status'], 'body' => (string) $response['body']];
    }

    /**
     * @param array{status: int, body: string} $response
     * @return array<string, mixed>
     * @throws ThreeCxError
     */
    private function decode(array $response, string $what): array
    {
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new ThreeCxError(self::ERROR_RESPONSE, $what . ' HTTP ' . $response['status']);
        }
        if (strlen($response['body']) > self::MAX_BYTES) {
            throw new ThreeCxError(self::ERROR_RESPONSE, $what . ' too large');
        }
        try {
            $json = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ThreeCxError(self::ERROR_RESPONSE, $what . ' JSON', $e);
        }

        return is_array($json) ? $json : throw new ThreeCxError(self::ERROR_RESPONSE, $what . ' JSON');
    }
}
