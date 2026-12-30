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
use GlpiPlugin\Telephonyinventory\FreePbxReader;
use GlpiPlugin\Telephonyinventory\LineReader;
use GlpiPlugin\Telephonyinventory\LineRecord;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeYeastar;
use GlpiPlugin\Telephonyinventory\YeastarClient;
use GlpiPlugin\Telephonyinventory\YeastarError;
use GlpiPlugin\Telephonyinventory\YeastarReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

foreach (
    [
        'Normalizer', 'PhoneRecord', 'CsvReader', 'Compat/Http', 'PhoneImporter', 'LineRecord', 'LineReader',
        'FreePbxReader', 'IpbxError', 'RestClient', 'YeastarError', 'YeastarClient', 'YeastarReader',
    ] as $file
) {
    require_once __DIR__ . '/../../src/' . $file . '.php';
}
require_once __DIR__ . '/Fixtures/FakeYeastar.php';

/**
 * Issue #54 : lecture d'un Yeastar série P par son API REST, contre un faux serveur bâti sur la
 * documentation officielle (voir FakeYeastar). Aucun accès réseau, données fictives.
 */
final class YeastarTest extends TestCase
{
    private const READ_AT = '2026-01-15 10:00:00';

    private static function client(
        FakeYeastar $server,
        string $url = FakeYeastar::URL,
        string $edition = YeastarClient::EDITION_SOFTWARE,
        bool $allowHttp = false,
        string $secret = FakeYeastar::SECRET
    ): YeastarClient {
        return new YeastarClient($url, FakeYeastar::CLIENT_ID, $secret, $edition, $allowHttp, $server->transport());
    }

    /** @return array{records: list<PhoneRecord>, rejected: list<array{line: int, reason: string, value: string}>, error: string|null} */
    private static function phones(FakeYeastar $server): array
    {
        return YeastarReader::read(self::client($server)->inventory() + ['read_at' => self::READ_AT]);
    }

    public function testReadsWithTheDocumentedRequestsAndGivesTheTokenBack(): void
    {
        $server = FakeYeastar::documented();
        $inventory = self::client($server)->inventory();

        $this->assertSame([
            'POST get_token',
            'GET extension/list page=1&page_size=100&sort_by=number&order_by=asc',
            'GET phone/search page=1&page_size=100',
            'GET del_token',
        ], $server->calls);
        $this->assertSame([], $server->tokens, 'no token is left on the PBX');
        $this->assertCount(7, $inventory['extensions']);
        $this->assertCount(6, $inventory['phones']);
        // Ni code RPS, ni numéro de mobile, ni jeton dans ce qui est gardé en session pour l'aperçu.
        $kept = (string) json_encode($inventory);
        foreach (['pin-54-fictif', '0600000054', 'fictif-', 'rafraichissement'] as $unwanted) {
            $this->assertStringNotContainsString($unwanted, $kept);
        }
        $this->assertSame('pbx.example.org', self::client($server)->host());
    }

    public function testReadsEveryPage(): void
    {
        $server = new FakeYeastar(['phone/search' => [], 'extension/list' => array_map(
            static fn (int $i): array => ['id' => $i, 'number' => (string) (1000 + $i)],
            range(1, YeastarClient::PAGE_SIZE * 2 + 1)
        )]);

        $this->assertCount(YeastarClient::PAGE_SIZE * 2 + 1, self::client($server)->inventory()['extensions']);
        $this->assertCount(6, $server->calls, 'token, 3 pages, phones, token given back');
    }

