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
use GlpiPlugin\Telephonyinventory\ImportUndo;
use GlpiPlugin\Telephonyinventory\Install\Installer;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;

/**
 * Annulation d'un import manuel : téléphones créés supprimés, anciennes valeurs rendues, et rien de ce
 * qu'une personne a fait depuis n'est perdu. Données fictives, dates fixes, aucun libellé traduit comparé.
 */
final class ImportUndoTest extends IntegrationTestCase
{
    private const NOW = '2026-03-10 09:00:00';
    private const HEAD = "mac;serial;name;manufacturer;model;firmware;ip;extension\n";
    private const MAC = '00:1a:2b:3c:5d:0';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpi_currenttime'] = self::NOW;
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    private function import(string $rows, bool $automatic = false): int
    {
        $read = CsvReader::read(self::HEAD . $rows);
        $this->assertNull($read['error']);

        return (new PhoneImporter(0, $automatic))->apply($read['records'], PhoneImporter::SOURCE_CSV, 'undo.csv')['id'];
    }

    private function phoneOf(int $last): int
    {
        return PhoneInventory::phoneForMac(self::MAC . $last);
    }

    /** @return array<string, mixed> */
    private function journal(int $importId): array
    {
        foreach (ImportJournal::latest() as $row) {
            if ((int) $row['id'] === $importId) {
                return $row;
            }
        }
        $this->fail('Import absent du journal.');
    }

    /** @return array<string, int> comptes non nuls */
    private function undo(int $importId): array
    {
        $counts = ImportUndo::undo($importId);
        $this->assertNotNull($counts);

        return array_filter($counts);
    }

    public function testDeletesWhatTheImportCreated(): void
    {
        $other = (int) (new \Phone())->add(['name' => 'PHPUnit temoin', 'entities_id' => 0]);
        $importId = $this->import(
            self::MAC . "1;UNDO-1;PHPUnit un;PHPUnit Undo;U-1;1.0;192.0.2.81;8101\n"
            . self::MAC . "2;UNDO-2;PHPUnit deux;PHPUnit Undo;U-1;1.0;192.0.2.82;8102\n"
        );
        $ids = [$this->phoneOf(1), $this->phoneOf(2)];
        $this->assertTrue($this->journal($importId)['can_undo']);

        $data = MenuPage::data(MenuPage::TAB_JOURNAL, '', ['undo' => (string) $importId]);
        $this->assertSame(2, $data['undo']['delete']);
        $this->assertSame([], $data['undo']['kept']);
        $this->assertSame(2, countElementsInTable('glpi_phones', ['id' => $ids]), 'L’aperçu n’écrit rien.');

        $this->assertSame([ImportUndo::DELETE => 2], $this->undo($importId));
        $this->assertSame(0, countElementsInTable('glpi_phones', ['id' => $ids]));
        $this->assertSame(0, countElementsInTable(Installer::PHONES, ['phones_id' => $ids]));
        $this->assertSame(0, countElementsInTable('glpi_networkports', ['itemtype' => \Phone::class, 'items_id' => $ids]));
        $this->assertSame(0, countElementsInTable('glpi_ipaddresses', ['name' => ['192.0.2.81', '192.0.2.82']]));
        $this->assertSame(0, countElementsInTable('glpi_lines', ['name' => ['8101', '8102']]));
        $this->assertSame(0, countElementsInTable('glpi_items_lines', ['itemtype' => \Phone::class, 'items_id' => $ids]));
        $this->assertTrue((new \Phone())->getFromDB($other), 'Un autre téléphone n’est pas touché.');
        $this->assertSame(1, countElementsInTable('glpi_manufacturers', ['name' => 'PHPUnit Undo']));

        // Noté dans le journal, et pas deux fois.
        $row = $this->journal($importId);
        $this->assertSame(self::NOW, $row['undo_date']);
        $this->assertFalse($row['can_undo']);
        $this->assertNull(ImportUndo::undo($importId));
    }

