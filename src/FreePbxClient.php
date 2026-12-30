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
 * Lecture des postes de FreePBX par l'API GraphQL de son module API, en lecture seule :
 * - jeton OAuth2 « client_credentials » : POST /admin/api/api/token, identifiant et secret du
 *   client en authentification basique, portée gql:core, réponse {token_type, expires_in,
 *   access_token} :
 *   https://sangomakb.atlassian.net/wiki/spaces/FCD/pages/10354832/FreePBX+GraphQL+Provisioning+Tutorial
 * - requête fetchAllExtensions : POST /admin/api/api/gql, en-tête « Authorization: Bearer »
 *   (https://sangomakb.atlassian.net/wiki/spaces/PG/pages/25722965/Core+Module+GraphQL+APIs) ;
 * - requête allInboundRoutes (#55), « Fetch All Inbound Routes » de la même page : routes entrantes,
 *   avec leur numéro public (extension) et leur destination. Les trunks ne sont pas exposés : la
 *   classe Trunks du module Core est entièrement en commentaire
 *   (https://github.com/FreePBX/core/blob/release/17.0/Api/Gql/Trunks.php).
 *
 * L'API ne donne ni adresse MAC, ni adresse IP, ni état d'enregistrement : seulement les extensions
 * et leur appareil (deviceId, tech, description). Appels par Compat\Http (client de GLPI, sans
 * redirection) ; un transport de remplacement sert aux tests unitaires.
 */
final class FreePbxClient
{
    public const TOKEN_PATH = '/admin/api/api/token';
    public const GQL_PATH = '/admin/api/api/gql';
    /** Portée la plus étroite qui ouvre les requêtes du module Core. */
    public const SCOPE = 'gql:core';
    /** Seuls les champs utiles : jamais les mots de passe des extensions (password, extPassword). */
    public const QUERY = '{ fetchAllExtensions { status message totalCount extension { extensionId '
        . 'user { name } coreDevice { deviceId tech devicetype description } } } }';
    /** Routes entrantes : seuls les champs lus. */
    public const ROUTES_QUERY = '{ allInboundRoutes { inboundRoutes { extension cidnum description '
        . 'destinationConnection } } }';
    /** Réponse lue au plus (environ 5000 postes). */
    public const MAX_BYTES = 4 * 1024 * 1024;

    public const ERROR_NOT_CONFIGURED = 'freepbx_not_configured';
    public const ERROR_HTTP_REFUSED = 'freepbx_http_refused';
    public const ERROR_URL_NOT_ALLOWED = 'freepbx_url_not_allowed';
    public const ERROR_PRIVATE_NETWORK = 'freepbx_private_network';
    public const ERROR_UNREACHABLE = 'freepbx_unreachable';
    public const ERROR_AUTH = 'freepbx_auth';
    public const ERROR_RESPONSE = 'freepbx_response';

    /** Transport HTTP : (adresse, corps, en-têtes) vers {status, body}. */
    private \Closure $transport;

    /**
     * @param \Closure|null $transport (adresse, corps, en-têtes) vers {status, body} ; null : Compat\Http::post
     */
    public function __construct(
        private readonly string $url,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly bool $allowHttp,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport
            ?? static fn (string $target, string $body, array $headers): array
                => Http::post($target, $body, $headers, 20);
    }

    /** Client construit sur les réglages du plugin (secret déchiffré pour l'appel seulement). */
    public static function fromConfig(): self
    {
        $values = Config::load();

        return new self(
            $values['freepbx_url'],
            $values['freepbx_client_id'],
            Config::freepbxSecret(),
            $values['freepbx_allow_http'] === '1'
        );
    }

    /** Nom d'hôte de l'IPBX, pour le journal des imports. */
    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    /**
     * Extensions de FreePBX, telles que renvoyées par fetchAllExtensions.
     *
     * @return list<array<string, mixed>>
     * @throws FreePbxError
     */
    public function extensions(): array
    {
        return $this->extensionsWith($this->open());
    }

    /**
     * Routes entrantes et extensions de FreePBX (#55).
     *
     * @return array{routes: list<array<string, mixed>>, extensions: list<string>}
     * @throws FreePbxError
     */
    public function lines(): array
    {
        $token = $this->open();
        $routes = $this->fetch($token, self::ROUTES_QUERY, 'allInboundRoutes')['inboundRoutes'] ?? [];

        return [
            'routes'     => is_array($routes) ? array_values(array_filter($routes, 'is_array')) : [],
            'extensions' => array_values(array_filter(array_map(
                static fn (array $extension): string => is_scalar($extension['extensionId'] ?? null)
                    ? (string) $extension['extensionId'] : '',
                $this->extensionsWith($token)
            ), static fn (string $number): bool => $number !== '')),
        ];
    }

    /**
     * Vérifie les réglages, puis demande un jeton.
     *
     * @throws FreePbxError
     */
    private function open(): string
    {
        if ($this->url === '' || $this->clientId === '' || $this->clientSecret === '') {
            throw new FreePbxError(self::ERROR_NOT_CONFIGURED);
        }
        if (strtolower((string) parse_url($this->url, PHP_URL_SCHEME)) !== 'https' && !$this->allowHttp) {
            throw new FreePbxError(self::ERROR_HTTP_REFUSED);
        }

        return $this->token();
    }

    /**
     * @return list<array<string, mixed>>
     * @throws FreePbxError
     */
    private function extensionsWith(string $token): array
    {
        $extensions = $this->fetch($token, self::QUERY, 'fetchAllExtensions')['extension'] ?? [];

        return is_array($extensions) ? array_values(array_filter($extensions, 'is_array')) : [];
    }

    /**
     * Résultat d'une requête GraphQL de lecture.
     *
     * @return array<string, mixed>
     * @throws FreePbxError
     */
    private function fetch(string $token, string $query, string $root): array
    {
        $response = $this->send($this->url . self::GQL_PATH, (string) json_encode(['query' => $query]), [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ]);
        if ($response['status'] === 401 || $response['status'] === 403) {
            throw new FreePbxError(self::ERROR_AUTH, 'HTTP ' . $response['status']);
        }
        $json = $this->decode($response);
        $result = $json['data'][$root] ?? null;
        if (!is_array($result) || !empty($json['errors']) || ($result['status'] ?? true) === false) {
            throw new FreePbxError(self::ERROR_RESPONSE, $root);
        }

        return $result;
    }

    /** @throws FreePbxError */
    private function token(): string
    {
        $response = $this->send(
            $this->url . self::TOKEN_PATH,
            http_build_query(['grant_type' => 'client_credentials', 'scope' => self::SCOPE]),
            [
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
                'Content-Type'  => 'application/x-www-form-urlencoded',
                'Accept'        => 'application/json',
            ]
        );
        if (in_array($response['status'], [400, 401, 403], true)) {
            throw new FreePbxError(self::ERROR_AUTH, 'HTTP ' . $response['status']);
        }
        $json = $this->decode($response);
        $token = $json['access_token'] ?? null;
        $type = (string) ($json['token_type'] ?? 'Bearer');
        if (!is_string($token) || $token === '' || strcasecmp($type, 'Bearer') !== 0) {
            throw new FreePbxError(self::ERROR_RESPONSE, 'token');
        }

        return $token;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws FreePbxError
     */
    private function send(string $target, string $body, array $headers): array
    {
        try {
            $response = ($this->transport)($target, $body, $headers);
        } catch (\RuntimeException $e) {
            if ($e->getCode() === Http::ERROR_URL_NOT_ALLOWED) {
                throw new FreePbxError(self::ERROR_URL_NOT_ALLOWED, '', $e);
            }
            if ($e->getCode() === Http::ERROR_PRIVATE_NETWORK) {
                throw new FreePbxError(self::ERROR_PRIVATE_NETWORK, '', $e);
            }
            throw new FreePbxError(self::ERROR_UNREACHABLE, '', $e);
        } catch (\Throwable $e) {
            throw new FreePbxError(self::ERROR_UNREACHABLE, '', $e);
        }

        return ['status' => (int) $response['status'], 'body' => (string) $response['body']];
    }

    /**
     * @param array{status: int, body: string} $response
     * @return array<string, mixed>
     * @throws FreePbxError
     */
    private function decode(array $response): array
    {
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new FreePbxError(self::ERROR_RESPONSE, 'HTTP ' . $response['status']);
        }
        if (strlen($response['body']) > self::MAX_BYTES) {
            throw new FreePbxError(self::ERROR_RESPONSE, 'too large');
        }
        try {
            $json = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new FreePbxError(self::ERROR_RESPONSE, 'JSON', $e);
        }

        return is_array($json) ? $json : throw new FreePbxError(self::ERROR_RESPONSE, 'JSON');
    }
}
