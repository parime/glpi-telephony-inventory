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

use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use IPAddress;
use Item_DeviceFirmware;
use NetworkName;
use NetworkPort;
use Phone;

/**
 * Issue #92 : adresse IP et firmware tenus à jour dans la fiche native du téléphone. Seul ce que le plugin
 * a écrit est remplacé ; rien n'est écrit sans le réglage. Données fictives.
 */
final class NativeDetailsTest extends IntegrationTestCase
{
    private const MAC = '02:1a:2b:3c:4d:a1';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
        $this->turn('1');
    }

    private function turn(string $value): void
    {
        \Config::setConfigurationValues('plugin:telephonyinventory', ['native_details' => $value]);
    }

    /** Importe un poste et rend l'identifiant du téléphone. */
    private function import(string $ip, string $firmware, bool $automatic = false): int
    {
        $csv = "mac;name;model;firmware;ip\n" . self::MAC . ";PHPUnit fiche;PHPUnit T-1;{$firmware};{$ip}\n";
        $importer = new PhoneImporter(0, $automatic);
        $importer->apply(CsvReader::read($csv)['records'], PhoneImporter::SOURCE_CSV, 'fiche.csv');

        return PhoneInventory::phoneForMac(self::MAC);
    }

    /**
     * @phpstan-impure
     * @return list<string> adresses IP du téléphone
     */
    private static function ips(int $phonesId): array
    {
        $rows = (new IPAddress())->find(['mainitemtype' => Phone::class, 'mainitems_id' => $phonesId, 'is_deleted' => 0]);
        $names = array_column($rows, 'name');
        sort($names);

        return $names;
    }

    /**
     * @phpstan-impure
     * @return list<string> versions des composants « Firmware » du téléphone
     */
    private static function firmwares(int $phonesId): array
    {
        global $DB;

        $rows = $DB->request([
            'SELECT'     => 'glpi_devicefirmwares.version',
            'FROM'       => 'glpi_items_devicefirmwares',
            'INNER JOIN' => ['glpi_devicefirmwares' => ['ON' => [
                'glpi_items_devicefirmwares' => 'devicefirmwares_id', 'glpi_devicefirmwares' => 'id',
            ]]],
            'WHERE'      => ['itemtype' => Phone::class, 'items_id' => $phonesId],
            'ORDER'      => 'glpi_devicefirmwares.version',
        ]);

        return array_column(iterator_to_array($rows, false), 'version');
    }

    private static function port(int $phonesId): int
    {
        $ports = (new NetworkPort())->find(['itemtype' => Phone::class, 'items_id' => $phonesId]);

        return (int) reset($ports)['id'];
    }

    private function editIp(int $phonesId, string $ip): void
    {
        $address = (new IPAddress())->find(['mainitemtype' => Phone::class, 'mainitems_id' => $phonesId]);
        $address = reset($address);
        $this->assertIsArray($address);
        $this->assertTrue((new IPAddress())->update([
            'id' => $address['id'], 'itemtype' => NetworkName::class, 'items_id' => $address['items_id'], 'name' => $ip,
        ]));
    }

    public function testNothingIsWrittenWhileTheSettingIsOff(): void
    {
        $this->assertSame('0', Config::DEFAULTS['native_details']);
        $this->turn('0');
        $id = $this->import('192.0.2.1', '1.0');
        $this->import('192.0.2.2', '1.1');

        $this->assertSame(['192.0.2.1'], self::ips($id));
        $this->assertSame([], self::firmwares($id));
    }

    public function testTheIpAndFirmwareFollowEachImport(): void
    {
        $id = $this->import('192.0.2.1', '1.0');
        $this->assertSame([['192.0.2.1'], ['1.0']], [self::ips($id), self::firmwares($id)]);

        $this->import('192.0.2.2', '1.1');
        $this->assertSame([['192.0.2.2'], ['1.1']], [self::ips($id), self::firmwares($id)]);

        // Import planifié, sans session.
        unset($_SESSION['glpiactiveprofile'], $_SESSION['glpiactiveentities'], $_SESSION['glpiactiveentities_string']);
        $this->import('192.0.2.3', '1.2', true);
        $this->assertSame([['192.0.2.3'], ['1.2']], [self::ips($id), self::firmwares($id)]);

        // Valeurs inconnues de la source : gardées.
        $this->import('', '', true);
        $this->assertSame([['192.0.2.3'], ['1.2']], [self::ips($id), self::firmwares($id)]);
    }

    public function testAPhoneAlreadyKnownIsCompletedEvenWhenNothingChanged(): void
    {
        $this->turn('0');
        $id = $this->import('192.0.2.1', '1.0');
        $this->import('192.0.2.2', '1.0');
        $this->assertSame(['192.0.2.1'], self::ips($id));

        $this->turn('1');
        $this->import('192.0.2.2', '1.0');
        $this->assertSame([['192.0.2.2'], ['1.0']], [self::ips($id), self::firmwares($id)]);
    }

    public function testAnAddressEditedBeforeTheSettingWasTurnedOnIsKept(): void
    {
        $this->turn('0');
        $id = $this->import('192.0.2.1', '');
        $this->editIp($id, '198.51.100.8');

        $this->turn('1');
        $this->import('192.0.2.2', '');
        $this->assertSame(['198.51.100.8'], self::ips($id));
    }

    public function testValuesTypedByHandAreKept(): void
    {
        $id = $this->import('192.0.2.1', '1.0');
        $this->editIp($id, '198.51.100.7');
        // Composant du plugin retiré, remplacé à la main.
        $links = new Item_DeviceFirmware();
        $this->assertTrue($links->deleteByCriteria(['itemtype' => Phone::class, 'items_id' => $id], true));
        $device = (new \DeviceFirmware())->add(['designation' => 'PHPUnit manuel', 'version' => '9.9', 'entities_id' => 0]);
        $this->assertGreaterThan(0, (int) $links->add([
            'itemtype' => Phone::class, 'items_id' => $id, 'devicefirmwares_id' => $device, 'entities_id' => 0,
        ]));

        $this->import('192.0.2.2', '1.1');
        $this->assertSame([['198.51.100.7'], ['9.9']], [self::ips($id), self::firmwares($id)]);
    }

    public function testAnEmptyPortIsCompletedAndAnAmbiguousOneIsLeftAlone(): void
    {
        $id = $this->import('', '');
        $this->assertSame([[], []], [self::ips($id), self::firmwares($id)]);
        $this->import('192.0.2.5', '');
        $this->assertSame(['192.0.2.5'], self::ips($id));

        // Nom de réseau sans adresse : elle y est ajoutée.
        (new IPAddress())->deleteByCriteria(['mainitemtype' => Phone::class, 'mainitems_id' => $id], true);
        $this->import('192.0.2.6', '');
        $this->assertSame(['192.0.2.6'], self::ips($id));

        // Deux noms de réseau, puis deux ports de même adresse MAC : lequel mettre à jour est inconnu.
        $port = self::port($id);
        $name = (new NetworkName())->add([
            'itemtype' => NetworkPort::class, 'items_id' => $port, 'entities_id' => 0, 'name' => 'phpunit', 'fqdns_id' => 0,
        ]);
        $this->import('192.0.2.7', '');
        $this->assertSame(['192.0.2.6'], self::ips($id));
        $this->assertTrue((new NetworkName())->delete(['id' => $name], true));
        (new NetworkPort())->add([
            'itemtype' => Phone::class, 'items_id' => $id, 'entities_id' => 0, 'mac' => self::MAC,
            'instantiation_type' => 'NetworkPortEthernet', 'name' => 'phpunit', 'logical_number' => 2,
        ]);
        $this->import('192.0.2.8', '');
        $this->assertSame(['192.0.2.6'], self::ips($id));
    }

    public function testTheFirmwareNeedsTheComponentRight(): void
    {
        $_SESSION['glpiactiveprofile']['device'] = 0;
        $id = $this->import('192.0.2.1', '1.0');

        $this->assertSame([['192.0.2.1'], []], [self::ips($id), self::firmwares($id)]);
    }
}
