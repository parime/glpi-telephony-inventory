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

use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\FreePbxClient;
use GlpiPlugin\Telephonyinventory\FreePbxError;
use GlpiPlugin\Telephonyinventory\LineReader;
use GlpiPlugin\Telephonyinventory\LineRecord;
use GlpiPlugin\Telephonyinventory\ThreeCxClient;
use GlpiPlugin\Telephonyinventory\ThreeCxError;
use GlpiPlugin\Telephonyinventory\WazoClient;
use GlpiPlugin\Telephonyinventory\WazoError;
use PHPUnit\Framework\TestCase;

foreach (
    [
        'Normalizer', 'PhoneRecord', 'CsvReader', 'Compat/Http', 'PhoneImporter', 'LineRecord', 'LineReader',
        'IpbxError', 'RestClient', 'FreePbxError', 'FreePbxClient', 'WazoError', 'WazoClient', 'ThreeCxError',
        'ThreeCxClient',
    ] as $file
) {
    require_once __DIR__ . '/../../src/' . $file . '.php';
}

/**
 * Issue #55 : trunks et routes entrantes de FreePBX, Wazo et 3CX. Les faux serveurs répondent d'après les
 * documentations officielles :
 * - FreePBX : https://sangomakb.atlassian.net/wiki/spaces/PG/pages/25722965/Core+Module+GraphQL+APIs
 *   (« Fetch All Inbound Routes ») ;
 * - Wazo : api.yml et schema.py des modules trunk, incall et extension de wazo-confd, endpoints de
 *   wazo-calld ;
 * - 3CX : https://github.com/3cx/xapi-tutorial/blob/master/swagger.yaml (Pbx.Trunk, Pbx.DidNumber).
 * Aucun accès réseau, données fictives.
 */
final class LineReaderTest extends TestCase
{
    /** @var list<array{url: string, body: string}> */
    private array $calls = [];

    /** @return array{status: int, body: string} */
    private static function ok(mixed $json): array
    {
        return ['status' => 200, 'body' => (string) json_encode($json)];
    }

    /** @param array<string, array{status: int, body: string}> $answers réponse par fragment d'adresse */
    private function server(array $answers): \Closure
    {
        return function (string $method, string $url, ?string $body) use ($answers): array {
            $this->calls[] = ['url' => $method . ' ' . $url, 'body' => (string) $body];
            foreach ($answers as $fragment => $answer) {
                if (str_contains($url, $fragment)) {
                    return $answer;
                }
            }

            return ['status' => 404, 'body' => ''];
        };
    }

    /**
     * @param list<LineRecord> $records
     * @return array<string, LineRecord>
     */
    private static function byKey(array $records): array
    {
        return array_combine(array_map(static fn (LineRecord $r): string => $r->key, $records), $records);
    }

    /** @param list<array<string, mixed>>|null $routes null : réponse d'erreur de GraphQL */
    private function freepbx(?array $routes): FreePbxClient
    {
        $transport = function (string $url, string $body) use ($routes): array {
            $this->calls[] = ['url' => $url, 'body' => $body];
            if (str_ends_with($url, '/token')) {
                return self::ok(['token_type' => 'Bearer', 'access_token' => 'jeton-fictif']);
            }
            if (str_contains($body, 'fetchAllExtensions')) {
                return self::ok(['data' => ['fetchAllExtensions' => [
                    'status' => true, 'extension' => [['extensionId' => '4001'], ['extensionId' => '4002'], ['x' => 1]],
                ]]]);
            }

            return self::ok($routes === null
                ? ['errors' => [['message' => 'Cannot query field']]]
                : ['data' => ['allInboundRoutes' => ['inboundRoutes' => $routes]]]);
        };

        return new FreePbxClient('https://pbx.example.org', 'glpi', 's3cret', false, $transport);
    }

