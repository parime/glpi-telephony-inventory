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
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\Normalizer;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\Presence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../src/Normalizer.php';
require_once __DIR__ . '/../../src/PhoneRecord.php';
require_once __DIR__ . '/../../src/CsvReader.php';
require_once __DIR__ . '/../../src/Presence.php';
require_once __DIR__ . '/../../src/ImportUpload.php';

/**
 * Issue #1 : lecture des exports CSV de postes (séparateurs, en-têtes usuels, refus motivés),
 * normalisation des adresses MAC, IP et des dates, présence des postes. Données fictives.
 */
final class CsvImportTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function macs(): iterable
    {
        yield 'colons' => ['00:1A:2B:3C:4D:5E', '00:1a:2b:3c:4d:5e'];
        yield 'dashes' => ['00-1a-2b-3c-4d-5e', '00:1a:2b:3c:4d:5e'];
        yield 'cisco dots' => ['001a.2b3c.4d5e', '00:1a:2b:3c:4d:5e'];
        yield 'bare' => [' 001A2B3C4D5E ', '00:1a:2b:3c:4d:5e'];
        yield 'too short' => ['00:1a:2b:3c:4d', null];
        yield 'not hex' => ['00:1a:2b:3c:4d:zz', null];
        yield 'null address' => ['00:00:00:00:00:00', null];
        yield 'broadcast' => ['ff:ff:ff:ff:ff:ff', null];
    }

    #[DataProvider('macs')]
    public function testMacAddressesAreNormalised(string $value, ?string $expected): void
    {
        $this->assertSame($expected, Normalizer::mac($value));
    }

    public function testIpAddressesAndDates(): void
    {
        $this->assertSame('192.0.2.10', Normalizer::ip(' 192.0.2.10 '));
        $this->assertSame('2001:db8::10', Normalizer::ip('2001:db8::10'));
        $this->assertNull(Normalizer::ip('192.0.2.300'));

        $this->assertSame('2026-03-10 08:15:00', Normalizer::dateTime('2026-03-10T08:15:00'));
        $this->assertSame('2026-03-10 08:15:00', Normalizer::dateTime('2026-03-10 08:15'));
        $this->assertSame('2026-03-10 00:00:00', Normalizer::dateTime('2026-03-10'));
        $this->assertSame('2026-03-10 08:15:30', Normalizer::dateTime('10/03/2026 08:15:30'));
        $this->assertNull(Normalizer::dateTime('31/02/2026'), 'Impossible date');
        $this->assertNull(Normalizer::dateTime('yesterday'));
        $this->assertNull(Normalizer::dateTime(''));
        $this->assertSame('a b', Normalizer::text("  a \t b  "));
        $this->assertSame(3, mb_strlen(Normalizer::text('ééééé', 3)));
    }

    public function testSemicolonExportWithFrenchHeadersAndBom(): void
    {
        $csv = "\xEF\xBB\xBFAdresse MAC;Numéro de série;Nom;Fabricant;Modèle;Micrologiciel;Adresse IP;Poste;"
            . "Utilisateur;Lieu;Dernier enregistrement\r\n"
            . "00-1A-2B-3C-4D-5E;SN-0001;Accueil;Exemple Telecom;ET-6930;6.3.1.1020;192.0.2.21;1001;"
            . "alice.martin@example.org;Siège > Accueil;2026-03-09 17:42:00\r\n";

        $read = CsvReader::read($csv);

        $this->assertNull($read['error']);
        $this->assertSame([], $read['rejected']);
        $this->assertCount(1, $read['records']);
        $record = $read['records'][0];
        $this->assertSame(2, $record->line);
        $this->assertSame('00:1a:2b:3c:4d:5e', $record->mac);
        $this->assertSame('SN-0001', $record->serial);
        $this->assertSame('Exemple Telecom', $record->manufacturer);
        $this->assertSame('ET-6930', $record->model);
        $this->assertSame('6.3.1.1020', $record->firmware);
        $this->assertSame('192.0.2.21', $record->ip);
        $this->assertSame('1001', $record->extension);
        $this->assertSame('alice.martin@example.org', $record->user);
        $this->assertSame('Siège > Accueil', $record->location);
        $this->assertSame('2026-03-09 17:42:00', $record->lastRegistration);
        $this->assertSame('mac:00:1a:2b:3c:4d:5e', $record->key());
        $this->assertSame('Accueil', $record->displayName());
    }

    public function testCommaExportWithEnglishHeadersAndQuotedCells(): void
    {
        $csv = "Directory Number,MAC Address,IP Address,Device Type,Firmware Version\n"
            . "2001,001a2b3c4d60,198.51.100.7,\"Phone, desk\",1.0\n"
            . "2002,,,ET-6920,\n";

        $read = CsvReader::read($csv);

        $this->assertSame(['mac', 'model', 'firmware', 'ip', 'extension'], array_values(array_intersect(
            array_keys(CsvReader::COLUMNS),
            $read['columns']
        )));
        $this->assertCount(1, $read['records']);
        $this->assertSame('Phone, desk', $read['records'][0]->model);
        $this->assertSame('2001', $read['records'][0]->displayName(), 'Extension used as name');
        $this->assertSame(
            [['line' => 3, 'reason' => CsvReader::REJECT_IDENTIFIER, 'value' => '']],
            $read['rejected']
        );
    }

    public function testEachRefusedLineSaysWhy(): void
    {
        $csv = "mac\tserial\tip\tlast registration\n"
            . "00:1a:2b:3c:4d:61\t\t192.0.2.300\t\n"
            . "00:1a:2b:3c:4d:62\t\t\tnever\n"
            . "zz:1a\tSN-9\t\t\n"
            . "00:1a:2b:3c:4d:63\t\t\t\n"
            . "00-1A-2B-3C-4D-63\t\t\t\n"
            . "\tSN-10\t\t2026-01-01\n";

        $read = CsvReader::read($csv);

        $this->assertSame(
            [
                [2, CsvReader::REJECT_IP],
                [3, CsvReader::REJECT_DATE],
                [4, CsvReader::REJECT_MAC],
                [6, CsvReader::REJECT_DUPLICATE],
            ],
            array_map(static fn (array $r): array => [$r['line'], $r['reason']], $read['rejected'])
        );
        $this->assertSame(['mac:00:1a:2b:3c:4d:63', 'serial:sn-10'], array_map(
            static fn (PhoneRecord $r): string => $r->key(),
            $read['records']
        ));
    }

    public function testWholeFileErrors(): void
    {
        $this->assertSame(CsvReader::ERROR_EMPTY, CsvReader::read("\n\n")['error']);
        $this->assertSame(CsvReader::ERROR_NO_IDENTIFIER_COLUMN, CsvReader::read("name;extension\nA;1\n")['error']);
        $tooLarge = str_repeat('x', CsvReader::MAX_BYTES + 1);
        $this->assertSame(CsvReader::ERROR_TOO_LARGE, CsvReader::read($tooLarge)['error']);
        $rows = "mac\n" . str_repeat("00:1a:2b:3c:4d:5e\n", CsvReader::MAX_ROWS + 1);
        $this->assertSame(CsvReader::ERROR_TOO_MANY_ROWS, CsvReader::read($rows)['error']);
    }

    public function testWindowsEncodedExportIsReadAsUtf8(): void
    {
        $csv = (string) mb_convert_encoding("mac;lieu\n00:1a:2b:3c:4d:5e;Bâtiment é\n", 'Windows-1252', 'UTF-8');

        $this->assertSame('Bâtiment é', CsvReader::read($csv)['records'][0]->location);
    }

    public function testPresenceFromTheLastRegistration(): void
    {
        $now = '2026-03-10 09:00:00';
        $this->assertSame(Presence::REGISTERED, Presence::of('2026-03-09 17:00:00', $now, 30));
        $this->assertSame(Presence::REGISTERED, Presence::of('2026-02-09 09:00:01', $now, 29));
        $this->assertSame(Presence::ABSENT, Presence::of('2026-02-08 08:59:59', $now, 30));
        $this->assertSame(Presence::UNKNOWN, Presence::of(null, $now, 30));
        $this->assertSame(Presence::UNKNOWN, Presence::of('', $now, 30));
        $this->assertSame('ok', Presence::badge(Presence::REGISTERED));
        $this->assertSame('warning', Presence::badge(Presence::ABSENT));
        $this->assertSame('neutral', Presence::badge(Presence::UNKNOWN));
    }

    public function testTheDocumentedExampleIsReadWithoutRefusal(): void
    {
        $read = CsvReader::read((string) file_get_contents(__DIR__ . '/../../docs/examples/postes-exemple.csv'));

        $this->assertNull($read['error']);
        $this->assertSame([], $read['rejected']);
        $this->assertSame(
            ['00:1a:2b:3c:4d:01', '00:1a:2b:3c:4d:02', '00:1a:2b:3c:4d:03'],
            array_map(static fn (PhoneRecord $r): ?string => $r->mac, $read['records'])
        );
    }

    public function testOnlyPlainTextCsvFilesAreAccepted(): void
    {
        $this->assertTrue(ImportUpload::acceptable('postes.csv', 'text/csv'));
        $this->assertTrue(ImportUpload::acceptable('POSTES.TXT', 'text/plain'));
        $this->assertFalse(ImportUpload::acceptable('postes.php', 'text/plain'));
        $this->assertFalse(ImportUpload::acceptable('postes.csv', 'application/x-php'));
        $this->assertFalse(ImportUpload::acceptable('postes.csv.exe', 'application/x-dosexec'));
    }
}
