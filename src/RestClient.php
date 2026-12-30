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
 * Base des clients qui lisent un IPBX par une API REST en JSON (Wazo, 3CX, Yeastar) ou SOAP (Cisco CUCM) : contrôle de
 * l'adresse (https sauf choix explicite), appels par Compat\Http (client de GLPI, sans redirection),
 * taille des réponses bornée, échecs traduits en codes stables. Un transport de remplacement sert aux
 * tests unitaires.
 */
abstract class RestClient
{
    /** Éléments lus au plus par liste : au-delà, la lecture s'arrête (l'import en refuse plus de 5000). */
    public const MAX_ITEMS = 10000;
    /** Réponse lue au plus, par page. */
    public const MAX_BYTES = 8 * 1024 * 1024;
    /** Délai d'attente de chaque requête, en secondes. */
    public const TIMEOUT = 20;

    /** Fins de code d'échec communes, précédées du préfixe de la source. */
    protected const NOT_CONFIGURED = 'not_configured';
    protected const HTTP_REFUSED = 'http_refused';
    protected const URL_NOT_ALLOWED = 'url_not_allowed';
    protected const PRIVATE_NETWORK = 'private_network';
    protected const UNREACHABLE = 'unreachable';
    protected const RESPONSE = 'response';

    /** Transport HTTP : (méthode, adresse, corps, en-têtes) vers {status, body}. */
    private \Closure $transport;

    /**
     * @param \Closure|null $transport (méthode, adresse, corps, en-têtes) vers {status, body} ;
     *                                 null : Compat\Http
     */
    public function __construct(
        protected readonly string $url,
        private readonly bool $allowHttp,
        ?\Closure $transport = null,
    ) {
        $this->transport = $transport
            ?? static fn (string $method, string $target, ?string $body, array $headers): array => $method === 'POST'
                ? Http::post($target, (string) $body, $headers, self::TIMEOUT)
                : Http::get($target, $headers, self::TIMEOUT);
    }

    /**
     * Postes lus, tels que ImportUpload::records() les relit.
     *
     * @return array<string, mixed>
     * @throws IpbxError
     */
    abstract public function inventory(): array;

    /**
     * Trunks et numéros publics lus (#55), tels que LineReader::read() les relit.
     *
     * @return array<string, mixed>
     * @throws IpbxError
     */
    abstract public function lines(): array;

    /** Échec propre à la source ; $code est la fin du code stable (« unreachable »...). */
    abstract protected function error(string $code, string $message = '', ?\Throwable $previous = null): IpbxError;

    /** Nom d'hôte de l'IPBX, pour le journal des imports. */
    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    /**
     * Contrôles faits avant toute requête : adresse et identifiants renseignés, https sauf choix explicite.
     *
     * @throws IpbxError
     */
    protected function checkSettings(string ...$credentials): void
    {
        if ($this->url === '' || in_array('', $credentials, true)) {
            throw $this->error(self::NOT_CONFIGURED);
        }
        if (!$this->allowHttp && strtolower((string) parse_url($this->url, PHP_URL_SCHEME)) !== 'https') {
            throw $this->error(self::HTTP_REFUSED);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws IpbxError
     */
    protected function send(string $method, string $target, ?string $body, array $headers): array
    {
        try {
            $response = ($this->transport)($method, $target, $body, $headers);
        } catch (\Throwable $e) {
            throw $this->error(match ($e instanceof \RuntimeException ? $e->getCode() : 0) {
                Http::ERROR_URL_NOT_ALLOWED => self::URL_NOT_ALLOWED,
                Http::ERROR_PRIVATE_NETWORK => self::PRIVATE_NETWORK,
                default                     => self::UNREACHABLE,
            }, '', $e);
        }

        return ['status' => (int) $response['status'], 'body' => (string) $response['body']];
    }

    /**
     * Objet JSON d'une réponse 2xx. $what désigne la ressource dans le message d'échec.
     *
     * @param array{status: int, body: string} $response
     * @return array<string, mixed>
     * @throws IpbxError
     */
    protected function decode(array $response, string $what): array
    {
        try {
            $json = json_decode($this->body($response, $what), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $this->error(self::RESPONSE, $what . ' JSON', $e);
        }

        return is_array($json) ? $json : throw $this->error(self::RESPONSE, $what . ' JSON');
    }

    /**
     * Corps d'une réponse 2xx, de taille bornée.
     *
     * @param array{status: int, body: string} $response
     * @throws IpbxError
     */
    protected function body(array $response, string $what): string
    {
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw $this->error(self::RESPONSE, $what . ' HTTP ' . $response['status']);
        }
        if (strlen($response['body']) > self::MAX_BYTES) {
            throw $this->error(self::RESPONSE, $what . ' too large');
        }

        return $response['body'];
    }
}