    public function testFreePbxInboundRoutes(): void
    {
        $route = static fn (string $did, ?string $to, string $caller = ''): array => [
            'extension' => $did, 'cidnum' => $caller, 'description' => 'Route ' . $did, 'destinationConnection' => $to,
        ];
        $read = $this->freepbx([
            $route('0140000001', 'Extensions: 4001 Extension 4001'),
            $route('0140000002', 'Extensions: 4999 Parti'),
            $route('0140000003', null),
            $route('_014000001X', 'Terminate Call:Hangup'),
            $route('0140000004', 'Ring Groups:Accueil <600>'),
            $route('0140000005', 'Voicemail:4002 Bob (No Message)'),
            $route('', 'Extensions: 4001 Alice'),
            $route('0140000001', 'Terminate Call:Busy', '0600000000'),
            $route('0140000006', 'Terminate Call:Busy', '0600000000'),
            $route('0140000003', null),
        ])->lines();

        $this->assertSame(['4001', '4002'], $read['extensions']);
        $this->assertCount(3, $this->calls, 'one token, two queries');
        $this->assertStringNotContainsString('mutation', $this->calls[1]['body']);
        $lines = LineReader::read('freepbx', $read);
        $this->assertNull($lines['error']);
        $byKey = self::byKey($lines['records']);
        $this->assertCount(7, $byKey);
        $this->assertSame(['kind' => 'did', 'type' => 'extension', 'number' => '4001', 'name' => 'Extension 4001', 'unknown' => false], [
            'kind' => $byKey['freepbx:did:0140000001']->kind, 'type' => $byKey['freepbx:did:0140000001']->destType,
            'number' => $byKey['freepbx:did:0140000001']->destNumber, 'name' => $byKey['freepbx:did:0140000001']->destName,
            'unknown' => $byKey['freepbx:did:0140000001']->destUnknown,
        ]);
        $this->assertTrue($byKey['freepbx:did:0140000002']->destUnknown);
        $this->assertSame(LineRecord::TO_NOTHING, $byKey['freepbx:did:0140000003']->destType);
        $this->assertSame(LineRecord::TO_HANGUP, $byKey['freepbx:did:_014000001X']->destType);
        $this->assertSame('Ring Groups:Accueil <600>', $byKey['freepbx:did:0140000004']->destName);
        $this->assertSame(LineRecord::TO_OTHER, $byKey['freepbx:did:0140000004']->destType);
        $this->assertSame([LineRecord::TO_VOICEMAIL, '4002'], [
            $byKey['freepbx:did:0140000005']->destType, $byKey['freepbx:did:0140000005']->destNumber,
        ]);
        $this->assertSame(LineRecord::TO_HANGUP, $byKey['freepbx:did:0140000006']->destType, 'only a route by caller');
        $this->assertSame(
            [LineRecord::REJECT_NUMBER, LineRecord::REJECT_CALLER, LineRecord::REJECT_DUPLICATE],
            array_column($lines['rejected'], 'reason')
        );
    }

    public function testFreePbxWithoutTheRightScopeIsAnError(): void
    {
        try {
            $this->freepbx(null)->lines();
            $this->fail('FreePbxError expected');
        } catch (FreePbxError $e) {
            $this->assertSame(FreePbxClient::ERROR_RESPONSE, $e->reason);
        }
    }

    /** @param array<string, array{status: int, body: string}> $answers */
    private function wazo(array $answers): WazoClient
    {
        return new WazoClient('https://wazo.example.org', 'glpi', 's3cret', '', false, $this->server($answers));
    }

    /** @return array<string, array{status: int, body: string}> */
    private static function wazoAnswers(): array
    {
        $page = static fn (array $items): array => self::ok(['items' => $items, 'total' => count($items)]);
        $incall = static fn (int $id, array $numbers, array $destination): array => [
            'id' => $id, 'destination' => $destination,
            'extensions' => array_map(static fn (string $n): array => ['id' => 1, 'exten' => $n, 'context' => 'from-extern'], $numbers),
        ];

        return [
            '/auth/' => self::ok(['data' => ['token' => 'jeton-fictif']]),
            '/confd/1.1/trunks' => $page([
                ['id' => 1, 'endpoint_sip' => [
                    'uuid' => 'x', 'name' => 'abcd', 'label' => 'Opérateur Fictif',
                    'auth_section_options' => [['username', 'compte-operateur']],
                    'registration_section_options' => [['client_uri', 'sip:compte-operateur@SIP.operateur.example:5060']],
                ]],
                ['id' => 2, 'endpoint_iax' => ['id' => 5, 'name' => 'iax-secours']],
                ['id' => 3],
                ['id' => 'x'],
            ]),
            '/confd/1.1/incalls' => $page([
                $incall(1, ['0140000001', '0140000002'], ['type' => 'user', 'user_id' => 2, 'user_firstname' => 'Alice', 'user_lastname' => 'Martin']),
                $incall(2, ['0140000003'], ['type' => 'user', 'user_id' => 99, 'user_firstname' => null]),
                $incall(3, ['0140000004'], ['type' => 'extension', 'exten' => '1001', 'context' => 'default']),
                $incall(4, ['0140000005'], ['type' => 'extension', 'exten' => '1999', 'context' => 'default']),
                $incall(5, ['0140000006'], ['type' => 'group', 'group_id' => 1, 'group_label' => 'Accueil']),
                $incall(6, ['0140000007'], ['type' => 'none']),
                $incall(7, ['0140000008'], ['type' => 'switchboard', 'switchboard_name' => 'Standard']),
                $incall(8, [], ['type' => 'none']),
            ]),
            '/confd/1.1/extensions' => $page([['id' => 1, 'exten' => '1001', 'context' => 'default']]),
            '/confd/1.1/users' => $page([['id' => 2, 'uuid' => 'u', 'email' => 'alice.martin@labo.example', 'exten' => '1001']]),
            '/calld/1.0/trunks' => $page([['id' => 1, 'registered' => true], ['id' => 2, 'registered' => null]]),
        ];
    }

