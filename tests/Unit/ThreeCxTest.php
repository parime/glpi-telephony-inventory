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
use GlpiPlugin\Telephonyinventory\ThreeCxClient;
use GlpiPlugin\Telephonyinventory\ThreeCxError;
use GlpiPlugin\Telephonyinventory\ThreeCxReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneRecord.php';
require_once __DIR__ . '/../../src/CsvReader.php';
require_once __DIR__ . '/../../src/Compat/Http.php';
require_once __DIR__ . '/../../src/IpbxError.php';
require_once __DIR__ . '/../../src/RestClient.php';
require_once __DIR__ . '/../../src/ThreeCxError.php';
require_once __DIR__ . '/../../src/ThreeCxClient.php';
require_once __DIR__ . '/../../src/ThreeCxReader.php';

/**
 * Issue #36 : lecture de 3CX par son API de configuration (jeton du client d'API, puis postes SIP et
 * utilisateurs), d'après la documentation officielle de 3CX
 * (https://www.3cx.com/docs/configuration-rest-api-endpoints/) et sa spécification OpenAPI
 * (https://github.com/3cx/xapi-tutorial/blob/main/swagger.yaml). Transport HTTP remplacé : aucun
 * accès réseau. Données fictives.
 */
final class ThreeCxTest extends TestCase
{
    private const URL = 'https://pbx.example.org';

    /** @var list<array{method: string, url: string, body: ?string, headers: array<string, string>}> */
    private array $calls = [];

    /**
     * @param list<array{status: int, body: string}|\Throwable> $responses
     */
    private function client(array $responses, string $url = self::URL, bool $allowHttp = false): ThreeCxClient
    {
        $transport = function (string $method, string $target, ?string $body, array $headers) use (&$responses): array {
            $this->calls[] = ['method' => $method, 'url' => $target, 'body' => $body, 'headers' => $headers];
            $next = array_shift($responses);
            if ($next instanceof \Throwable) {
                throw $next;
            }

            return $next ?? ['status' => 500, 'body' => ''];
        };

        return new ThreeCxClient($url, 'glpi_inventaire', 'cle-api-36-fictive', $allowHttp, $transport);
    }

