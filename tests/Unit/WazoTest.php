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
use GlpiPlugin\Telephonyinventory\WazoClient;
use GlpiPlugin\Telephonyinventory\WazoError;
use GlpiPlugin\Telephonyinventory\WazoReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneRecord.php';
require_once __DIR__ . '/../../src/CsvReader.php';
require_once __DIR__ . '/../../src/Compat/Http.php';
require_once __DIR__ . '/../../src/IpbxError.php';
require_once __DIR__ . '/../../src/RestClient.php';
require_once __DIR__ . '/../../src/WazoError.php';
require_once __DIR__ . '/../../src/WazoClient.php';
require_once __DIR__ . '/../../src/WazoReader.php';

/**
 * Issue #25 : lecture de Wazo Platform (jeton wazo-auth, puis appareils, lignes et utilisateurs de
 * wazo-confd), d'après les spécifications OpenAPI publiées par Wazo
 * (https://github.com/wazo-platform/wazo-confd/blob/master/wazo_confd/plugins/device/api.yml).
 * Transport HTTP remplacé : aucun accès réseau. Données fictives.
 */
final class WazoTest extends TestCase
{
    private const URL = 'https://wazo.example.org';
    private const TENANT = '7e4b2d90-1c3f-4a85-b2d6-9a0e5f1c3b22';

    /** @var list<array{method: string, url: string, body: ?string, headers: array<string, string>}> */
    private array $calls = [];

    /**
     * @param list<array{status: int, body: string}|\Throwable> $responses
     */
    private function client(
        array $responses,
        string $url = self::URL,
        bool $allowHttp = false,
        string $tenant = '',
    ): WazoClient {
        $transport = function (string $method, string $target, ?string $body, array $headers) use (&$responses): array {
            $this->calls[] = ['method' => $method, 'url' => $target, 'body' => $body, 'headers' => $headers];
            $next = array_shift($responses);
            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next ?? ['status' => 500, 'body' => ''];
        };

        return new WazoClient($url, 'glpi-lecture', 's3cret', $tenant, $allowHttp, $transport);
    }