    public function testWazoTrunksAndIncalls(): void
    {
        $read = $this->wazo(self::wazoAnswers())->lines();
        $this->assertStringNotContainsString('compte-operateur', (string) json_encode($read), 'the account of the trunk is not kept');
        foreach (array_slice($this->calls, 1) as $call) {
            $this->assertStringStartsWith('GET ', $call['url']);
        }

        $lines = LineReader::read('wazo', $read);
        $byKey = self::byKey($lines['records']);
        $this->assertCount(11, $byKey);
        $trunk = $byKey['wazo:trunk:1'];
        $this->assertSame(
            [LineRecord::TRUNK, 'Opérateur Fictif', 'sip.operateur.example', LineRecord::ONLINE],
            [$trunk->kind, $trunk->name, $trunk->host, $trunk->registration]
        );
        $this->assertSame(['iax-secours', ''], [$byKey['wazo:trunk:2']->name, $byKey['wazo:trunk:2']->registration]);
        $this->assertStringContainsString('3', $byKey['wazo:trunk:3']->name);
        $alice = $byKey['wazo:did:0140000002'];
        $this->assertSame(
            [LineRecord::TO_EXTENSION, '1001', 'Alice Martin', false, 'alice.martin@labo.example'],
            [$alice->destType, $alice->destNumber, $alice->destName, $alice->destUnknown, $alice->destUser]
        );
        $this->assertTrue($byKey['wazo:did:0140000003']->destUnknown);
        $this->assertFalse($byKey['wazo:did:0140000004']->destUnknown);
        $this->assertTrue($byKey['wazo:did:0140000005']->destUnknown);
        $this->assertSame([LineRecord::TO_GROUP, 'Accueil'], [$byKey['wazo:did:0140000006']->destType, $byKey['wazo:did:0140000006']->destName]);
        $this->assertSame(LineRecord::TO_NOTHING, $byKey['wazo:did:0140000007']->destType);
        $this->assertSame([LineRecord::TO_OTHER, 'switchboard'], [$byKey['wazo:did:0140000008']->destType, $byKey['wazo:did:0140000008']->destName]);
        $this->assertSame([LineRecord::REJECT_TRUNK, LineRecord::REJECT_NUMBER], array_column($lines['rejected'], 'reason'));
    }

    public function testWazoWithoutTheStatusRightStillGivesTheTrunks(): void
    {
        $read = $this->wazo(['/calld/' => ['status' => 401, 'body' => '']] + self::wazoAnswers())->lines();
        $this->assertSame([], $read['states']);
        $this->assertSame('', self::byKey(LineReader::read('wazo', $read)['records'])['wazo:trunk:1']->registration);

        $this->expectException(WazoError::class);
        $this->wazo(['/confd/1.1/trunks' => ['status' => 401, 'body' => '']] + self::wazoAnswers())->lines();
    }

    /** @param array<string, array{status: int, body: string}> $answers */
    private function threecx(array $answers): ThreeCxClient
    {
        return new ThreeCxClient('https://3cx.example.org', 'glpi', 's3cret', false, $this->server($answers));
    }