    public function testPhonesAndRegisteredExtensionsBecomeRecords(): void
    {
        $read = self::phones(FakeYeastar::documented());
        $this->assertNull($read['error']);
        $byKey = [];
        foreach ($read['records'] as $record) {
            $byKey[$record->key()] = $record;
        }
        $this->assertSame([
            'yeastar:2000', 'yeastar:2004', 'yeastar:00:04:13:54:00:03', 'yeastar:80:5e:c0:54:00:05', 'yeastar:2001', 'yeastar:2003',
        ], array_keys($byKey));

        $alice = $byKey['yeastar:2000'];
        $this->assertSame('80:5e:c0:54:00:01', $alice->mac);
        $this->assertSame(['Yealink', 'SIP-T54W', '96.86.0.70'], [$alice->manufacturer, $alice->model, $alice->firmware]);
        $this->assertSame(['Alice Martin', 'alice.martin@labo.example', '2000'], [$alice->name, $alice->user, $alice->extension]);
        $this->assertSame('192.0.2.61', $alice->ip, 'the private address of the phone comes first');
        $this->assertSame(self::READ_AT, $alice->lastRegistration);
        $this->assertSame('', $alice->userAgent, 'not given by the API');

        // Deux téléphones pour une extension : l'état de l'extension ne dit pas lequel est enregistré.
        $this->assertSame('80:5e:c0:54:00:02', $byKey['yeastar:2004']->mac, 'lowest identifier');
        $this->assertNull($byKey['yeastar:2004']->lastRegistration);
        $this->assertSame('2004', $byKey['yeastar:00:04:13:54:00:03']->extension);

        $this->assertSame('', $byKey['yeastar:80:5e:c0:54:00:05']->extension, 'phone without extension');

        $bruno = $byKey['yeastar:2001'];
        $this->assertSame([null, '192.0.2.91', 'Bruno Petit', self::READ_AT], [$bruno->mac, $bruno->ip, $bruno->name, $bruno->lastRegistration]);
        $this->assertSame(['2001:db8::54', '', ''], [$byKey['yeastar:2003']->ip, $byKey['yeastar:2003']->name, $byKey['yeastar:2003']->user]);

        $this->assertSame([
            [YeastarReader::REJECT_PHONE, 'illisible'],
            [CsvReader::REJECT_DUPLICATE, '80:5e:c0:54:00:05'],
            [FreePbxReader::REJECT_NO_DEVICE, '2002'],
            [FreePbxReader::REJECT_EXTENSION, 'pas un numéro'],
        ], array_map(static fn (array $row): array => [$row['reason'], $row['value']], $read['rejected']));
    }

    public function testTheAddressOfTheOnlySipDeviceCompletesThePhone(): void
    {
        $server = FakeYeastar::documented();
        // Édition cloud : l'adresse privée du téléphone est toujours vide.
        $server->data['phone/search'] = [['ip' => ''] + $server->data['phone/search'][1]];
        $this->assertSame('192.0.2.90', self::phones($server)['records'][0]->ip);

        // Extension inconnue de la liste : nom donné par le téléphone, présence par son état.
        $server->data['phone/search'] = [[
            'id' => 1, 'mac' => '805ec0540009', 'assigned_ext_num' => '2100', 'assigned_ext_name' => 'Dépôt', 'assigned_ext_status' => 'Registered',
        ]];
        $record = self::phones($server)['records'][0];
        $this->assertSame(['Dépôt', null, self::READ_AT], [$record->name, $record->ip, $record->lastRegistration]);
    }

    public function testAnOlderFirmwareWithoutPhoneListStillGivesTheExtensions(): void
    {
        $server = FakeYeastar::documented();
        unset($server->data['phone/search']);
        $read = self::phones($server);

        $this->assertSame(['yeastar:2000', 'yeastar:2001', 'yeastar:2003'], array_map(static fn (PhoneRecord $r): string => $r->key(), $read['records']));
        $this->assertSame(['line' => 0, 'reason' => YeastarReader::REJECT_NO_LIST, 'value' => ''], $read['rejected'][0]);
        $this->assertSame([], $server->tokens);
    }

