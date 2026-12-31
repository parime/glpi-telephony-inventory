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

namespace GlpiPlugin\Telephonyinventory\Tests\Integration;

use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\ImportJournal;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PhoneRecord;
use GlpiPlugin\Telephonyinventory\PhoneTab;
use GlpiPlugin\Telephonyinventory\Presence;

/**
 * Issue #1 : import CSV des postes dans les téléphones de GLPI. Création complète (fabricant,
 * modèle, lieu, utilisateur, port réseau avec MAC et IP, ligne de l'extension), import relancé sans
 * doublon, rapprochement par port réseau puis par numéro de série, aperçu sans écriture, droits sur
 * le téléphone trouvé, onglet IPBX et liste des postes. Données fictives, dates fixes, aucun libellé
 * traduit comparé.
 */
final class PhoneImporterTest extends IntegrationTestCase
{
    private const NOW = '2026-03-10 09:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = self::NOW;
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    /** @return list<PhoneRecord> */
    private function records(string $csv): array
    {
        $read = CsvReader::read($csv);
        $this->assertNull($read['error']);

        return $read['records'];
    }

    private function user(string $email): int
    {
        $userId = (int) (new \User())->add(['name' => 'phpunit.tel.' . mt_rand(), 'realname' => 'Martin']);
        $this->assertGreaterThan(0, $userId);
        $this->assertGreaterThan(0, (int) (new \UserEmail())->add([
            'users_id' => $userId, 'email' => $email, 'is_default' => 1,
        ]));

        return $userId;
    }

