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

namespace GlpiPlugin\Telephonyinventory\Compat;

use GlpiPlugin\Telephonyinventory\Menu;

/**
 * Point de passage des appels HTTP sortants du plugin (charte section 3), par le client du cœur
 * GLPI, donc avec son proxy et ses exclusions de proxy :
 * - GLPI 12 : Glpi\Toolbox\HttpClient, avec le contexte Menu::class (qu'un administrateur peut
 *   ajouter à GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS) ;
 * - GLPI 11 : Toolbox::getGuzzleClient() (Glpi\Toolbox\HttpClient n'y existe pas).
 *
 * Redirections jamais suivies ; délai total borné ; aucun en-tête de GLPI (session, cookie) transmis.
 * GLPI 11 : adresse refusée si la liste d'adresses autorisées côté serveur de l'administrateur
 * (GLPI_SERVERSIDE_URL_ALLOWLIST, Toolbox::isUrlSafe()) ne l'accepte pas, comme les webhooks et flux
 * RSS du cœur. GLPI 12 a retiré cette liste : son HttpClient applique sa propre politique.
 * Version minimale du modèle : un plugin qui appelle des adresses saisies par un administrateur
 * reprend la version complète de GRC (contrôle des adresses internes, épinglage DNS).
 */
final class Http
{
    /** Contexte passé au client du cœur GLPI 12 (proxy et réseaux privés par contexte). */
    public const CONTEXT = Menu::class;

    /** Code de l'exception levée pour une adresse refusée par GLPI_SERVERSIDE_URL_ALLOWLIST. */
    public const ERROR_URL_NOT_ALLOWED = 1001;

    /**
     * Code de l'exception levée quand GLPI 12 refuse une adresse de réseau privé (IPBX du réseau
     * local) : contexte CONTEXT absent de GLPI_SERVERSIDE_URL_ALLOWED_PRIVATE_NETWORKS_CONTEXTS.
     */
    public const ERROR_PRIVATE_NETWORK = 1002;

    /**
     * Requête GET. Un code HTTP (2xx à 5xx) est renvoyé tel quel, jamais levé en exception ; un
     * échec réseau (nom inconnu, connexion refusée, délai dépassé) lève une exception.
     * Une adresse refusée par la liste d'adresses autorisées de GLPI 11 lève une \RuntimeException
     * de code ERROR_URL_NOT_ALLOWED, sans aucun accès réseau.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>} en-têtes en minuscules
     */
    public static function get(string $url, array $headers = [], int $timeout = 10): array
    {
        return self::request('GET', $url, $headers, null, $timeout);
    }

    /**
     * Requête POST, mêmes règles que get() : codes HTTP renvoyés, échecs réseau levés, adresse
     * refusée par GLPI 11 levée avant tout accès réseau, redirections jamais suivies.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>} en-têtes en minuscules
     */
    public static function post(string $url, string $body, array $headers = [], int $timeout = 10): array
    {
        return self::request('POST', $url, $headers, $body, $timeout);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function request(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (!self::isAllowedByGlpi($url)) {
            throw new \RuntimeException(
                sprintf(__('URL "%s" is not considered safe and cannot be fetched from GLPI server.'), $url),
                self::ERROR_URL_NOT_ALLOWED
            );
        }
        $timeout = max(1, $timeout);

        if (!class_exists(\Glpi\Toolbox\HttpClient::class)) {
            return self::requestWithGlpi11($method, $url, $headers, $body, $timeout);
        }
        try {
            return self::requestWithGlpi12($method, $url, $headers, $body, $timeout);
        } catch (\Throwable $e) {
            // NoPrivateNetworkHttpClient de Symfony : « Host "…" is blocked for "…" » (ou « IP »).
            if (preg_match('/\bis blocked for\b/', $e->getMessage()) === 1) {
                throw new \RuntimeException($e->getMessage(), self::ERROR_PRIVATE_NETWORK, $e);
            }
            throw $e;
        }
    }

    /**
     * GLPI 11 : l'adresse est-elle acceptée par la liste d'adresses autorisées côté serveur
     * (GLPI_SERVERSIDE_URL_ALLOWLIST, config/local_define.php) ? Toujours vrai en GLPI 12, qui n'a plus
     * Toolbox::isUrlSafe(). Seuls le protocole, l'hôte, le chemin et la requête sont confrontés à
     * la liste (copie de l'adresse sans port ni identifiants) : un connecteur configuré sur un port
     * explicite reste joignable, la requête part toujours vers l'adresse complète. Redirections
     * jamais suivies : aucune autre adresse n'est jointe.
     *
     * @param array<string>|null $allowlist null : la liste de l'administrateur (tests : liste fournie).
     */
    public static function isAllowedByGlpi(string $url, ?array $allowlist = null): bool
    {
        if (!method_exists(\Toolbox::class, 'isUrlSafe')) {
            return true;
        }
        $normalized = self::withoutPortAndCredentials($url);
        if ($normalized === null) {
            return false;
        }

        return $allowlist === null
            ? \Toolbox::isUrlSafe($normalized)
            : \Toolbox::isUrlSafe($normalized, $allowlist);
    }

    /**
     * Adresse reconstruite en protocole://hôte[/chemin][?requête], sans port ni identifiants ;
     * null si elle n'a ni protocole ni hôte.
     */
    public static function withoutPortAndCredentials(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }
        $host = $parts['host'];
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return strtolower($parts['scheme']) . '://' . $host
            . ($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function requestWithGlpi12(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout
    ): array {
        $options = [
            'headers'       => $headers,
            'timeout'       => $timeout,
            'max_duration'  => $timeout,
            'max_redirects' => 0,
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }
        try {
            $response = (new \Glpi\Toolbox\HttpClient(self::CONTEXT))->request($method, $url, $options);
        } catch (\Throwable $e) {
            // Le client du cœur lève une exception pour toute réponse 3xx, 4xx ou 5xx, qui porte la
            // réponse (HttpExceptionInterface de Symfony) ; sans réponse, c'est un échec réseau.
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            if (!is_object($response) || !method_exists($response, 'getStatusCode')) {
                throw $e;
            }
        }
        $flat = [];
        foreach ($response->getHeaders(false) as $name => $values) {
            $flat[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return [
            'status'  => (int) $response->getStatusCode(),
            'body'    => (string) $response->getContent(false),
            'headers' => $flat,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private static function requestWithGlpi11(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $timeout
    ): array {
        $options = [
            'headers'         => $headers,
            'timeout'         => $timeout,
            'allow_redirects' => false,
            'http_errors'     => false,
        ];
        if ($body !== null) {
            $options['body'] = $body;
        }
        $response = \Toolbox::getGuzzleClient(['timeout' => $timeout, 'connect_timeout' => $timeout])
            ->request($method, $url, $options);
        $flat = [];
        foreach ($response->getHeaders() as $name => $values) {
            $flat[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }

        return [
            'status'  => $response->getStatusCode(),
            'body'    => (string) $response->getBody(),
            'headers' => $flat,
        ];
    }
}