    /** @return array<string, array{status: int, body: string}> */
    private static function threecxAnswers(): array
    {
        $page = static fn (array $items): array => self::ok(['value' => $items, '@odata.count' => count($items)]);
        $did = static fn (string $number, ?array $destination): array => [
            'Number' => $number, 'TrunkId' => 12,
            'RoutingRule' => $destination === null ? null : ['Id' => 1, 'OfficeHoursDestination' => $destination],
        ];

        return [
            '/connect/token' => self::ok(['token_type' => 'Bearer', 'access_token' => 'jeton-fictif']),
            '/Trunks' => $page([
                [
                    'Id' => 12, 'Number' => '10000', 'IsOnline' => false, 'SimultaneousCalls' => 10, 'AuthID' => 'compte-operateur',
                    'Gateway' => ['Name' => 'Opérateur Fictif', 'Host' => 'sip.operateur.example', 'OutboundCallerID' => 'compte-operateur'],
                ],
                ['Id' => 13, 'Number' => '10001', 'Gateway' => null],
                ['Id' => null],
            ]),
            '/DidNumbers' => $page([
                $did('+33140000001', ['To' => 'Extension', 'Number' => '101', 'Name' => 'Alice Martin']),
                $did('+33140000002', ['To' => 'Extension', 'Number' => '199', 'Name' => '']),
                $did('+33140000003', null),
                $did('+33140000004', ['To' => 'External', 'External' => '0600000000']),
                $did('+33140000005', ['To' => 'Deflect']),
                $did('+33140000006', ['To' => 'RingGroup', 'Number' => '800', 'Name' => 'Accueil']),
                $did('numéro illisible', null),
            ]),
            '/Users' => $page([['Id' => 1, 'Number' => '101', 'EmailAddress' => 'alice.martin@labo.example']]),
        ];
    }

    public function testThreeCxTrunksAndNumbers(): void
    {
        $read = $this->threecx(self::threecxAnswers())->lines();
        $this->assertStringNotContainsString('compte-operateur', (string) json_encode($read));
        foreach ($this->calls as $call) {
            $this->assertStringNotContainsString('Auth', $call['url'], 'no account nor password of a trunk is requested');
        }

        $lines = LineReader::read('3cx', $read);
        $byKey = self::byKey($lines['records']);
        $this->assertCount(8, $byKey);
        $trunk = $byKey['3cx:trunk:12'];
        $this->assertSame(
            ['Opérateur Fictif', 'sip.operateur.example', 10, LineRecord::OFFLINE],
            [$trunk->name, $trunk->host, $trunk->channels, $trunk->registration]
        );
        $this->assertStringContainsString('10001', $byKey['3cx:trunk:13']->name);
        $alice = $byKey['3cx:did:+33140000001'];
        $this->assertSame(
            ['3cx:trunk:12', LineRecord::TO_EXTENSION, '101', false, 'alice.martin@labo.example'],
            [$alice->trunkKey, $alice->destType, $alice->destNumber, $alice->destUnknown, $alice->destUser]
        );
        $this->assertTrue($byKey['3cx:did:+33140000002']->destUnknown);
        $this->assertSame(LineRecord::TO_NOTHING, $byKey['3cx:did:+33140000003']->destType);
        $this->assertSame('0600000000', $byKey['3cx:did:+33140000004']->destNumber);
        $this->assertSame([LineRecord::TO_OTHER, 'Deflect'], [$byKey['3cx:did:+33140000005']->destType, $byKey['3cx:did:+33140000005']->destName]);
        $this->assertFalse($byKey['3cx:did:+33140000006']->destUnknown);
        $this->assertSame([LineRecord::REJECT_TRUNK, LineRecord::REJECT_NUMBER], array_column($lines['rejected'], 'reason'));

        $this->expectException(ThreeCxError::class);
        $this->threecx(['/DidNumbers' => ['status' => 403, 'body' => '']] + self::threecxAnswers())->lines();
    }

    public function testMalformedOrTooLongContentIsHandled(): void
    {
        foreach (['freepbx', 'wazo', '3cx'] as $source) {
            $this->assertSame(['records' => [], 'rejected' => [], 'error' => null], LineReader::read($source, []));
            $this->assertSame([], LineReader::read($source, ['routes' => 'x', 'trunks' => 3, 'dids' => [1], 'incalls' => null])['records']);
        }
        $routes = array_map(static fn (int $i): array => ['extension' => (string) $i], range(1, CsvReader::MAX_ROWS + 1));
        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, LineReader::read('freepbx', ['routes' => $routes])['error']);
        $this->expectException(\InvalidArgumentException::class);
        LineReader::read('asterisk', []);
    }
}
