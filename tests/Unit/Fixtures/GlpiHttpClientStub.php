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

/*
 * Doublure du client HTTP du cœur GLPI 12 (Glpi\Toolbox\HttpClient, client Symfony) pour les tests
 * unitaires de src/Compat/Http.php, sans GLPI ni réseau. Chaque requête est confiée à
 * HttpClient::$handler ; le contexte et les options reçus sont conservés pour les assertions.
 * Chargée seulement par tests/Unit/HttpTest.php (les tests d'intégration utilisent le vrai GLPI).
 */

namespace Glpi\Toolbox;

if (!class_exists(HttpClient::class, false)) {
    final class HttpClient
    {
        /** @var (\Closure(string, string, array<string, mixed>): object)|null */
        public static ?\Closure $handler = null;

        /** @var list<array{context: string, method: string, url: string, options: array<string, mixed>}> */
        public static array $calls = [];

        public function __construct(private string $context)
        {
        }

        /** @param array<string, mixed> $options */
        public function request(string $method, string $url, array $options = []): object
        {
            self::$calls[] = ['context' => $this->context, 'method' => $method, 'url' => $url, 'options' => $options];

            return (self::$handler)($method, $url, $options);
        }
    }
}

namespace GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures;

/** Réponse du client Symfony : seules les méthodes lues par Http::getWithGlpi12(). */
final class FakeResponse
{
    /** @param array<string, list<string>> $headers */
    public function __construct(
        private int $status,
        private string $body = '',
        private array $headers = [],
    ) {
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /** @return array<string, list<string>> */
    public function getHeaders(bool $throw = true): array
    {
        return $this->headers;
    }

    public function getContent(bool $throw = true): string
    {
        return $this->body;
    }
}

/** Exception du client Symfony pour une réponse 3xx à 5xx (HttpExceptionInterface) : porte la réponse. */
final class FakeHttpException extends \RuntimeException
{
    public function __construct(private FakeResponse $response)
    {
        parent::__construct('HTTP ' . $response->getStatusCode());
    }

    public function getResponse(): FakeResponse
    {
        return $this->response;
    }
}
