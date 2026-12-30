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
use GlpiPlugin\Telephonyinventory\CucmClient;
use GlpiPlugin\Telephonyinventory\CucmError;
use GlpiPlugin\Telephonyinventory\CucmReader;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\SafeXml;
use GlpiPlugin\Telephonyinventory\Tests\Unit\Fixtures\FakeCucm;
use PHPUnit\Framework\TestCase;

foreach (
    [
        'Normalizer', 'PhoneRecord', 'CsvReader', 'Compat/Http', 'IpbxError', 'RestClient', 'SafeXml', 'CucmError',
        'CucmClient', 'CucmReader',
    ] as $class
) {
    require_once __DIR__ . '/../../src/' . $class . '.php';
}
require_once __DIR__ . '/Fixtures/FakeCucm.php';

/**
 * Issue #52 : lecture de Cisco CUCM par AXL et RisPort70, contre un faux serveur bâti sur les WSDL
 * publiés par Cisco (voir FakeCucm). Aucun accès réseau. Données fictives.
 */
final class CucmTest extends TestCase
{
    private const READ_AT = '2027-01-15 09:00:00';

    private static function client(FakeCucm $server, string $url = FakeCucm::URL, string $password = FakeCucm::PASSWORD): CucmClient
    {
        return new CucmClient(
            $url,
            FakeCucm::USER,
            $password,
            $server->version,
            $server->transport(),
            $server->clock(),
            $server->pause()
        );
    }

    /** @return array{records: list<PhoneRecord>, rejected: list<array{line: int, reason: string, value: string}>, error: string|null} */
    private static function read(FakeCucm $server): array
    {
        // Comme l'aperçu : relu depuis le JSON gardé en session.
        $json = (string) json_encode(self::client($server)->inventory() + ['read_at' => self::READ_AT]);

        return CucmReader::read((array) json_decode($json, true));
    }

    private static function failure(FakeCucm $server, string $url = FakeCucm::URL, string $password = FakeCucm::PASSWORD): string
    {
        try {
            self::client($server, $url, $password)->inventory();
        } catch (CucmError $e) {
            self::assertStringNotContainsString(FakeCucm::PASSWORD, $e->getMessage());

            return $e->reason;
        }

        return '';
    }

    public function testReadsThePhonesWithTheirRegistration(): void
    {
        $server = FakeCucm::documented();
        $read = self::read($server);

        $rows = array_map(static fn (PhoneRecord $r): array => [
            $r->key(), $r->mac, $r->name, $r->manufacturer, $r->model, $r->user, $r->extension, $r->ip, $r->firmware, $r->lastRegistration,
        ], $read['records']);
        $this->assertSame([
            [
                'cucm:sep00005e005301', '00:00:5e:00:53:01', 'Accueil & standard', 'Cisco', 'Cisco 8845', 'amartin', '5201',
                '192.0.2.61', 'sip8845_65.14-2-1-0001-14', self::READ_AT,
            ],
            [
                'cucm:sep00005e005302', '00:00:5e:00:53:02', 'Direction', 'Cisco', 'Cisco 7841', '', '5202',
                '192.0.2.62', 'sip78xx.14-2-1-0001-14', self::READ_AT,
            ],
            // Non enregistré : ni adresse IP ni date, donc celles de GLPI sont gardées.
            [
                'cucm:sep00005e005303', '00:00:5e:00:53:03', 'Atelier', 'Cisco', 'Cisco 8821', '', '5203',
                null, 'sip8821.11-0-6SR5-3', null,
            ],
            // Absent de RisPort70 : extension lue par getPhone.
            [
                'cucm:sep00005e005304', '00:00:5e:00:53:04', 'SEP00005E005304', 'Cisco', 'Cisco 7821', '', '+33155500104',
                null, '', null,
            ],
        ], $rows);
        $this->assertSame([['line' => 5, 'reason' => CucmReader::REJECT_DEVICE, 'value' => 'SEPMODELE']], $read['rejected']);
        $this->assertNull($read['error']);
        // Lecture seule, et getPhone seulement quand RisPort70 ne suffit pas (deux lignes, inconnu).
        $this->assertSame(['listPhone', 'selectCmDeviceExt', 'getPhone', 'getPhone'], $server->calls);
        $this->assertSame([], self::client($server)->lines());
        $this->assertSame('cucm.example.org', self::client($server)->host());
    }