    /** @return array{status: int, body: string} */
    private static function token(): array
    {
        return ['status' => 200, 'body' => '{"data":{"token":"jeton-fictif","acl":["confd.devices.read"]}}'];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{status: int, body: string}
     */
    private static function page(array $items, ?int $total = null): array
    {
        return ['status' => 200, 'body' => (string) json_encode(['items' => $items, 'total' => $total ?? count($items)])];
    }

    /** @return array{devices: array<mixed>, lines: array<mixed>, users: array<mixed>} */
    private static function inventory(): array
    {
        return [
            'devices' => [
                [
                    'id' => '1f3a5c7e9b2d4f6a8c0e1a3b5c7d9e01', 'mac' => '80:5E:C0:11:22:01', 'ip' => '192.0.2.41',
                    'sn' => '805EC0112201', 'vendor' => 'Yealink', 'model' => 'T54W', 'version' => '96.86.0.70',
                    'description' => 'Bureau 101', 'status' => 'configured',
                ],
                [
                    'id' => '8b0d2f4b6d8f0b2d4f6b8d0f2b4d6f08', 'mac' => '80:5e:c0:11:22:08', 'ip' => '192.0.2.48',
                    'sn' => null, 'vendor' => 'Yealink', 'model' => 'T46U', 'version' => null,
                    'description' => 'Bureau 108',
                ],
                [
                    'id' => '9c1e3a5c7e9a1c3e5a7c9e1a3c5e7a09', 'mac' => 'pas une MAC', 'ip' => 'inconnue',
                    'vendor' => 'Fanvil', 'model' => 'X4U', 'description' => 'Salle de réunion', 'status' => 'autoprov',
                ],
                ['id' => 'id invalide !', 'mac' => '00:04:13:11:22:03'],
                ['id' => '1F3A5C7E9B2D4F6A8C0E1A3B5C7D9E01', 'mac' => '80:5e:c0:11:22:01'],
                'pas un appareil',
            ],
            'lines' => [
                [
                    'id' => 1, 'device_id' => '1f3a5c7e9b2d4f6a8c0e1a3b5c7d9e01', 'position' => 1,
                    'extensions' => [['exten' => '1001', 'context' => 'default']],
                    'users' => [['uuid' => 'u-alice', 'firstname' => 'Alice', 'lastname' => 'Martin']],
                ],
                [
                    'id' => 8, 'device_id' => '8b0d2f4b6d8f0b2d4f6b8d0f2b4d6f08', 'position' => 2,
                    'extensions' => [['exten' => '1009']],
                    'users' => [['uuid' => 'u-emilie', 'firstname' => 'Émilie', 'lastname' => 'Fournier']],
                ],
                [
                    'id' => 9, 'device_id' => '8b0d2f4b6d8f0b2d4f6b8d0f2b4d6f08', 'position' => 1,
                    'extensions' => [['exten' => '1008']],
                    'users' => [['uuid' => 'u-david', 'firstname' => 'David', 'lastname' => 'Roux']],
                ],
                [
                    'id' => 10, 'device_id' => null, 'is_webrtc' => true,
                    'extensions' => [['exten' => '1010']], 'users' => [['uuid' => 'u-bruno', 'firstname' => 'Bruno']],
                ],
            ],
            'users' => [
                ['uuid' => 'u-alice', 'email' => 'alice.martin@labo.example'],
                ['uuid' => 'u-david', 'email' => null],
                ['uuid' => 'u-emilie', 'email' => 'pas une adresse'],
            ],
        ];
    }

    public function testReadsTheThreeListsWithTheDocumentedRequests(): void
    {
        $inventory = $this->client([
            self::token(),
            self::page([['id' => 'a1']]),
            self::page([['id' => 1]]),
            self::page([['uuid' => 'u-1', 'email' => 'a@example.org']]),
        ], tenant: self::TENANT)->inventory();

        $this->assertSame([['id' => 'a1']], $inventory['devices']);
        $this->assertSame([['id' => 1]], $inventory['lines']);
        $this->assertCount(1, $inventory['users']);
        $this->assertCount(4, $this->calls);
        [$token, $devices, $lines, $users] = $this->calls;
        $this->assertSame('POST', $token['method']);
        $this->assertSame(self::URL . '/api/auth/0.1/token', $token['url']);
        $this->assertSame(['expiration' => WazoClient::TOKEN_EXPIRATION], json_decode((string) $token['body'], true));
        $this->assertSame('Basic ' . base64_encode('glpi-lecture:s3cret'), $token['headers']['Authorization']);
        foreach ([$devices, $lines, $users] as $call) {
            $this->assertSame('GET', $call['method']);
            $this->assertNull($call['body']);
            $this->assertSame('jeton-fictif', $call['headers']['X-Auth-Token']);
            $this->assertSame(self::TENANT, $call['headers']['Wazo-Tenant']);
            $this->assertArrayNotHasKey('Authorization', $call['headers'], 'the password is sent to wazo-auth only');
        }
        $this->assertSame(self::URL . '/api/confd/1.1/devices?limit=500&offset=0', $devices['url']);
        $this->assertSame(self::URL . '/api/confd/1.1/lines?limit=500&offset=0', $lines['url']);
        $this->assertSame(self::URL . '/api/confd/1.1/users?view=directory&limit=500&offset=0', $users['url']);
    }

    public function testReadsEveryPageAndNeverCallsAnythingElse(): void
    {
        $full = array_map(static fn (int $i): array => ['id' => 'd' . $i], range(1, WazoClient::PAGE_SIZE));
        $inventory = $this->client([
            self::token(),
            self::page($full, WazoClient::PAGE_SIZE + 2),
            self::page([['id' => 'x'], ['id' => 'y']], WazoClient::PAGE_SIZE + 2),
            self::page([]),
            self::page([]),
        ])->inventory();

        $this->assertCount(WazoClient::PAGE_SIZE + 2, $inventory['devices']);
        $this->assertSame([], $inventory['lines']);
        $this->assertStringEndsWith('/devices?limit=500&offset=500', $this->calls[2]['url']);
        $this->assertArrayNotHasKey('Wazo-Tenant', $this->calls[1]['headers']);
        foreach (array_slice($this->calls, 1) as $call) {
            $this->assertSame('GET', $call['method']);
            $this->assertMatchesRegularExpression('#/api/confd/1\.1/(devices|lines|users)\?#', $call['url']);
            $this->assertDoesNotMatchRegularExpression('#synchronize|autoprov#', $call['url']);
        }
    }

    /** @return iterable<string, array{list<array{status: int, body: string}|\Throwable>, string}> */
    public static function failures(): iterable
    {
        $denied = ['status' => 401, 'body' => '{"message":"Unauthorized","error_id":"unauthorized",'
            . '"details":{"reason":"missing_permission_or_invalid_tenant","required_access":"confd.devices.read"}}'];
        yield 'bad credentials' => [
            [['status' => 401, 'body' => '{"reason":["Authentication Failed"],"status_code":401}']],
            WazoClient::ERROR_AUTH,
        ];
        yield 'token not json' => [[['status' => 200, 'body' => '<html>']], WazoClient::ERROR_RESPONSE];
        yield 'no token' => [[['status' => 200, 'body' => '{"data":{}}']], WazoClient::ERROR_RESPONSE];
        yield 'token with a line break' => [
            [['status' => 200, 'body' => '{"data":{"token":"a\r\nX-Other: b"}}']], WazoClient::ERROR_RESPONSE,
        ];
        yield 'not wazo' => [[['status' => 404, 'body' => '{"message":"Not Found"}']], WazoClient::ERROR_RESPONSE];
        yield 'redirect' => [[['status' => 302, 'body' => '']], WazoClient::ERROR_RESPONSE];
        yield 'network' => [[new \RuntimeException('Connection refused')], WazoClient::ERROR_UNREACHABLE];
        yield 'other failure' => [[new \Error('boom')], WazoClient::ERROR_UNREACHABLE];
        yield 'allowlist' => [
            [new \RuntimeException('not safe', Http::ERROR_URL_NOT_ALLOWED)], WazoClient::ERROR_URL_NOT_ALLOWED,
        ];
        yield 'private network (GLPI 12)' => [
            [new \RuntimeException('Host "wazo" is blocked', Http::ERROR_PRIVATE_NETWORK)],
            WazoClient::ERROR_PRIVATE_NETWORK,
        ];
        yield 'missing acl' => [[self::token(), $denied], WazoClient::ERROR_PERMISSION];
        yield 'forbidden' => [[self::token(), ['status' => 403, 'body' => '']], WazoClient::ERROR_PERMISSION];
        yield 'list without total' => [[self::token(), ['status' => 200, 'body' => '{"items":[]}']], WazoClient::ERROR_RESPONSE];
        yield 'list not json' => [[self::token(), ['status' => 200, 'body' => 'x']], WazoClient::ERROR_RESPONSE];
        yield 'list too large' => [
            [self::token(), ['status' => 200, 'body' => str_repeat(' ', WazoClient::MAX_BYTES + 1)]],
            WazoClient::ERROR_RESPONSE,
        ];
        yield 'scalar json' => [[self::token(), ['status' => 200, 'body' => '42']], WazoClient::ERROR_RESPONSE];
    }

    /** @param list<array{status: int, body: string}|\Throwable> $responses */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailuresGiveAStableReason(array $responses, string $reason): void
    {
        try {
            $this->client($responses)->inventory();
            $this->fail('WazoError expected');
        } catch (WazoError $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
            $this->assertStringNotContainsString('jeton-fictif', $e->getMessage());
        }
    }

    public function testHttpIsRefusedUnlessAllowedAndNothingIsSentWithoutSettings(): void
    {
        foreach (
            [
                [new WazoClient('', 'u', 'p', '', false), WazoClient::ERROR_NOT_CONFIGURED],
                [new WazoClient(self::URL, '', 'p', '', false), WazoClient::ERROR_NOT_CONFIGURED],
                [new WazoClient(self::URL, 'u', '', '', false), WazoClient::ERROR_NOT_CONFIGURED],
                [$this->client([], 'http://wazo.example.org'), WazoClient::ERROR_HTTP_REFUSED],
            ] as [$client, $reason]
        ) {
            try {
                $client->inventory();
                $this->fail('WazoError expected');
            } catch (WazoError $e) {
                $this->assertSame($reason, $e->reason);
            }
        }
        $this->assertSame([], $this->calls, 'nothing is sent before the settings are checked');

        $inventory = $this->client([self::token(), self::page([]), self::page([]), self::page([])], 'http://wazo.lab:8080', true)
            ->inventory();
        $this->assertSame(['devices' => [], 'lines' => [], 'users' => []], $inventory);
        $this->assertSame('wazo.lab', $this->client([], 'http://wazo.lab:8080')->host());
    }

    public function testDevicesBecomeRecordsWithTheirFirstLine(): void
    {
        $read = WazoReader::read(self::inventory());

        $this->assertNull($read['error']);
        $this->assertCount(3, $read['records']);
        [$alice, $twoLines, $autoprov] = $read['records'];

        $this->assertSame('wazo:1f3a5c7e9b2d4f6a8c0e1a3b5c7d9e01', $alice->key());
        $this->assertSame('80:5e:c0:11:22:01', $alice->mac);
        $this->assertSame('192.0.2.41', $alice->ip);
        $this->assertSame('805EC0112201', $alice->serial);
        $this->assertSame(['Yealink', 'T54W', '96.86.0.70'], [$alice->manufacturer, $alice->model, $alice->firmware]);
        $this->assertSame('1001', $alice->extension);
        $this->assertSame('Alice Martin', $alice->name);
        $this->assertSame('alice.martin@labo.example', $alice->user);
        $this->assertNull($alice->lastRegistration);

        // Deux lignes : celle de la position 1 donne l'extension et l'utilisateur (sans e-mail).
        $this->assertSame('1008', $twoLines->extension);
        $this->assertSame('David Roux', $twoLines->name);
        $this->assertSame('', $twoLines->user);
        $this->assertSame('', $twoLines->serial);
        $this->assertSame('', $twoLines->firmware);

        // Appareil en attente de provisionnement, sans ligne : nom de sa description, MAC et IP invalides ignorées.
        $this->assertNull($autoprov->mac);
        $this->assertNull($autoprov->ip);
        $this->assertSame('', $autoprov->extension);
        $this->assertSame('Salle de réunion', $autoprov->name);

        $this->assertSame([
            ['line' => 4, 'reason' => WazoReader::REJECT_DEVICE, 'value' => 'id invalide !'],
            ['line' => 5, 'reason' => CsvReader::REJECT_DUPLICATE, 'value' => '1F3A5C7E9B2D4F6A8C0E1A3B5C7D9E01'],
        ], $read['rejected']);
    }

    public function testAnEmptyOrMalformedInventoryGivesNothing(): void
    {
        $this->assertSame(['records' => [], 'rejected' => [], 'error' => null], WazoReader::read([]));
        $this->assertSame(
            ['records' => [], 'rejected' => [], 'error' => null],
            WazoReader::read(['devices' => 'x', 'lines' => 3, 'users' => null])
        );
    }

    public function testTooManyDevicesIsAnError(): void
    {
        $devices = array_map(static fn (int $i): array => ['id' => 'd' . $i], range(1, CsvReader::MAX_ROWS + 1));

        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, WazoReader::read(['devices' => $devices])['error']);
    }
}