    private function phone(int $phonesId): \Phone
    {
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));

        return $phone;
    }

    public function testCreatesTheWholePhoneThenAgainWithoutDuplicate(): void
    {
        $email = 'alice.' . mt_rand() . '@example.org';
        $userId = $this->user($email);
        $csv = "mac;serial;name;manufacturer;model;firmware;ip;extension;user;location;last registration\n"
            . "00:1a:2b:3c:4d:71;PHPUNIT-SN-71;PHPUnit poste accueil;PHPUnit Telecom;PHPUnit ET-6930;6.3.1;"
            . "192.0.2.71;7101;{$email};PHPUnit site;2026-03-09 17:00:00\n";

        $result = (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'postes.csv');

        $this->assertSame(['created' => 1, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0], array_diff_key($result, ['id' => 1]));
        $row = PhoneInventory::forPhone(PhoneInventory::phoneForMac('00:1a:2b:3c:4d:71'));
        $this->assertNotNull($row);
        $phone = $this->phone((int) $row['phones_id']);
        $this->assertSame('PHPUnit poste accueil', $phone->fields['name']);
        $this->assertSame('PHPUNIT-SN-71', $phone->fields['serial']);
        $this->assertSame(0, (int) $phone->fields['entities_id']);
        $this->assertSame($userId, (int) $phone->fields['users_id']);
        $this->assertSame('PHPUnit Telecom', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('PHPUnit ET-6930', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));
        $this->assertGreaterThan(0, (int) $phone->fields['locations_id']);
        $this->assertSame('6.3.1', $row['firmware']);
        $this->assertSame('192.0.2.71', $row['ip']);
        $this->assertSame('7101', $row['extension']);
        $this->assertSame('2026-03-09 17:00:00', $row['last_registration']);
        $this->assertSame($result['id'], (int) $row['plugin_telephonyinventory_imports_id']);

        // Port réseau avec l'adresse MAC et l'adresse IP ; ligne de l'extension liée au téléphone.
        $ports = (new \NetworkPort())->find(['itemtype' => \Phone::class, 'items_id' => $phone->getID()]);
        $this->assertCount(1, $ports);
        $this->assertSame('00:1a:2b:3c:4d:71', reset($ports)['mac']);
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', ['name' => '192.0.2.71', 'mainitemtype' => \Phone::class]));
        $lines = (new \Line())->find(['name' => '7101', 'entities_id' => 0]);
        $this->assertCount(1, $lines);
        $this->assertSame(1, countElementsInTable('glpi_items_lines', [
            'itemtype' => \Phone::class, 'items_id' => $phone->getID(), 'lines_id' => array_key_first($lines),
        ]));

        // Import relancé : rien de créé, ni téléphone, ni port, ni ligne.
        $again = (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'postes.csv');
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1, 'rejected' => 0], array_diff_key($again, ['id' => 1]));
        $this->assertSame(1, countElementsInTable('glpi_phones', ['serial' => 'PHPUNIT-SN-71']));
        $this->assertCount(1, (new \NetworkPort())->find(['itemtype' => \Phone::class, 'items_id' => $phone->getID()]));
        $this->assertCount(1, (new \Line())->find(['name' => '7101', 'entities_id' => 0]));
    }

    public function testUpdatesOnlyWhatTheSourceKnowsAndKeepsTheGlpiName(): void
    {
        $first = "mac;name;firmware;last registration\n00:1a:2b:3c:4d:72;PHPUnit nom source;1.0;2026-03-01 08:00\n";
        (new PhoneImporter(0))->apply($this->records($first), PhoneImporter::SOURCE_CSV, 'a.csv');
        $phonesId = PhoneInventory::phoneForMac('00:1a:2b:3c:4d:72');
        $this->assertTrue((new \Phone())->update(['id' => $phonesId, 'name' => 'PHPUnit renomme dans GLPI']));

        $second = "mac;name;firmware;ip;last registration\n00:1a:2b:3c:4d:72;Autre nom;1.1;;2026-03-09 08:00\n";
        $plan = (new PhoneImporter(0))->plan($this->records($second));
        $this->assertSame(PhoneImporter::ACTION_UPDATE, $plan[0]['action']);
        $this->assertSame(['firmware', 'last_registration'], array_keys($plan[0]['changes']));
        $this->assertSame(['1.0', '1.1'], $plan[0]['changes']['firmware']);

        $result = (new PhoneImporter(0))->apply($this->records($second), PhoneImporter::SOURCE_CSV, 'b.csv');
        $this->assertSame(1, $result['updated']);
        $this->assertSame('PHPUnit renomme dans GLPI', $this->phone($phonesId)->fields['name']);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame('1.1', $row['firmware']);
        $this->assertSame('2026-03-09 08:00:00', $row['last_registration']);
    }

    public function testMatchesAPhoneByItsNetworkPortThenBySerial(): void
    {
        $byPort = (int) (new \Phone())->add(['name' => 'PHPUnit tel port', 'entities_id' => 0]);
        $this->assertGreaterThan(0, (int) (new \NetworkPort())->add([
            'itemtype' => \Phone::class, 'items_id' => $byPort, 'entities_id' => 0,
            'instantiation_type' => 'NetworkPortEthernet', 'mac' => '00:1a:2b:3c:4d:73', 'logical_number' => 1,
        ]));
        $bySerial = (int) (new \Phone())->add(['name' => 'PHPUnit tel serie', 'serial' => 'PHPUNIT-SN-74', 'entities_id' => 0]);
        $before = countElementsInTable('glpi_phones');

        $csv = "mac;serial;extension\n00-1A-2B-3C-4D-73;;7301\n;PHPUNIT-SN-74;7401\n";
        $plan = (new PhoneImporter(0))->plan($this->records($csv));

        $this->assertSame([$byPort, $bySerial], array_column($plan, 'phones_id'));
        $this->assertSame([PhoneImporter::ACTION_UPDATE, PhoneImporter::ACTION_UPDATE], array_column($plan, 'action'));
        $this->assertSame($before, countElementsInTable('glpi_phones'), 'The preview writes nothing');
        $this->assertSame(0, countElementsInTable(Installer::PHONES, ['phones_id' => [$byPort, $bySerial]]));

        (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'c.csv');
        $this->assertSame($before, countElementsInTable('glpi_phones'));
        $this->assertSame('7301', PhoneInventory::forPhone($byPort)['extension']);
        $this->assertSame('7401', PhoneInventory::forPhone($bySerial)['extension']);
        $this->assertCount(1, (new \NetworkPort())->find(['itemtype' => \Phone::class, 'items_id' => $byPort]), 'No second port');
    }

    public function testAPhoneOutsideTheSessionEntitiesIsRefusedAndLogged(): void
    {
        $entityId = (int) (new \Entity())->add(['name' => 'PHPUnit tel hors session ' . mt_rand(), 'entities_id' => 0]);
        $this->assertGreaterThan(0, $entityId);
        $hidden = (int) (new \Phone())->add([
            'name' => 'PHPUnit tel cache', 'serial' => 'PHPUNIT-SN-75', 'entities_id' => $entityId,
        ]);
        $this->assertGreaterThan(0, $hidden);
        // GLPI ajoute la nouvelle entité à la session : elle en est retirée.
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiactiveentities_string'] = '0';

        $csv = "serial;firmware\nPHPUNIT-SN-75;9.9\n";
        $plan = (new PhoneImporter(0))->plan($this->records($csv));
        $this->assertSame(PhoneImporter::ACTION_REFUSED, $plan[0]['action']);
        $this->assertSame(PhoneImporter::REFUSE_NO_UPDATE_RIGHT, $plan[0]['reason']);

        $result = (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'd.csv', [
            ['line' => 9, 'reason' => CsvReader::REJECT_MAC, 'value' => 'zz'],
        ]);
        $this->assertSame(2, $result['rejected']);
        $this->assertNull(PhoneInventory::forPhone($hidden), 'Nothing written for the hidden phone');
        $journal = ImportJournal::latest(1)[0];
        $this->assertSame($result['id'], (int) $journal['id']);
        $this->assertSame([2, 9], array_column($journal['detail_lines'], 'line'));
        $this->assertSame(
            [PhoneImporter::REFUSE_NO_UPDATE_RIGHT, CsvReader::REJECT_MAC],
            array_column($journal['detail_lines'], 'reason')
        );
    }

    public function testCreationNeedsThePhoneRightAndAnUnknownUserIsAWarning(): void
    {
        $csv = "mac;user\n00:1a:2b:3c:4d:76;nobody.phpunit@example.org\n";
        $plan = (new PhoneImporter(0))->plan($this->records($csv));
        $this->assertSame(PhoneImporter::ACTION_CREATE, $plan[0]['action']);
        $this->assertSame([PhoneImporter::WARN_USER_UNKNOWN], $plan[0]['warnings']);

        $_SESSION['glpiactiveprofile']['phone'] = READ;
        $plan = (new PhoneImporter(0))->plan($this->records($csv));
        $this->assertSame(PhoneImporter::ACTION_REFUSED, $plan[0]['action']);
        $this->assertSame(PhoneImporter::REFUSE_NO_CREATE_RIGHT, $plan[0]['reason']);
    }

    public function testPhoneTabAndOverviewShowThePresence(): void
    {
        $csv = "mac;name;extension;last registration\n"
            . "00:1a:2b:3c:4d:77;PHPUnit present;7701;2026-03-09 08:00\n"
            . "00:1a:2b:3c:4d:78;PHPUnit absent;7801;2025-12-01 08:00\n";
        (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'e.csv');
        $present = $this->phone(PhoneInventory::phoneForMac('00:1a:2b:3c:4d:77'));
        $absent = PhoneInventory::phoneForMac('00:1a:2b:3c:4d:78');

        $overview = array_values(array_filter(
            PhoneInventory::overview(30),
            static fn (array $row): bool => str_starts_with((string) $row['name'], 'PHPUnit ')
        ));
        $this->assertSame([$absent, (int) $present->getID()], array_map('intval', array_column($overview, 'phones_id')));
        $this->assertSame([Presence::ABSENT, Presence::REGISTERED], array_column($overview, 'presence'));

        $profile = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['phone'] = 0;
        $this->assertSame([], PhoneInventory::overview(30));
        $_SESSION['glpiactiveprofile'] = $profile;

        $tab = new PhoneTab();
        $this->assertNotSame('', $tab->getTabNameForItem($present));
        ob_start();
        try {
            $this->assertTrue(PhoneTab::displayTabContentForItem($present));
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertStringContainsString('00:1a:2b:3c:4d:77', $html);
        $this->assertStringContainsString('7701', $html);
        $this->assertStringContainsString('bg-green-lt', $html);

        // Sans le droit du plugin : ni onglet, ni contenu.
        $this->withPluginRight(0);
        $this->assertSame('', $tab->getTabNameForItem($present));
        $this->assertFalse(PhoneTab::displayTabContentForItem($present));
    }

    public function testPurgingThePhoneRemovesItsRow(): void
    {
        (new PhoneImporter(0))->apply($this->records("mac\n00:1a:2b:3c:4d:79\n"), PhoneImporter::SOURCE_CSV, 'f.csv');
        $phonesId = PhoneInventory::phoneForMac('00:1a:2b:3c:4d:79');
        $this->assertGreaterThan(0, $phonesId);

        $this->assertTrue((new \Phone())->delete(['id' => $phonesId], true));

        $this->assertNull(PhoneInventory::forPhone($phonesId));
    }

    public function testImportsSeveralBatchesAndReusesTheDropdownsAndTheLine(): void
    {
        // Issue #40 : écriture par lots de PhoneImporter::BATCH_SIZE postes, dans la transaction du
        // test (points de sauvegarde). Les intitulés vus une fois sont réutilisés, pas recréés.
        $count = PhoneImporter::BATCH_SIZE + 3;
        $csv = "mac;serial;manufacturer;model;extension\n";
        for ($i = 1; $i <= $count; $i++) {
            $csv .= sprintf("02:40:00:00:%02x:%02x;PHPUNIT-LOT-%03d;PHPUnit Lot Telecom;PHPUnit LOT-1;%s\n",
                intdiv($i, 256), $i % 256, $i, $i % 2 === 0 ? '4001' : (string) (4100 + $i));
        }

        $result = (new PhoneImporter(0))->apply($this->records($csv), PhoneImporter::SOURCE_CSV, 'lots.csv');

        $this->assertSame(
            ['created' => $count, 'updated' => 0, 'unchanged' => 0, 'rejected' => 0],
            array_diff_key($result, ['id' => 1])
        );
        $this->assertSame($count, countElementsInTable('glpi_phones', ['serial' => ['LIKE', 'PHPUNIT-LOT-%']]));
        $this->assertSame($count, countElementsInTable(Installer::PHONES, ['plugin_telephonyinventory_imports_id' => $result['id']]));
        $this->assertSame(1, countElementsInTable('glpi_manufacturers', ['name' => 'PHPUnit Lot Telecom']));
        $this->assertSame(1, countElementsInTable('glpi_phonemodels', ['name' => 'PHPUnit LOT-1']));
        // L'extension partagée par les postes pairs : une seule ligne, liée à chacun d'eux.
        $lines = (new \Line())->find(['name' => '4001', 'entities_id' => 0]);
        $this->assertCount(1, $lines);
        $this->assertSame(intdiv($count, 2), countElementsInTable('glpi_items_lines', ['lines_id' => array_key_first($lines)]));
    }
}