    public function testMalformedOrTooLongInventory(): void
    {
        $empty = ['records' => [], 'rejected' => [], 'error' => null];
        $this->assertSame($empty, YeastarReader::read([]));
        $this->assertSame($empty, YeastarReader::read(['phones' => 'x', 'extensions' => [3]]));
        $twice = ['number' => '10', 'sip' => [['status' => 1, 'ip' => 'x']]];
        $read = YeastarReader::read(['extensions' => [$twice, $twice]]);
        $this->assertNull($read['records'][0]->ip);
        $this->assertSame(CsvReader::REJECT_DUPLICATE, $read['rejected'][0]['reason']);
        $many = array_fill(0, CsvReader::MAX_ROWS + 1, ['number' => '1']);
        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, YeastarReader::read(['extensions' => $many])['error']);
    }

    /** @return iterable<string, array{string, array{status: int, body: string}|\Throwable, string}> */
    public static function failures(): iterable
    {
        $url = 'https://pbx.example.org:8088/openapi/v1.0/extension/list?access_token=' . FakeYeastar::TOKEN . '1';
        $errcode = static fn (int $code): array => FakeYeastar::json(['errcode' => $code, 'errmsg' => 'FAILURE']);
        yield 'network' => ['get_token', new \RuntimeException('Connection refused'), YeastarClient::ERROR_UNREACHABLE];
        yield 'network, address in the message' => ['extension/list', new \Error('timeout for ' . $url), YeastarClient::ERROR_UNREACHABLE];
        yield 'allowlist' => ['get_token', new \RuntimeException('x', Http::ERROR_URL_NOT_ALLOWED), YeastarClient::ERROR_URL_NOT_ALLOWED];
        yield 'private' => ['get_token', new \RuntimeException('x', Http::ERROR_PRIVATE_NETWORK), YeastarClient::ERROR_PRIVATE_NETWORK];
        yield 'not a PBX' => ['get_token', ['status' => 404, 'body' => ''], YeastarClient::ERROR_RESPONSE];
        yield 'redirect' => ['get_token', ['status' => 302, 'body' => ''], YeastarClient::ERROR_RESPONSE];
        yield 'not json' => ['get_token', ['status' => 200, 'body' => '<html>'], YeastarClient::ERROR_RESPONSE];
        yield 'scalar json' => ['get_token', ['status' => 200, 'body' => '4'], YeastarClient::ERROR_RESPONSE];
        yield 'no errcode' => ['get_token', FakeYeastar::json(['access_token' => 'x']), YeastarClient::ERROR_RESPONSE];
        yield 'no token' => ['get_token', $errcode(0), YeastarClient::ERROR_RESPONSE];
        yield 'token with a line break' => ['get_token', FakeYeastar::json(['errcode' => 0, 'access_token' => "a\nb"]), YeastarClient::ERROR_RESPONSE];
        yield 'too many tokens' => ['get_token', $errcode(60002), YeastarClient::ERROR_AUTH];
        yield 'address not permitted' => ['get_token', $errcode(70087), YeastarClient::ERROR_IP];
        yield 'address blocked' => ['get_token', $errcode(70004), YeastarClient::ERROR_IP];
        yield 'API turned off' => ['get_token', $errcode(70123), YeastarClient::ERROR_DISABLED];
        yield 'access denied' => ['extension/list', $errcode(10005), YeastarClient::ERROR_PERMISSION];
        yield 'phones refused' => ['phone/search', $errcode(10009), YeastarClient::ERROR_PERMISSION];
        yield 'unknown request' => ['extension/list', $errcode(10001), YeastarClient::ERROR_INTERFACE];
        yield 'other errcode' => ['extension/list', $errcode(-2), YeastarClient::ERROR_RESPONSE];
        yield 'no total' => ['extension/list', FakeYeastar::json(['errcode' => 0, 'data' => []]), YeastarClient::ERROR_RESPONSE];
        yield 'empty page before the end' => ['extension/list', FakeYeastar::json(['errcode' => 0, 'total_number' => 3, 'data' => []]), YeastarClient::ERROR_RESPONSE];
        yield 'too large' => ['extension/list', ['status' => 200, 'body' => str_repeat(' ', YeastarClient::MAX_BYTES + 1)], YeastarClient::ERROR_RESPONSE];
    }

    /** @param array{status: int, body: string}|\Throwable $answer */
    #[DataProvider('failures')]
    public function testFailuresGiveAStableReasonAndLeaveNoToken(string $endpoint, array|\Throwable $answer, string $reason): void
    {
        $server = FakeYeastar::documented();
        $server->answers[$endpoint] = $answer;
        try {
            self::client($server)->inventory();
            $this->fail('YeastarError expected');
        } catch (YeastarError $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertNull($e->getPrevious(), 'the address, hence the token, may be in the message of the HTTP client');
            $this->assertStringNotContainsString(FakeYeastar::TOKEN, (string) $e->getMessage());
            $this->assertStringNotContainsString(FakeYeastar::SECRET, (string) $e->getMessage());
        }
        $this->assertSame([], $server->tokens);
        $this->assertSame($endpoint !== 'get_token', in_array('GET del_token', $server->calls, true));
    }

    public function testAReadingSucceedsEvenIfTheTokenCannotBeGivenBack(): void
    {
        $server = FakeYeastar::documented();
        $server->answers['del_token'] = new \RuntimeException('Connection refused');

        $this->assertCount(6, self::client($server)->inventory()['phones']);
    }

    public function testWrongSecretIsReported(): void
    {
        $this->expectExceptionObject(new YeastarError(YeastarClient::ERROR_AUTH, 'get_token errcode -1'));
        self::client(FakeYeastar::documented(), secret: 'autre')->inventory();
    }

    public function testNothingIsSentWithoutSettingsNorOverHttpUnlessAllowed(): void
    {
        $server = FakeYeastar::documented();
        $http = 'http://192.0.2.54';
        foreach (
            [
                [self::client($server, url: ''), YeastarClient::ERROR_NOT_CONFIGURED],
                [self::client($server, secret: ''), YeastarClient::ERROR_NOT_CONFIGURED],
                [self::client($server, $http), YeastarClient::ERROR_HTTP_REFUSED],
                // L'édition cloud ne répond qu'en HTTPS : l'option n'y change rien.
                [self::client($server, $http, YeastarClient::EDITION_CLOUD, true), YeastarClient::ERROR_HTTP_REFUSED],
            ] as [$client, $reason]
        ) {
            foreach (['inventory', 'lines'] as $method) {
                try {
                    $client->$method();
                    $this->fail('YeastarError expected');
                } catch (YeastarError $e) {
                    $this->assertSame($reason, $e->reason);
                }
            }
        }
        $this->assertSame([], $server->calls);
        $this->assertCount(6, self::client($server, $http, YeastarClient::EDITION_APPLIANCE, true)->inventory()['phones']);
    }

    public function testTrunksAndInboundRoutesBecomeLines(): void
    {
        $server = FakeYeastar::documented();
        $read = self::client($server)->lines();

        $this->assertSame([], $server->tokens);
        $this->assertContains('GET inbound_route/query ids=' . rawurlencode('1,2,3,4,5,6,7,8,9'), $server->calls);
        $this->assertSame([], preg_grep('#trunk/(get|query)#', $server->calls), 'the detail of a trunk holds its password');
        $this->assertStringNotContainsString('compte-54-fictif', (string) json_encode($read));

        $lines = LineReader::read('yeastar', $read);
        $this->assertNull($lines['error']);
        $summary = [];
        foreach ($lines['records'] as $line) {
            $summary[$line->key] = $line->kind === LineRecord::TRUNK
                ? [$line->name, $line->host, $line->registration]
                : [$line->trunkKey, $line->destType, $line->destNumber, $line->destName, $line->destUnknown, $line->destUser];
        }
        $this->assertSame([
            'yeastar:trunk:27'            => ['Opérateur fictif', 'sip.example.org', LineRecord::ONLINE],
            'yeastar:trunk:28'            => ['Yeastar trunk 28', '192.0.2.200', LineRecord::OFFLINE],
            'yeastar:trunk:29'            => ['Agence', '', ''],
            'yeastar:did:5503301'         => ['yeastar:trunk:27', LineRecord::TO_EXTENSION, '2000', 'Alice Martin', false, 'alice.martin@labo.example'],
            'yeastar:did:5503302'         => ['yeastar:trunk:27', LineRecord::TO_EXTENSION, '2000', 'Alice Martin', false, 'alice.martin@labo.example'],
            'yeastar:did:5503303'         => ['', LineRecord::TO_GROUP, '6300', 'Accueil', false, ''],
            'yeastar:did:5503304'         => ['yeastar:trunk:28', LineRecord::TO_EXTENSION, '2001', 'Bruno Petit', false, ''],
            'yeastar:did:5503310-5503319' => ['yeastar:trunk:28', LineRecord::TO_OTHER, '', 'range_to_ext 2001-2010', false, ''],
            'yeastar:did:5503305'         => ['yeastar:trunk:28', LineRecord::TO_EXTENSION, '2001', 'Bruno Petit', false, ''],
            'yeastar:did:5503306'         => ['yeastar:trunk:28', LineRecord::TO_EXTENSION, '', '', true, ''],
            'yeastar:did:550340X'         => ['yeastar:trunk:27', LineRecord::TO_VOICEMAIL, '2999', 'Partie', true, ''],
            'yeastar:did:5503307'         => ['yeastar:trunk:27', LineRecord::TO_EXTERNAL, '0600000054', '', false, ''],
        ], $summary);
        $this->assertSame([
            [LineRecord::REJECT_TRUNK, 'x'],
            [LineRecord::REJECT_NUMBER, 'Tous les numéros'],
            [LineRecord::REJECT_CALLER, '5503301'],
        ], array_map(static fn (array $row): array => [$row['reason'], $row['value']], $lines['rejected']));
    }

    /** @return iterable<string, array{string, string, array{string, string, string}}> */
    public static function destinations(): iterable
    {
        yield 'none' => ['disabled', '', [LineRecord::TO_NOTHING, '', '']];
        yield 'hang up' => ['end_call', '', [LineRecord::TO_HANGUP, '', '']];
        yield 'IVR, name in Chinese' => ['ivr', '6200-测试', [LineRecord::TO_IVR, '6200', '测试']];
        yield 'group voicemail named by its number' => ['group_vm', '6100-6100', [LineRecord::TO_VOICEMAIL, '6100', '']];
        yield 'queue' => ['queue', '6400-Support', [LineRecord::TO_QUEUE, '6400', 'Support']];
        yield 'conference' => ['conference', '6500-Salle', [LineRecord::TO_CONFERENCE, '6500', 'Salle']];
        yield 'fax' => ['fax_to_email', 'fax@labo.example', [LineRecord::TO_FAX, '', 'fax@labo.example']];
        yield 'unknown to GLPI' => ['call_flow', '6600-Nuit', [LineRecord::TO_OTHER, '', 'call_flow 6600-Nuit']];
    }

    /** @param array{string, string, string} $expected */
    #[DataProvider('destinations')]
    public function testDestinations(string $code, string $value, array $expected): void
    {
        $line = LineReader::read('yeastar', ['routes' => [[
            'id' => 1, 'default_destination' => $code, 'default_desination_value' => $value,
            'did_option' => 'patterns', 'did_pattern_list' => [['did_pattern' => '5503301']],
        ]]])['records'][0];

        $this->assertSame($expected, [$line->destType, $line->destNumber, $line->destName]);
    }
}
