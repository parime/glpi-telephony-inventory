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

namespace GlpiPlugin\Telephonyinventory\Tests\Unit;

use GlpiPlugin\Telephonyinventory\Compat\Http;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\FreePbxClient;
use GlpiPlugin\Telephonyinventory\FreePbxError;
use GlpiPlugin\Telephonyinventory\FreePbxReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneRecord.php';
require_once __DIR__ . '/../../src/CsvReader.php';
require_once __DIR__ . '/../../src/Compat/Http.php';
require_once __DIR__ . '/../../src/IpbxError.php';
require_once __DIR__ . '/../../src/FreePbxError.php';
require_once __DIR__ . '/../../src/FreePbxClient.php';
require_once __DIR__ . '/../../src/FreePbxReader.php';

/**
 * Issue #23 : lecture de FreePBX par son API GraphQL (jeton OAuth2 client_credentials puis
 * fetchAllExtensions), d'après les réponses documentées par Sangoma
 * (https://sangomakb.atlassian.net/wiki/spaces/PG/pages/25722965/Core+Module+GraphQL+APIs).
 * Transport HTTP remplacé : aucun accès réseau. Données fictives.
 */
final class FreePbxTest extends TestCase
{
    private const URL = 'https://pbx.example.org';

    /** @var list<array{url: string, body: string, headers: array<string, string>}> */
    private array $calls = [];

    /** Réponse documentée de fetchAllExtensions (champs demandés par le plugin). */
    private static function extensionsBody(): string
    {
        return (string) json_encode(['data' => ['fetchAllExtensions' => [
            'status' => true, 'message' => "Extension's found successfully", 'totalCount' => 2,
            'extension' => [
                [
                    'extensionId' => '1001', 'user' => ['name' => 'Accueil'],
                    'coreDevice' => [
                        'deviceId' => '1001', 'tech' => 'pjsip', 'devicetype' => 'fixed', 'description' => 'Accueil',
                    ],
                ],
                [
                    'extensionId' => '1009', 'user' => ['name' => '1009'],
                    'coreDevice' => [
                        'deviceId' => '1009', 'tech' => 'pjsip', 'devicetype' => 'fixed', 'description' => '1009',
                    ],
                ],
            ],
        ]]]);
    }

    /**
     * @param list<array{status: int, body: string}|\Throwable> $responses
     */
    private function client(array $responses, string $url = self::URL, bool $allowHttp = false): FreePbxClient
    {
        $transport = function (string $target, string $body, array $headers) use (&$responses): array {
            $this->calls[] = ['url' => $target, 'body' => $body, 'headers' => $headers];
            $next = array_shift($responses);
            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next ?? ['status' => 500, 'body' => ''];
        };

        return new FreePbxClient($url, 'glpi-lecture', 's3cret', $allowHttp, $transport);
    }

    /** @return array{status: int, body: string} */
    private static function token(): array
    {
        return ['status' => 200, 'body' => '{"token_type":"Bearer","expires_in":3600,"access_token":"jeton-fictif"}'];
    }

    public function testReadsExtensionsWithDocumentedTokenAndQuery(): void
    {
        $extensions = $this->client([self::token(), ['status' => 200, 'body' => self::extensionsBody()]])->extensions();

        $this->assertCount(2, $extensions);
        $this->assertSame('1001', $extensions[0]['extensionId']);
        $this->assertCount(2, $this->calls);
        [$token, $gql] = $this->calls;
        $this->assertSame(self::URL . '/admin/api/api/token', $token['url']);
        $this->assertSame('grant_type=client_credentials&scope=gql%3Acore', $token['body']);
        $this->assertSame('Basic ' . base64_encode('glpi-lecture:s3cret'), $token['headers']['Authorization']);
        $this->assertSame(self::URL . '/admin/api/api/gql', $gql['url']);
        $this->assertSame('Bearer jeton-fictif', $gql['headers']['Authorization']);
        $query = json_decode($gql['body'], true)['query'];
        $this->assertStringContainsString('fetchAllExtensions', $query);
        $this->assertStringNotContainsString('assword', $query, 'never ask for the extension passwords');
    }