    /** @return array{status: int, body: string} */
    private static function token(): array
    {
        return [
            'status' => 200,
            'body'   => '{"token_type":"Bearer","expires_in":3600,"access_token":"jeton-36-fictif","refresh_token":null}',
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{status: int, body: string}
     */
    private static function page(array $items, ?int $count = null): array
    {
        return ['status' => 200, 'body' => (string) json_encode([
            '@odata.context' => 'https://pbx.example.org/xapi/v1/$metadata#SipDevices',
            '@odata.count'   => $count ?? count($items),
            'value'          => $items,
        ])];
    }

    /** @return array{devices: array<mixed>, users: array<mixed>} */
    private static function inventory(): array
    {
        return [
            'devices' => [
                [
                    'Id' => 11,
                    'Registrar' => [
                        'MAC' => '805EC0363601', 'Vendor' => 'Yealink', 'Model' => 'T54W',
                        'FirmwareVersion' => '96.86.0.70', 'IpAddress' => '192.0.2.61',
                        'UserAgent' => 'Yealink SIP-T54W 96.86.0.70',
                    ],
                    'DN' => ['Id' => 29, 'Number' => '100', 'Name' => 'Martin, Alice', 'Type' => 'Extension'],
                ],
                [
                    'Id' => 12,
                    'Registrar' => ['MAC' => '00-04-13-36-36-02', 'Vendor' => 'Snom', 'Model' => 'D785', 'IpAddress' => null],
                    'DN' => ['Id' => 32, 'Number' => '101', 'Name' => 'Accueil', 'Type' => 'Extension'],
                ],
                [
                    'Id' => 13,
                    'Registrar' => null,
                    'DN' => ['Id' => 40, 'Number' => '800', 'Name' => 'File support', 'Type' => 'Queue'],
                ],
                ['Id' => 'pas un nombre', 'Registrar' => ['MAC' => '805EC0363604']],
                ['Id' => 11, 'Registrar' => ['MAC' => '805EC0363601']],
                'pas un poste',
            ],
            'users' => [
                ['Id' => 29, 'FirstName' => 'Alice', 'LastName' => 'Martin', 'Number' => '100', 'EmailAddress' => 'alice.martin@labo.example'],
                ['Id' => 32, 'FirstName' => 'Bruno', 'LastName' => '', 'Number' => '101', 'EmailAddress' => ''],
                ['Id' => 33, 'FirstName' => 'Chloé', 'LastName' => 'Durand', 'Number' => '800', 'EmailAddress' => 'chloe@labo.example'],
            ],
        ];
    }

    public function testReadsDevicesAndUsersWithTheDocumentedRequests(): void
    {
        $inventory = $this->client([
            self::token(),
            self::page([['Id' => 11]]),
            self::page([['Id' => 29, 'Number' => '100']]),
        ])->inventory();

        $this->assertSame([['Id' => 11]], $inventory['devices']);
        $this->assertSame([['Id' => 29, 'Number' => '100']], $inventory['users']);
        $this->assertCount(3, $this->calls);
        [$token, $devices, $users] = $this->calls;
        $this->assertSame('POST', $token['method']);
        $this->assertSame(self::URL . '/connect/token', $token['url']);
        $this->assertSame('application/x-www-form-urlencoded', $token['headers']['Content-Type']);
        parse_str((string) $token['body'], $form);
        $this->assertSame([
            'client_id' => 'glpi_inventaire', 'client_secret' => 'cle-api-36-fictive', 'grant_type' => 'client_credentials',
        ], $form);
        foreach ([$devices, $users] as $call) {
            $this->assertSame('GET', $call['method']);
            $this->assertNull($call['body']);
            $this->assertSame('Bearer jeton-36-fictif', $call['headers']['Authorization']);
        }
        $this->assertSame(
            self::URL . '/xapi/v1/SipDevices?$select=Id,Registrar&$expand=DN&$orderby=Id&$count=true&$top=100&$skip=0',
            $devices['url']
        );
        $this->assertSame(
            self::URL . '/xapi/v1/Users?$select=Id,FirstName,LastName,Number,EmailAddress&$orderby=Number&$count=true&$top=100&$skip=0',
            $users['url']
        );
        $this->assertStringNotContainsString('PhoneWebPassword', $devices['url'], 'the web password of the phone is never requested');
    }

    public function testReadsEveryPageAndNeverCallsAnythingElse(): void
    {
        $full = array_map(static fn (int $i): array => ['Id' => $i], range(1, ThreeCxClient::PAGE_SIZE));
        // Une page plus courte que demandé, mais un total plus grand : la lecture continue.
        $short = array_map(static fn (int $i): array => ['Id' => $i], range(1, 40));
        $inventory = $this->client([
            self::token(),
            self::page($full, ThreeCxClient::PAGE_SIZE + 42),
            self::page($short, ThreeCxClient::PAGE_SIZE + 42),
            self::page([['Id' => 141], ['Id' => 142]], ThreeCxClient::PAGE_SIZE + 42),
            self::page([]),
        ])->inventory();

        $this->assertCount(ThreeCxClient::PAGE_SIZE + 42, $inventory['devices']);
        $this->assertSame([], $inventory['users']);
        $this->assertStringEndsWith('&$skip=100', $this->calls[2]['url']);
        $this->assertStringEndsWith('&$skip=140', $this->calls[3]['url']);
        $this->assertCount(5, $this->calls);
        foreach (array_slice($this->calls, 1) as $call) {
            $this->assertSame('GET', $call['method']);
            $this->assertMatchesRegularExpression('#/xapi/v1/(SipDevices|Users)\?#', $call['url']);
            $this->assertDoesNotMatchRegularExpression('#Pbx\.#', $call['url']);
        }
    }

    public function testWithoutCountAFullPageAsksForTheNextOne(): void
    {
        $full = array_map(static fn (int $i): array => ['Id' => $i], range(1, ThreeCxClient::PAGE_SIZE));
        $inventory = $this->client([
            self::token(),
            ['status' => 200, 'body' => (string) json_encode(['value' => $full])],
            ['status' => 200, 'body' => '{"value":[{"Id":999}]}'],
            ['status' => 200, 'body' => '{"value":[]}'],
        ])->inventory();

        $this->assertCount(ThreeCxClient::PAGE_SIZE + 1, $inventory['devices']);
    }

    /** @return iterable<string, array{list<array{status: int, body: string}|\Throwable>, string}> */
    public static function failures(): iterable
    {
        yield 'bad credentials' => [
            [['status' => 401, 'body' => '{"error":"unauthorized","error_description":"The request requires valid user authentication."}']],
            ThreeCxClient::ERROR_AUTH,
        ];
        yield 'token not json' => [[['status' => 200, 'body' => '<html>']], ThreeCxClient::ERROR_RESPONSE];
        yield 'no token' => [[['status' => 200, 'body' => '{"token_type":"Bearer"}']], ThreeCxClient::ERROR_RESPONSE];
        yield 'other token type' => [
            [['status' => 200, 'body' => '{"token_type":"MAC","access_token":"abc"}']], ThreeCxClient::ERROR_RESPONSE,
        ];
        yield 'token with a line break' => [
            [['status' => 200, 'body' => '{"access_token":"a\r\nX-Other: b"}']], ThreeCxClient::ERROR_RESPONSE,
        ];
        yield 'not 3cx' => [[['status' => 404, 'body' => '']], ThreeCxClient::ERROR_RESPONSE];
        yield 'redirect' => [[['status' => 302, 'body' => '']], ThreeCxClient::ERROR_RESPONSE];
        yield 'network' => [[new \RuntimeException('Connection refused')], ThreeCxClient::ERROR_UNREACHABLE];
        yield 'other failure' => [[new \Error('boom')], ThreeCxClient::ERROR_UNREACHABLE];
        yield 'allowlist' => [
            [new \RuntimeException('not safe', Http::ERROR_URL_NOT_ALLOWED)], ThreeCxClient::ERROR_URL_NOT_ALLOWED,
        ];
        yield 'private network (GLPI 12)' => [
            [new \RuntimeException('Host "pbx" is blocked', Http::ERROR_PRIVATE_NETWORK)],
            ThreeCxClient::ERROR_PRIVATE_NETWORK,
        ];
        yield 'token refused by xapi' => [[self::token(), ['status' => 401, 'body' => '']], ThreeCxClient::ERROR_PERMISSION];
        yield 'forbidden' => [[self::token(), ['status' => 403, 'body' => '']], ThreeCxClient::ERROR_PERMISSION];
        yield 'list without value' => [[self::token(), ['status' => 200, 'body' => '{"@odata.count":0}']], ThreeCxClient::ERROR_RESPONSE];
        yield 'value not a list' => [[self::token(), ['status' => 200, 'body' => '{"value":{"Id":1}}']], ThreeCxClient::ERROR_RESPONSE];
        yield 'count not a number' => [
            [self::token(), ['status' => 200, 'body' => '{"value":[],"@odata.count":"3"}']], ThreeCxClient::ERROR_RESPONSE,
        ];
        yield 'list not json' => [[self::token(), ['status' => 200, 'body' => 'x']], ThreeCxClient::ERROR_RESPONSE];
        yield 'list too large' => [
            [self::token(), ['status' => 200, 'body' => str_repeat(' ', ThreeCxClient::MAX_BYTES + 1)]],
            ThreeCxClient::ERROR_RESPONSE,
        ];
        yield 'scalar json' => [[self::token(), ['status' => 200, 'body' => '42']], ThreeCxClient::ERROR_RESPONSE];
    }

    /** @param list<array{status: int, body: string}|\Throwable> $responses */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testFailuresGiveAStableReason(array $responses, string $reason): void
    {
        try {
            $this->client($responses)->inventory();
            $this->fail('ThreeCxError expected');
        } catch (ThreeCxError $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertStringNotContainsString('cle-api-36-fictive', $e->getMessage());
            $this->assertStringNotContainsString('jeton-36-fictif', $e->getMessage());
        }
    }

    public function testHttpIsRefusedUnlessAllowedAndNothingIsSentWithoutSettings(): void
    {
        foreach (
            [
                [new ThreeCxClient('', 'c', 's', false), ThreeCxClient::ERROR_NOT_CONFIGURED],
                [new ThreeCxClient(self::URL, '', 's', false), ThreeCxClient::ERROR_NOT_CONFIGURED],
                [new ThreeCxClient(self::URL, 'c', '', false), ThreeCxClient::ERROR_NOT_CONFIGURED],
                [$this->client([], 'http://pbx.example.org'), ThreeCxClient::ERROR_HTTP_REFUSED],
            ] as [$client, $reason]
        ) {
            try {
                $client->inventory();
                $this->fail('ThreeCxError expected');
            } catch (ThreeCxError $e) {
                $this->assertSame($reason, $e->reason);
            }
        }
        $this->assertSame([], $this->calls, 'nothing is sent before the settings are checked');

        $inventory = $this->client([self::token(), self::page([]), self::page([])], 'http://pbx.lab:5000', true)->inventory();
        $this->assertSame(['devices' => [], 'users' => []], $inventory);
        $this->assertSame('pbx.lab', $this->client([], 'http://pbx.lab:5000')->host());
    }

    public function testDevicesBecomeRecordsWithTheirExtensionAndUser(): void
    {
        $read = ThreeCxReader::read(self::inventory());

        $this->assertNull($read['error']);
        $this->assertCount(3, $read['records']);
        [$alice, $bruno, $queue] = $read['records'];

        $this->assertSame('3cx:11', $alice->key());
        $this->assertSame('80:5e:c0:36:36:01', $alice->mac);
        $this->assertSame('192.0.2.61', $alice->ip);
        $this->assertSame('', $alice->serial);
        $this->assertSame(['Yealink', 'T54W', '96.86.0.70'], [$alice->manufacturer, $alice->model, $alice->firmware]);
        $this->assertSame('Yealink SIP-T54W 96.86.0.70', $alice->userAgent);
        $this->assertSame('100', $alice->extension);
        $this->assertSame('Alice Martin', $alice->name);
        $this->assertSame('alice.martin@labo.example', $alice->user);
        $this->assertNull($alice->lastRegistration);

        // Utilisateur sans e-mail : son nom, pas d'utilisateur ; adresse IP absente.
        $this->assertSame('00:04:13:36:36:02', $bruno->mac);
        $this->assertNull($bruno->ip);
        $this->assertSame('Bruno', $bruno->name);
        $this->assertSame('', $bruno->user);
        $this->assertSame('', $bruno->firmware);

        // DN qui n'est pas une extension d'utilisateur : nom du DN, aucun utilisateur ; sans Registrar.
        $this->assertSame('800', $queue->extension);
        $this->assertSame('File support', $queue->name);
        $this->assertSame('', $queue->user);
        $this->assertNull($queue->mac);
        $this->assertSame('', $queue->manufacturer);

        $this->assertSame([
            ['line' => 4, 'reason' => ThreeCxReader::REJECT_DEVICE, 'value' => 'pas un nombre'],
            ['line' => 5, 'reason' => CsvReader::REJECT_DUPLICATE, 'value' => '11'],
        ], $read['rejected']);
    }

    public function testAnEmptyOrMalformedInventoryGivesNothing(): void
    {
        $this->assertSame(['records' => [], 'rejected' => [], 'error' => null], ThreeCxReader::read([]));
        $this->assertSame(
            ['records' => [], 'rejected' => [], 'error' => null],
            ThreeCxReader::read(['devices' => 'x', 'users' => 3])
        );
    }

    public function testTooManyDevicesIsAnError(): void
    {
        $devices = array_map(static fn (int $i): array => ['Id' => $i], range(1, CsvReader::MAX_ROWS + 1));

        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, ThreeCxReader::read(['devices' => $devices])['error']);
    }
}
