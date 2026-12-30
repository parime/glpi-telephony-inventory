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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Telephonyinventory\Config;
use GlpiPlugin\Telephonyinventory\CsvReader;
use GlpiPlugin\Telephonyinventory\ImportUpload;
use GlpiPlugin\Telephonyinventory\MenuPage;
use GlpiPlugin\Telephonyinventory\PhoneImporter;
use GlpiPlugin\Telephonyinventory\PhoneInventory;
use GlpiPlugin\Telephonyinventory\PluginVersion;
use GlpiPlugin\Telephonyinventory\WazoReader;

/**
 * Issue #25 : import des appareils lus dans wazo-confd. Création avec adresse MAC, adresse IP,
 * numéro de série, fabricant, modèle, firmware et extension, réimport sans doublon, téléphone d'un
 * fichier CSV complété par son adresse MAC, aperçu relu depuis la session, réglages : mot de passe
 * chiffré et jamais rendu, tenant validé. Données fictives, aucun libellé traduit comparé.
 */
final class WazoImportTest extends IntegrationTestCase
{
    private const PASSWORD = 'phpunit-wazo-fictif-5e3a';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION['glpiactive_entity'] = 0;
        $this->withPluginRight(ALLSTANDARDRIGHT);
    }

    protected function tearDown(): void
    {
        ImportUpload::forget();
        parent::tearDown();
    }

    /** @return array{devices: list<array<string, mixed>>, lines: list<array<string, mixed>>, users: list<array<string, mixed>>} */
    private static function inventory(string $id, string $mac, string $exten, string $ip = '192.0.2.61'): array
    {
        return [
            'devices' => [[
                'id' => $id, 'mac' => $mac, 'ip' => $ip, 'sn' => 'SN-' . $id, 'vendor' => 'PHPUnit Yealink',
                'model' => 'PHPUnit T54W', 'version' => '96.86.0.70', 'description' => 'Bureau ' . $exten,
            ]],
            'lines' => [[
                'id' => 1, 'device_id' => $id, 'position' => 1, 'extensions' => [['exten' => $exten]],
                'users' => [['uuid' => 'u-' . $id, 'firstname' => 'PHPUnit', 'lastname' => 'Wazo']],
            ]],
            'users' => [['uuid' => 'u-' . $id, 'email' => null]],
        ];
    }

    /**
     * @param array<string, mixed> $inventory
     * @return array<string, mixed>
     */
    private static function import(array $inventory): array
    {
        return (new PhoneImporter(0))->apply(WazoReader::read($inventory)['records'], PhoneImporter::SOURCE_WAZO, 'Wazo wazo.example.org');
    }

    private static function mac(int $n): string
    {
        return implode(':', str_split(sprintf('02aa%08x', $n), 2));
    }

    public function testCreatesThePhoneFromTheDeviceThenAgainWithoutDuplicate(): void
    {
        $n = mt_rand(1, 0xFFFFFF);
        $id = sprintf('phpunit%08x', $n);
        $exten = (string) (70000 + $n % 9999);
        $result = self::import(self::inventory($id, self::mac($n), $exten));

        $this->assertSame(1, $result['created']);
        $phonesId = PhoneInventory::phoneForSourceKey('wazo:' . $id);
        $row = PhoneInventory::forPhone($phonesId);
        $this->assertSame(self::mac($n), $row['mac']);
        $this->assertSame('192.0.2.61', $row['ip']);
        $this->assertSame('96.86.0.70', $row['firmware']);
        $this->assertSame($exten, $row['extension']);
        $this->assertSame(PhoneImporter::SOURCE_WAZO, $row['source']);
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit Wazo', $phone->fields['name']);
        $this->assertSame('SN-' . $id, $phone->fields['serial']);
        $this->assertSame('PHPUnit Yealink', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('PHPUnit T54W', \Dropdown::getDropdownName('glpi_phonemodels', (int) $phone->fields['phonemodels_id']));

        $again = self::import(self::inventory($id, self::mac($n), $exten));
        $this->assertSame(['created' => 0, 'updated' => 0, 'unchanged' => 1], array_intersect_key($again, array_flip(['created', 'updated', 'unchanged'])));

        $moved = self::import(self::inventory($id, self::mac($n), $exten, '192.0.2.62'));
        $this->assertSame(1, $moved['updated']);
        $this->assertSame('192.0.2.62', PhoneInventory::forPhone($phonesId)['ip']);
    }

    public function testCompletesThePhoneOfTheSameMacAddress(): void
    {
        $n = mt_rand(1, 0xFFFFFF);
        $mac = self::mac($n);
        $csv = CsvReader::read("mac;name;manufacturer\n{$mac};PHPUnit poste CSV;PHPUnit Telecom\n");
        (new PhoneImporter(0))->apply($csv['records'], PhoneImporter::SOURCE_CSV, 'postes.csv');
        $phonesId = PhoneInventory::phoneForMac($mac);
        $this->assertGreaterThan(0, $phonesId);
        $phones = countElementsInTable('glpi_phones');

        $result = self::import(self::inventory(sprintf('phpunitm%07x', $n % 0xFFFFFFF), strtoupper($mac), '7123'));

        $this->assertSame(['created' => 0, 'updated' => 1], array_intersect_key($result, array_flip(['created', 'updated'])));
        $this->assertSame($phones, countElementsInTable('glpi_phones'));
        $phone = new \Phone();
        $this->assertTrue($phone->getFromDB($phonesId));
        $this->assertSame('PHPUnit poste CSV', $phone->fields['name'], 'name of GLPI kept');
        $this->assertSame('PHPUnit Telecom', \Dropdown::getDropdownName('glpi_manufacturers', (int) $phone->fields['manufacturers_id']));
        $this->assertSame('7123', PhoneInventory::forPhone($phonesId)['extension']);
    }

    public function testThePreviewIsReadAgainFromTheSession(): void
    {
        $inventory = self::inventory('phpunitpreview01', '02:aa:00:00:00:01', '7401');
        $inventory['devices'][0]['description'] = '<script>x</script>';
        $inventory['lines'] = [];
        $token = ImportUpload::store((string) json_encode($inventory), 'Wazo wazo.example.org', 0, PhoneImporter::SOURCE_WAZO);

        $records = ImportUpload::records(ImportUpload::get($token))['records'];
        $this->assertSame(['wazo:phpunitpreview01'], array_map(static fn ($r): string => $r->key(), $records));
        $html = TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT, $token));
        $this->assertStringContainsString('name="confirm"', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    public function testThePasswordIsEncryptedAndNeverRendered(): void
    {
        global $DB;

        Config::save([
            'wazo_url' => ' https://wazo.example.org/ ', 'wazo_username' => "glpi-lecture\r\n",
            'wazo_password' => self::PASSWORD, 'wazo_tenant' => ' 7E4B2D90-1C3F-4A85-B2D6-9A0E5F1C3B22 ',
        ]);
        $values = Config::load();
        $this->assertSame('https://wazo.example.org', $values['wazo_url']);
        $this->assertSame('glpi-lecture', $values['wazo_username']);
        $this->assertSame('7e4b2d90-1c3f-4a85-b2d6-9a0e5f1c3b22', $values['wazo_tenant']);
        $this->assertSame('0', $values['wazo_allow_http']);
        $stored = '';
        foreach ($DB->request(['FROM' => 'glpi_configs', 'WHERE' => ['context' => 'plugin:telephonyinventory', 'name' => 'wazo_password']]) as $row) {
            $stored = (string) $row['value'];
        }
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString(self::PASSWORD, $stored);
        $this->assertSame(self::PASSWORD, Config::wazoPassword());
        $this->assertTrue(MenuPage::data(MenuPage::TAB_IMPORT)['wazo_ready']);

        $lab = ['wazo_url' => 'http://wazo.lab:8080', 'wazo_username' => 'glpi-lecture', 'wazo_tenant' => 'pas-un-uuid', 'wazo_allow_http' => '1'];
        Config::save($lab + ['wazo_password' => self::PASSWORD]);
        Config::save($lab);
        $this->assertSame(self::PASSWORD, Config::wazoPassword(), 'empty field keeps the password');
        $this->assertSame('', Config::load()['wazo_tenant']);
        $display = Config::forDisplay();
        $this->assertArrayNotHasKey('wazo_password', $display);
        $this->assertSame('1', $display['wazo_has_secret']);
        $config = TemplateRenderer::getInstance()->render('@telephonyinventory/config.html.twig', [
            'values' => $display, 'version' => PLUGIN_TELEPHONYINVENTORY_VERSION,
            'plugin_version' => (new PluginVersion('telephonyinventory', 'parime/glpi-telephony-inventory', PLUGIN_TELEPHONYINVENTORY_VERSION))->status(false),
        ]);
        $this->assertStringContainsString('name="wazo_password"', $config);
        $this->assertStringContainsString('name="wazo_forget_secret"', $config);
        $this->assertStringContainsString('name="wazo_tenant"', $config);
        $this->assertStringNotContainsString(self::PASSWORD, $config);
        $this->assertStringContainsString('name="wazo"', TemplateRenderer::getInstance()->render('@telephonyinventory/menu.html.twig', MenuPage::data(MenuPage::TAB_IMPORT)));

        Config::save(['wazo_url' => 'http://wazo.lab:8080', 'wazo_forget_secret' => '1']);
        $this->assertSame('', Config::wazoPassword());
        $this->assertFalse(MenuPage::data(MenuPage::TAB_IMPORT)['wazo_ready']);
    }
}