    public function testKeepsACreatedPhoneModifiedOrLinkedSince(): void
    {
        $importId = $this->import(
            self::MAC . "1;UNDO-1;PHPUnit un;;;;;8101\n"
            . self::MAC . "2;UNDO-2;PHPUnit deux;;;;;8102\n"
            . self::MAC . "3;UNDO-3;PHPUnit trois;;;;;8103\n"
        );
        [$renamed, $linked, $free] = [$this->phoneOf(1), $this->phoneOf(2), $this->phoneOf(3)];
        $this->assertTrue((new \Phone())->update(['id' => $renamed, 'name' => 'PHPUnit accueil']));
        $contract = (int) (new \Contract())->add(['name' => 'PHPUnit contrat', 'entities_id' => 0]);
        $this->assertGreaterThan(0, (int) (new \Contract_Item())->add([
            'contracts_id' => $contract, 'itemtype' => \Phone::class, 'items_id' => $linked,
        ]));

        $kept = MenuPage::data(MenuPage::TAB_JOURNAL, '', ['undo' => (string) $importId])['undo']['kept'];
        $this->assertSame([$renamed, $linked], array_column($kept, 'phones_id'));
        $this->assertSame([ImportUndo::DELETE => 1, ImportUndo::KEEP_MODIFIED => 2], $this->undo($importId));
        $this->assertFalse((new \Phone())->getFromDB($free));
        $this->assertTrue((new \Phone())->getFromDB($renamed));
        $this->assertTrue((new \Phone())->getFromDB($linked));
        $this->assertSame(2, countElementsInTable('glpi_lines', ['name' => ['8101', '8102', '8103']]));
        $this->assertNotNull(PhoneInventory::forPhone($renamed));
    }

    public function testGivesTheirPreviousValuesBack(): void
    {
        $this->import(self::MAC . "1;UNDO-1;PHPUnit un;PHPUnit Avant;U-1;1.0;192.0.2.81;8101\n");
        $id = $this->phoneOf(1);
        $phone = new \Phone();
        $phone->getFromDB($id);
        $before = $phone->fields;
        $row = PhoneInventory::forPhone($id);

        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;PHPUnit Apres;U-2;2.0;192.0.2.91;8191\n");
        $phone->getFromDB($id);
        $this->assertNotSame($before['manufacturers_id'], $phone->fields['manufacturers_id']);
        $this->assertSame('2.0', PhoneInventory::forPhone($id)['firmware'] ?? null);

        $this->assertSame([ImportUndo::RESTORE => 1], $this->undo($importId));
        $phone->getFromDB($id);
        foreach (['name', 'serial', 'manufacturers_id', 'phonemodels_id', 'users_id', 'locations_id'] as $field) {
            $this->assertSame($before[$field], $phone->fields[$field], $field);
        }
        $this->assertSame($row, PhoneInventory::forPhone($id));
        // Ligne de la nouvelle extension retirée, celle d'avant gardée avec son lien.
        $this->assertSame(0, countElementsInTable('glpi_lines', ['name' => '8191']));
        $this->assertSame(1, countElementsInTable('glpi_items_lines', ['itemtype' => \Phone::class, 'items_id' => $id]));
    }