    public function testAFailureOfRisPortKeepsThePhones(): void
    {
        $failures = [
            [['status' => 401, 'body' => ''], CucmReader::NOTICE_STATUS_ACCESS],
            [FakeCucm::fault('rate'), CucmReader::NOTICE_STATUS_FAILED],
            [['status' => 200, 'body' => '<html/>'], CucmReader::NOTICE_STATUS_FAILED],
            [new \RuntimeException('timeout'), CucmReader::NOTICE_STATUS_FAILED],
        ];
        foreach ($failures as [$answer, $reason]) {
            $server = FakeCucm::documented();
            $server->answers['selectCmDeviceExt'] = $answer;
            $read = self::read($server);

            $this->assertCount(4, $read['records']);
            $this->assertSame(['5201', '5202', '5203', '+33155500104'], array_column($read['records'], 'extension'));
            $this->assertSame([null, null, null, null], array_column($read['records'], 'lastRegistration'));
            $this->assertSame(['line' => 0, 'reason' => $reason, 'value' => ''], $read['rejected'][0]);
        }
    }

    public function testASilentNodeAndUnreadExtensionsAreReported(): void
    {
        $server = FakeCucm::documented();
        $server->nodes['cucm-sub.example.org'] = 'NodeNotResponding';
        $server->answers['getPhone'] = FakeCucm::fault('busy');
        $read = self::read($server);

        $this->assertSame([
            ['line' => 0, 'reason' => CucmReader::NOTICE_NODES, 'value' => '1'],
            ['line' => 0, 'reason' => CucmReader::NOTICE_EXTENSIONS, 'value' => '2'],
        ], array_slice($read['rejected'], 0, 2));
        $this->assertCount(4, $read['records']);
    }

    public function testTheMostRecentRegistrationWinsAndIpv6IsAccepted(): void
    {
        $name = 'SEP00005E005301';
        $server = new FakeCucm([$name => ['lines' => [1 => '5201']]], [
            'a' => [FakeCucm::device($name, 'Registered', '2001:db8::61', [], 'new', 200) + ['dir_number' => '5201']],
            'b' => [FakeCucm::device($name, 'UnRegistered', '192.0.2.1', ['9999'], 'old', 100)],
        ]);
        $record = self::read($server)['records'][0];

        $this->assertSame(['2001:db8::61', 'new', '5201'], [$record->ip, $record->firmware, $record->extension]);
        $this->assertSame(['listPhone', 'selectCmDeviceExt'], $server->calls);
        // Format non documenté de DirNumber : jamais interprété, l'extension vient de getPhone.
        $server->nodes['a'][0]['dir_number'] = '5201-Registered';
        $this->assertSame('5201', self::read($server)['records'][0]->extension);
        $this->assertContains('getPhone', $server->calls);
    }

    public function testReadsEveryPageAndRespectsTheRateLimit(): void
    {
        $phones = $devices = [];
        for ($i = 1; $i <= 2300; $i++) {
            $name = sprintf('SEP00005E%06X', $i);
            $phones[$name] = ['lines' => [1 => (string) (10000 + $i)]];
            if ($i > 700) {
                $devices[] = FakeCucm::device($name, 'Registered', '192.0.2.9', [(string) (10000 + $i)], 'load');
            }
        }
        $server = new FakeCucm($phones, ['pub' => $devices]);
        $read = self::read($server);

        $this->assertCount(2300, $read['records']);
        $calls = array_count_values($server->calls);
        $this->assertSame([5, 3, CucmClient::MAX_DETAILS], [$calls['listPhone'], $calls['selectCmDeviceExt'], $calls['getPhone']]);
        $this->assertSame([['line' => 0, 'reason' => CucmReader::NOTICE_EXTENSIONS, 'value' => '200']], $read['rejected']);
        $this->assertSame([CucmClient::RIS_PAUSE, CucmClient::RIS_PAUSE], [
            $server->risTimes[1] - $server->risTimes[0], $server->risTimes[2] - $server->risTimes[1],
        ]);
        $this->assertGreaterThanOrEqual(60, CucmClient::RIS_PAUSE * FakeCucm::RIS_PER_MINUTE);
    }