    /** @return iterable<string, array{list<array{status: int, body: string}|\Throwable>, string}> */
    public static function failures(): iterable
    {
        yield 'bad credentials' => [
            [['status' => 401, 'body' => '{"error":"invalid_client"}']], FreePbxClient::ERROR_AUTH,
        ];
        yield 'bad scope' => [[['status' => 400, 'body' => '{"error":"invalid_scope"}']], FreePbxClient::ERROR_AUTH];
        yield 'token not json' => [[['status' => 200, 'body' => '<html>']], FreePbxClient::ERROR_RESPONSE];
        yield 'no access token' => [
            [['status' => 200, 'body' => '{"token_type":"Bearer"}']], FreePbxClient::ERROR_RESPONSE,
        ];
        yield 'server error' => [[['status' => 502, 'body' => '']], FreePbxClient::ERROR_RESPONSE];
        yield 'redirect' => [[['status' => 302, 'body' => '']], FreePbxClient::ERROR_RESPONSE];
        yield 'network' => [[new \RuntimeException('Connection refused')], FreePbxClient::ERROR_UNREACHABLE];
        yield 'allowlist' => [
            [new \RuntimeException('not safe', Http::ERROR_URL_NOT_ALLOWED)], FreePbxClient::ERROR_URL_NOT_ALLOWED,
        ];
        yield 'private network (GLPI 12)' => [
            [new \RuntimeException('Host "pbx" is blocked', Http::ERROR_PRIVATE_NETWORK)],
            FreePbxClient::ERROR_PRIVATE_NETWORK,
        ];
        yield 'token expired' => [[self::token(), ['status' => 401, 'body' => '']], FreePbxClient::ERROR_AUTH];
        yield 'graphql errors' => [
            [self::token(), ['status' => 200, 'body' => '{"errors":[{"message":"Cannot query field"}]}']],
            FreePbxClient::ERROR_RESPONSE,
        ];
        yield 'status false' => [
            [self::token(), ['status' => 200, 'body' => '{"data":{"fetchAllExtensions":{"status":false}}}']],
            FreePbxClient::ERROR_RESPONSE,
        ];
    }

    /** @param list<array{status: int, body: string}|\Throwable> $responses */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailuresGiveAStableReason(array $responses, string $reason): void
    {
        try {
            $this->client($responses)->extensions();
            $this->fail('FreePbxError expected');
        } catch (FreePbxError $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
        }
    }

    public function testHttpIsRefusedUnlessAllowedAndNothingIsSentWithoutSettings(): void
    {
        foreach (
            [
                [$this->client([], 'http://pbx.example.org'), FreePbxClient::ERROR_HTTP_REFUSED],
                [new FreePbxClient('', 'id', 'secret', false), FreePbxClient::ERROR_NOT_CONFIGURED],
                [new FreePbxClient(self::URL, 'id', '', false), FreePbxClient::ERROR_NOT_CONFIGURED],
            ] as [$client, $reason]
        ) {
            try {
                $client->extensions();
                $this->fail('FreePbxError expected');
            } catch (FreePbxError $e) {
                $this->assertSame($reason, $e->reason);
            }
        }
        $this->assertSame([], $this->calls, 'no request without HTTPS or settings');

        $allowed = $this->client(
            [self::token(), ['status' => 200, 'body' => self::extensionsBody()]],
            'http://freepbx-api:8080',
            true
        );
        $this->assertCount(2, $allowed->extensions());
        $this->assertSame('freepbx-api', $allowed->host());
    }

    public function testExtensionsBecomeRecordsKeyedBySource(): void
    {
        $extensions = json_decode(self::extensionsBody(), true)['data']['fetchAllExtensions']['extension'];
        $extensions[] = ['extensionId' => '1001', 'coreDevice' => ['deviceId' => '1001']];
        $extensions[] = ['extensionId' => '1010', 'user' => ['name' => 'Sans poste']];
        $extensions[] = ['extensionId' => '<script>', 'coreDevice' => ['deviceId' => 'x']];
        $extensions[] = 'not an object';
        $extensions[] = [
            'extensionId' => 2001, 'user' => ['name' => ''],
            'coreDevice' => ['deviceId' => '2001', 'description' => '  Direction  '],
        ];

        $read = FreePbxReader::read($extensions);

        $this->assertNull($read['error']);
        $this->assertCount(3, $read['records']);
        [$accueil, $bare, $direction] = $read['records'];
        $this->assertSame('freepbx:1001', $accueil->key());
        $this->assertSame('Accueil', $accueil->name);
        $this->assertSame('1001', $accueil->extension);
        $this->assertNull($accueil->mac);
        $this->assertSame('', $bare->name, 'a name that is only the number is not kept');
        $this->assertSame('1009', $bare->displayName());
        $this->assertSame('Direction', $direction->name, 'device description when the user has no name');
        $this->assertSame(7, $direction->line);
        $this->assertSame(
            [
                [3, CsvReader::REJECT_DUPLICATE, '1001'],
                [4, FreePbxReader::REJECT_NO_DEVICE, '1010'],
                [5, FreePbxReader::REJECT_EXTENSION, '<script>'],
                [6, FreePbxReader::REJECT_EXTENSION, ''],
            ],
            array_map(static fn (array $r): array => [$r['line'], $r['reason'], $r['value']], $read['rejected'])
        );
    }

    public function testTooManyExtensionsIsAnError(): void
    {
        $read = FreePbxReader::read(array_fill(0, CsvReader::MAX_ROWS + 1, []));

        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, $read['error']);
        $this->assertSame([], $read['records']);
    }
}