    public function testKeepsAValueChangedSinceTheImport(): void
    {
        $this->import(self::MAC . "1;UNDO-1;PHPUnit un;PHPUnit Avant;U-1;1.0;;\n");
        $id = $this->phoneOf(1);
        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;PHPUnit Apres;U-2;2.0;;\n");
        $manual = (int) (new \Manufacturer())->add(['name' => 'PHPUnit Saisi']);
        $this->assertTrue((new \Phone())->update(['id' => $id, 'manufacturers_id' => $manual]));
        // Import planifié depuis : le firmware a encore changé, l'adresse IP est nouvelle.
        $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;3.0;192.0.2.99;\n", true);

        $this->assertSame([ImportUndo::RESTORE => 1], $this->undo($importId));
        $phone = new \Phone();
        $phone->getFromDB($id);
        $this->assertSame($manual, (int) $phone->fields['manufacturers_id']);
        $this->assertSame('U-1', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));
        $row = PhoneInventory::forPhone($id);
        $this->assertSame(['3.0', '192.0.2.99'], [$row['firmware'] ?? null, $row['ip'] ?? null]);
    }

    /** Téléphone déjà dans GLPI, inconnu du plugin : il redevient ce qu'il était, port compris. */
    public function testAPhoneAlreadyInGlpiLosesOnlyWhatTheImportAdded(): void
    {
        $id = (int) (new \Phone())->add(['name' => 'PHPUnit existant', 'serial' => 'UNDO-9', 'entities_id' => 0]);
        $importId = $this->import(self::MAC . "9;UNDO-9;;PHPUnit Undo;U-9;1.0;192.0.2.89;8109\n");
        $this->assertSame($id, $this->phoneOf(9));

        $this->assertSame([ImportUndo::RESTORE => 1], $this->undo($importId));
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($id));
        $this->assertSame(0, (int) $phone->fields['manufacturers_id']);
        $this->assertNull(PhoneInventory::forPhone($id));
        $this->assertSame(0, countElementsInTable('glpi_networkports', ['itemtype' => \Phone::class, 'items_id' => $id]));
        $this->assertSame(0, countElementsInTable('glpi_lines', ['name' => '8109']));
    }

    /** Adresse IP et firmware de la fiche native, quand le plugin les tient à jour (#92). */
    public function testNativeDetailsComeBackToo(): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['native_details' => '1']);
        $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;1.0;192.0.2.81;\n");
        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;2.0;192.0.2.91;\n");
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', ['name' => '192.0.2.91']));

        $this->undo($importId);
        $this->assertSame(0, countElementsInTable('glpi_ipaddresses', ['name' => '192.0.2.91']));
        $this->assertSame(1, countElementsInTable('glpi_ipaddresses', ['name' => '192.0.2.81']));
        $link = new \Item_DeviceFirmware();
        $this->assertTrue($link->getFromDBByCrit(['itemtype' => \Phone::class, 'items_id' => $this->phoneOf(1)]));
        $firmware = new \DeviceFirmware();
        $firmware->getFromDB((int) $link->fields['devicefirmwares_id']);
        $this->assertSame('1.0', $firmware->fields['version']);
    }

    public function testRightsAreCheckedForEachPhone(): void
    {
        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;;;\n");
        $_SESSION['glpiactiveprofile']['phone'] = READ | UPDATE;
        $this->assertSame([ImportUndo::KEEP_DENIED => 1], $this->undo($importId));
        $this->assertTrue((new \Phone())->getFromDB($this->phoneOf(1)));
    }

    public function testWhoCanUndoAndUntilWhen(): void
    {
        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;;;\n");
        $this->assertNotNull(ImportUndo::find($importId));

        $this->withPluginRight(READ);
        $this->assertNull(ImportUndo::find($importId), 'Lecture seule.');
        $this->assertFalse($this->journal($importId)['can_undo']);
        $this->assertNull(ImportUndo::undo($importId));
        $this->withPluginRight(ALLSTANDARDRIGHT);

        $_SESSION['glpiactiveentities'] = [999999];
        $_SESSION['glpiactiveentities_string'] = '999999';
        $this->assertNull(ImportUndo::find($importId), 'Autre entité.');
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiactiveentities_string'] = '0';

        $_SESSION['glpi_currenttime'] = '2026-04-08 09:00:00';
        $this->assertNotNull(ImportUndo::find($importId), 'Vingt-neuvième jour.');
        $_SESSION['glpi_currenttime'] = '2026-04-10 09:00:00';
        $this->assertNull(ImportUndo::find($importId), 'Délai passé.');
        ImportUndo::forgetOld();
        $this->assertSame(1, countElementsInTable(Installer::IMPORTS, ['id' => $importId, 'undo_data' => null]));
    }

    public function testAScheduledImportIsNotUndoable(): void
    {
        $importId = $this->import(self::MAC . "1;UNDO-1;PHPUnit un;;;;;\n", true);
        $this->assertGreaterThan(0, $this->phoneOf(1));
        $this->assertFalse($this->journal($importId)['can_undo']);
        $this->assertNull(ImportUndo::undo($importId));
    }
}