    public function testTooManyPhonesAreRefusedBeforeRisPort(): void
    {
        $phones = [];
        for ($i = 0; $i <= CsvReader::MAX_ROWS; $i++) {
            $phones[sprintf('SEP00005E%06X', $i)] = [];
        }
        $server = new FakeCucm($phones);

        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, self::read($server)['error']);
        $this->assertNotContains('selectCmDeviceExt', $server->calls);
    }

    public function testTheReadingIsBoundedInTime(): void
    {
        $server = FakeCucm::documented();
        $server->latency = 50;
        $read = self::read($server);
        $this->assertCount(4, $read['records']);
        $this->assertSame(['listPhone', 'selectCmDeviceExt', 'getPhone'], $server->calls);
        $this->assertSame(['line' => 0, 'reason' => CucmReader::NOTICE_EXTENSIONS, 'value' => '1'], $read['rejected'][0]);

        $phones = [];
        for ($i = 0; $i < 1200; $i++) {
            $phones[sprintf('SEP00005E%06X', $i)] = [];
        }
        $slow = new FakeCucm($phones);
        $slow->latency = CucmClient::MAX_SECONDS;
        $this->assertSame(CucmClient::ERROR_TIMEOUT, self::failure($slow));
    }

    public function testFailuresOfAxl(): void
    {
        $this->assertSame(CucmClient::ERROR_NOT_CONFIGURED, self::failure(FakeCucm::documented(), ''));
        $http = FakeCucm::documented();
        $this->assertSame(CucmClient::ERROR_HTTP_REFUSED, self::failure($http, 'http://cucm.example.org:8443'));
        $this->assertSame([], $http->calls, 'password never sent in clear text');
        $this->assertSame(CucmClient::ERROR_AUTH, self::failure(FakeCucm::documented(), FakeCucm::URL, 'autre'));

        $large = str_repeat(' ', CucmClient::MAX_BYTES + 1);
        $answers = [
            [['status' => 503, 'body' => ''], CucmClient::ERROR_BUSY],
            [FakeCucm::fault('Wrong AXL version'), CucmClient::ERROR_RESPONSE],
            [['status' => 200, 'body' => '<html><body/></html>'], CucmClient::ERROR_RESPONSE],
            [['status' => 200, 'body' => 'not XML'], CucmClient::ERROR_RESPONSE],
            [['status' => 200, 'body' => $large], CucmClient::ERROR_RESPONSE],
            [new \RuntimeException('refused'), CucmClient::ERROR_UNREACHABLE],
            [new \RuntimeException('', Http::ERROR_URL_NOT_ALLOWED), CucmClient::ERROR_URL_NOT_ALLOWED],
            [new \RuntimeException('', Http::ERROR_PRIVATE_NETWORK), CucmClient::ERROR_PRIVATE_NETWORK],
        ];
        foreach ($answers as [$answer, $reason]) {
            $server = FakeCucm::documented();
            $server->answers['listPhone'] = $answer;
            $this->assertSame($reason, self::failure($server));
        }
    }

    public function testXmlWithATypeDeclarationIsRefused(): void
    {
        $xml = '<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/hostname">]><a>&x;</a>';
        $this->assertNull(SafeXml::parse($xml));
        $utf16 = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE a [<!ENTITY x "y">]><a>&x;</a>';
        $this->assertNull(SafeXml::parse("\xFF\xFE" . mb_convert_encoding($utf16, 'UTF-16LE', 'UTF-8')));
        $this->assertNull(SafeXml::parse(''));

        $server = FakeCucm::documented();
        $server->answers['listPhone'] = ['status' => 200, 'body' => $xml];
        $this->assertSame(CucmClient::ERROR_RESPONSE, self::failure($server));
    }

    public function testASharedExtensionIsNeverUsedToMatch(): void
    {
        $server = new FakeCucm([
            'SEP00005E005301' => ['lines' => [1 => '5201']], 'SEP00005E005302' => ['lines' => [1 => '5201']],
            'SEP00005E005303' => ['lines' => [1 => '5203']], 'SEP00005E005304' => [],
        ]);

        $this->assertSame([false, false, true, false], array_column(self::read($server)['records'], 'matchExtension'));
        $this->assertSame(['records' => [], 'rejected' => [], 'error' => null], CucmReader::read(['phones' => 'x']));
    }
}
